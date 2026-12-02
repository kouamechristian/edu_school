<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Entity\PreRegistration;
use App\Entity\Registration;
use App\Entity\Student;

/**
 * Recherche d'élèves actifs de l'établissement par nom, matricule ou classe.
 */
final class RechercherElevesTool extends AbstractAgentTool
{
    public function name(): string
    {
        return 'rechercher_eleves';
    }

    public function description(): string
    {
        return 'Recherche les élèves actifs de l\'établissement par nom, prénom ou matricule (recherche partielle, '
            . 'insensible à la casse) et/ou par classe de l\'année scolaire en cours. Renvoie pour chaque élève : '
            . 'matricule, nom, prénom et classe. Au moins un des deux paramètres est requis. '
            . 'Au plus 50 élèves sont renvoyés ; « tronque » vaut true s\'il y en a davantage.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'recherche' => [
                    'type' => 'string',
                    'description' => 'Nom, prénom, nom complet ou matricule (interne ou national), même partiel.',
                ],
                'classe' => [
                    'type' => 'string',
                    'description' => 'Nom ou code de la classe (ex. « 6ème A »), année scolaire en cours.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function rolesAutorises(): array
    {
        return [self::ROLE_DIRECTEUR, self::ROLE_COMPTABLE];
    }

    public function execute(array $input, AgentContext $ctx): array
    {
        $search = $this->optionalString($input, 'recherche');
        $classSearch = $this->optionalString($input, 'classe');
        if ($search === null && $classSearch === null) {
            throw new InvalidToolInputException('Indiquez au moins « recherche » ou « classe ».');
        }

        $qb = $this->em->createQueryBuilder()
            ->select('DISTINCT s.id, s.matriculeInterne, s.matriculeNational, s.lastName, s.firstName')
            ->from(Student::class, 's')
            ->where('s.school = :school')
            ->andWhere('s.isActive = true')
            ->setParameter('school', $ctx->school)
            ->orderBy('s.lastName', 'ASC')
            ->addOrderBy('s.firstName', 'ASC')
            ->setMaxResults(self::MAX_ROWS + 1);

        if ($search !== null) {
            $qb->andWhere(
                "LOWER(CONCAT(s.lastName, ' ', s.firstName)) LIKE :q"
                . " OR LOWER(CONCAT(s.firstName, ' ', s.lastName)) LIKE :q"
                . ' OR LOWER(s.matriculeInterne) LIKE :q'
                . ' OR LOWER(s.matriculeNational) LIKE :q'
            )->setParameter('q', '%' . $this->escapeLike(mb_strtolower($search)) . '%');
        }

        if ($classSearch !== null) {
            $classroom = $this->findClassroom($ctx, $classSearch);
            $qb->innerJoin(PreRegistration::class, 'p', 'WITH', 's.preRegistration = p OR p.existingStudent = s')
                ->innerJoin(Registration::class, 'r', 'WITH', 'r.preRegistration = p')
                ->andWhere('r.classroom = :classroom')
                ->andWhere('r.school = :school')
                ->setParameter('classroom', $classroom);
        }

        [$rows, $truncated] = $this->truncate($qb->getQuery()->getScalarResult());
        $classes = $this->classNamesForStudents($ctx, array_map(static fn (array $r) => (int) $r['id'], $rows));

        $eleves = array_map(fn (array $r) => [
            'matricule' => $this->matricule($r['matriculeInterne'], $r['matriculeNational']),
            'nom' => $r['lastName'],
            'prenom' => $r['firstName'],
            'classe' => $classes[(int) $r['id']] ?? null,
        ], $rows);

        return [
            'nombre' => count($eleves),
            'tronque' => $truncated,
            'eleves' => $eleves,
        ];
    }
}
