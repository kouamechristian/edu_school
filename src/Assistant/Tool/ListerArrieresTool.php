<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Entity\StudentFee;

/**
 * Élèves avec un reste à payer sur l'année scolaire en cours.
 *
 * Même périmètre que le module Recouvrement : lignes de frais (actifs) rattachées à
 * l'inscription de l'année en cours, y compris les arriérés des années précédentes
 * reportés sur cette inscription (StudentFee::isArriereAnterieur). Les lignes des
 * inscriptions antérieures ne sont pas additionnées, sans quoi un arriéré reporté
 * serait compté deux fois.
 */
final class ListerArrieresTool extends AbstractAgentTool
{
    private const EPSILON = 0.005;

    public function name(): string
    {
        return 'lister_arrieres';
    }

    public function description(): string
    {
        return 'Liste les élèves actifs qui ont un reste à payer sur l\'année scolaire en cours, du plus gros reste '
            . 'au plus petit. Le reste à payer inclut les arriérés des années précédentes reportés sur l\'année en '
            . 'cours (montant détaillé dans « dont_arrieres_anterieurs »). Tous les montants sont en FCFA. '
            . 'Renvoie aussi le nombre total d\'élèves concernés et le total restant dû, calculés sur tous les élèves '
            . 'même si la liste est tronquée à 50.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'classe' => [
                    'type' => 'string',
                    'description' => 'Nom ou code de la classe de l\'année en cours pour limiter la liste.',
                ],
                'montant_minimum' => [
                    'type' => 'number',
                    'description' => 'Reste à payer minimum en FCFA (ex. 50000).',
                ],
                'annees_anterieures_uniquement' => [
                    'type' => 'boolean',
                    'description' => 'true pour ne considérer que les arriérés des années scolaires précédentes.',
                ],
                'categorie' => [
                    'type' => 'string',
                    'enum' => self::CATEGORIES,
                    'description' => 'Catégorie de frais : scolarite, article ou autre_frais (les arriérés reportés sont en autre_frais).',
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
        $year = $this->requireYear($ctx);
        $minimum = $this->optionalAmount($input, 'montant_minimum') ?? 0.0;
        $previousOnly = $this->optionalBool($input, 'annees_anterieures_uniquement');
        $category = $this->optionalCategory($input);
        $classSearch = $this->optionalString($input, 'classe');

        $qb = $this->em->createQueryBuilder()
            ->select(
                's.id AS sid',
                's.matriculeInterne AS mi',
                's.matriculeNational AS mn',
                's.lastName AS nom',
                's.firstName AS prenom',
                'SUM(sf.amount) AS du',
                'SUM(sf.paidAmount) AS paye',
                'SUM(CASE WHEN sf.isArriereAnterieur = true THEN sf.amount - sf.paidAmount ELSE 0 END) AS anterieur',
            )
            ->from(StudentFee::class, 'sf')
            ->innerJoin('sf.student', 's')
            ->innerJoin('sf.fee', 'f')
            ->innerJoin('sf.registration', 'r')
            ->where('s.school = :school')
            ->andWhere('r.school = :school')
            ->andWhere('f.school = :school')
            ->andWhere('r.schoolYear = :year')
            ->andWhere('s.isActive = true')
            ->andWhere('f.isActive = true')
            ->setParameter('school', $ctx->school)
            ->setParameter('year', $year)
            ->groupBy('s.id, s.matriculeInterne, s.matriculeNational, s.lastName, s.firstName')
            // Seuil numérique formaté par nos soins (float validé) : un paramètre lié serait
            // transmis comme chaîne, ce que certains SGBD comparent mal à une somme.
            ->having('SUM(sf.amount) - SUM(sf.paidAmount) > ' . sprintf('%.4F', max($minimum - self::EPSILON, self::EPSILON)))
            ->orderBy('s.lastName', 'ASC');

        if ($previousOnly) {
            $qb->andWhere('sf.isArriereAnterieur = true');
        }
        if ($category !== null) {
            $qb->andWhere('f.category = :category')->setParameter('category', $category);
        }
        $classroom = null;
        if ($classSearch !== null) {
            $classroom = $this->findClassroom($ctx, $classSearch);
            $qb->andWhere('r.classroom = :classroom')->setParameter('classroom', $classroom);
        }

        $all = $qb->getQuery()->getScalarResult();
        foreach ($all as &$row) {
            $row['reste'] = (float) $row['du'] - (float) $row['paye'];
        }
        unset($row);
        usort($all, static fn (array $a, array $b) => $b['reste'] <=> $a['reste']);

        $totalReste = array_sum(array_column($all, 'reste'));
        [$rows, $truncated] = $this->truncate($all);
        $classes = $this->classNamesForStudents($ctx, array_map(static fn (array $r) => (int) $r['sid'], $rows));

        return [
            'annee_scolaire' => $year->getName(),
            'filtres' => array_filter([
                'classe' => $classroom?->getName(),
                'montant_minimum_fcfa' => $minimum > 0 ? $this->fcfa($minimum) : null,
                'annees_anterieures_uniquement' => $previousOnly ?: null,
                'categorie' => $category,
            ], static fn ($v) => $v !== null),
            'nombre_eleves' => count($all),
            'total_reste_a_payer_fcfa' => $this->fcfa($totalReste),
            'tronque' => $truncated,
            'eleves' => array_map(fn (array $r) => [
                'matricule' => $this->matricule($r['mi'], $r['mn']),
                'nom' => $r['nom'],
                'prenom' => $r['prenom'],
                'classe' => $classes[(int) $r['sid']] ?? null,
                'montant_du_fcfa' => $this->fcfa($r['du']),
                'montant_paye_fcfa' => $this->fcfa($r['paye']),
                'reste_a_payer_fcfa' => $this->fcfa($r['reste']),
                'dont_arrieres_anterieurs_fcfa' => $this->fcfa(max(0.0, (float) $r['anterieur'])),
            ], $rows),
        ];
    }
}
