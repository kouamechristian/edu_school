<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Entity\Classroom;
use App\Entity\PreRegistration;
use App\Entity\Registration;
use App\Entity\SchoolYear;
use App\Entity\Student;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Socle commun des outils de l'assistant : limites de résultats, lecture validée
 * des paramètres et requêtes partagées, toutes filtrées par l'établissement du
 * contexte.
 */
abstract class AbstractAgentTool implements AgentToolInterface
{
    /** Nombre maximal de lignes renvoyées au modèle. */
    public const MAX_ROWS = 50;

    public const ROLE_DIRECTEUR = 'ROLE_DIRECTEUR';
    public const ROLE_COMPTABLE = 'ROLE_COMPTABLE';

    /** Catégories de frais (Fee::category). */
    protected const CATEGORIES = ['scolarite', 'article', 'autre_frais'];

    public function __construct(protected readonly EntityManagerInterface $em)
    {
    }

    /**
     * Coupe une liste à MAX_ROWS lignes.
     *
     * @param list<mixed> $rows
     *
     * @return array{0: list<mixed>, 1: bool} lignes conservées, indicateur de troncature
     */
    protected function truncate(array $rows): array
    {
        return [array_slice($rows, 0, self::MAX_ROWS), count($rows) > self::MAX_ROWS];
    }

    /** Montant en FCFA arrondi à l'unité. */
    protected function fcfa(float|string|null $amount): int
    {
        return (int) round((float) $amount);
    }

    protected function requireYear(AgentContext $ctx): SchoolYear
    {
        if ($ctx->schoolYear === null) {
            throw new InvalidToolInputException('Aucune année scolaire en cours n\'est définie dans EDU-SCHOOL.');
        }

        return $ctx->schoolYear;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function optionalString(array $input, string $key, int $maxLength = 100): ?string
    {
        if (!isset($input[$key]) || $input[$key] === '') {
            return null;
        }
        if (!is_string($input[$key])) {
            throw new InvalidToolInputException(sprintf('Le paramètre « %s » doit être une chaîne de caractères.', $key));
        }

        $value = trim($input[$key]);

        return $value === '' ? null : mb_substr($value, 0, $maxLength);
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function optionalAmount(array $input, string $key): ?float
    {
        if (!isset($input[$key])) {
            return null;
        }
        if (!is_int($input[$key]) && !is_float($input[$key])) {
            throw new InvalidToolInputException(sprintf('Le paramètre « %s » doit être un nombre (FCFA).', $key));
        }
        if ($input[$key] < 0) {
            throw new InvalidToolInputException(sprintf('Le paramètre « %s » ne peut pas être négatif.', $key));
        }

        return (float) $input[$key];
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function optionalBool(array $input, string $key): bool
    {
        return isset($input[$key]) && $input[$key] === true;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function optionalCategory(array $input): ?string
    {
        $category = $this->optionalString($input, 'categorie', 20);
        if ($category !== null && !in_array($category, self::CATEGORIES, true)) {
            throw new InvalidToolInputException('Catégorie inconnue. Valeurs possibles : ' . implode(', ', self::CATEGORIES) . '.');
        }

        return $category;
    }

    /**
     * @param array<string, mixed> $input
     */
    protected function requireDate(array $input, string $key): \DateTimeImmutable
    {
        $raw = $input[$key] ?? null;
        $date = is_string($raw) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $raw) : false;
        if ($date === false || $date->format('Y-m-d') !== $raw) {
            throw new InvalidToolInputException(sprintf('Le paramètre « %s » doit être une date au format AAAA-MM-JJ.', $key));
        }

        return $date;
    }

    /**
     * Retrouve une classe de l'établissement et de l'année en cours par son nom ou
     * son code (insensible à la casse ; correspondance exacte, puis partielle).
     */
    protected function findClassroom(AgentContext $ctx, string $search): Classroom
    {
        $year = $this->requireYear($ctx);

        $qb = $this->em->createQueryBuilder()
            ->select('c')
            ->from(Classroom::class, 'c')
            ->where('c.school = :school')
            ->andWhere('c.schoolYear = :year')
            ->setParameter('school', $ctx->school)
            ->setParameter('year', $year)
            ->orderBy('c.name', 'ASC');

        $exact = (clone $qb)
            ->andWhere('LOWER(c.name) = :q OR LOWER(c.code) = :q')
            ->setParameter('q', mb_strtolower($search))
            ->getQuery()
            ->getResult();
        if (count($exact) === 1) {
            return $exact[0];
        }

        $candidates = $exact ?: $qb
            ->andWhere('LOWER(c.name) LIKE :like OR LOWER(c.code) LIKE :like')
            ->setParameter('like', '%' . $this->escapeLike(mb_strtolower($search)) . '%')
            ->setMaxResults(11)
            ->getQuery()
            ->getResult();

        if (count($candidates) === 1) {
            return $candidates[0];
        }
        if ($candidates === []) {
            throw new InvalidToolInputException(sprintf('Aucune classe « %s » trouvée pour l\'année en cours.', $search));
        }

        $names = array_map(static fn (Classroom $c) => (string) $c->getName(), array_slice($candidates, 0, 10));
        throw new InvalidToolInputException(sprintf(
            'Plusieurs classes correspondent à « %s » : %s. Précisez le nom exact.',
            $search,
            implode(', ', $names),
        ));
    }

    /**
     * Classe de l'année en cours de chaque élève (identifiant => nom de classe).
     *
     * @param list<int> $studentIds
     *
     * @return array<int, string>
     */
    protected function classNamesForStudents(AgentContext $ctx, array $studentIds): array
    {
        if ($studentIds === [] || $ctx->schoolYear === null) {
            return [];
        }

        // L'inscription est portée par la préinscription (nouvel élève : s.preRegistration,
        // ancien élève : p.existingStudent) — même jointure que StudentRepository.
        $rows = $this->em->createQueryBuilder()
            ->select('s.id AS sid, c.name AS classe')
            ->from(Student::class, 's')
            ->innerJoin(PreRegistration::class, 'p', 'WITH', 's.preRegistration = p OR p.existingStudent = s')
            ->innerJoin(Registration::class, 'r', 'WITH', 'r.preRegistration = p')
            ->innerJoin('r.classroom', 'c')
            ->where('s.id IN (:ids)')
            ->andWhere('s.school = :school')
            ->andWhere('r.school = :school')
            ->andWhere('r.schoolYear = :year')
            ->setParameter('ids', $studentIds)
            ->setParameter('school', $ctx->school)
            ->setParameter('year', $ctx->schoolYear)
            ->getQuery()
            ->getScalarResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['sid']] = (string) $row['classe'];
        }

        return $map;
    }

    /** Retire les jokers SQL d'une saisie (la recherche reste une recherche « contient »). */
    protected function escapeLike(string $value): string
    {
        return str_replace(['%', '_', '\\'], '', $value);
    }

    protected function matricule(?string $interne, ?string $national): ?string
    {
        return $interne ?: ($national ?: null);
    }
}
