<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Entity\Classroom;
use App\Entity\Registration;
use App\Entity\StudentFee;

/**
 * Effectif et recouvrement par classe pour l'année scolaire en cours.
 */
final class StatistiquesClasseTool extends AbstractAgentTool
{
    public function name(): string
    {
        return 'statistiques_classe';
    }

    public function description(): string
    {
        return 'Statistiques par classe pour l\'année scolaire en cours : effectif (inscriptions actives), montant '
            . 'attendu, montant encaissé, reste à payer (en FCFA) et taux de recouvrement (pourcentage encaissé / '
            . 'attendu). Le montant attendu est net des remises et inclut les arriérés des années précédentes '
            . 'reportés (détaillés à part). Sans paramètre « classe », renvoie toutes les classes et un total '
            . 'pour l\'établissement.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'classe' => [
                    'type' => 'string',
                    'description' => 'Nom ou code d\'une classe de l\'année en cours ; omettre pour toutes les classes.',
                ],
                'categorie' => [
                    'type' => 'string',
                    'enum' => self::CATEGORIES,
                    'description' => 'Limiter à une catégorie de frais : scolarite, article ou autre_frais.',
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function rolesAutorises(): array
    {
        return [self::ROLE_DIRECTEUR];
    }

    public function execute(array $input, AgentContext $ctx): array
    {
        $year = $this->requireYear($ctx);
        $category = $this->optionalCategory($input);
        $classSearch = $this->optionalString($input, 'classe');

        $classrooms = $classSearch !== null
            ? [$this->findClassroom($ctx, $classSearch)]
            : $this->em->createQueryBuilder()
                ->select('c')
                ->from(Classroom::class, 'c')
                ->where('c.school = :school')
                ->andWhere('c.schoolYear = :year')
                ->andWhere('c.isActive = true')
                ->setParameter('school', $ctx->school)
                ->setParameter('year', $year)
                ->orderBy('c.name', 'ASC')
                ->getQuery()
                ->getResult();

        if ($classrooms === []) {
            return ['annee_scolaire' => $year->getName(), 'nombre_classes' => 0, 'classes' => []];
        }

        $effectifs = $this->indexBy($this->em->createQueryBuilder()
            ->select('IDENTITY(r.classroom) AS cid, COUNT(r.id) AS nb')
            ->from(Registration::class, 'r')
            ->where('r.school = :school')
            ->andWhere('r.schoolYear = :year')
            ->andWhere('r.isActive = true')
            ->andWhere('r.classroom IN (:classrooms)')
            ->setParameter('school', $ctx->school)
            ->setParameter('year', $year)
            ->setParameter('classrooms', $classrooms)
            ->groupBy('r.classroom')
            ->getQuery()
            ->getScalarResult());

        $amountsQb = $this->em->createQueryBuilder()
            ->select(
                'IDENTITY(r.classroom) AS cid',
                'SUM(sf.amount) AS attendu',
                'SUM(sf.paidAmount) AS encaisse',
                'SUM(CASE WHEN sf.isArriereAnterieur = true THEN sf.amount ELSE 0 END) AS arrieres',
            )
            ->from(StudentFee::class, 'sf')
            ->innerJoin('sf.registration', 'r')
            ->innerJoin('sf.fee', 'f')
            ->innerJoin('sf.student', 's')
            ->where('r.school = :school')
            ->andWhere('s.school = :school')
            ->andWhere('f.school = :school')
            ->andWhere('r.schoolYear = :year')
            ->andWhere('r.isActive = true')
            ->andWhere('f.isActive = true')
            ->andWhere('r.classroom IN (:classrooms)')
            ->setParameter('school', $ctx->school)
            ->setParameter('year', $year)
            ->setParameter('classrooms', $classrooms)
            ->groupBy('r.classroom');
        if ($category !== null) {
            $amountsQb->andWhere('f.category = :category')->setParameter('category', $category);
        }
        $amounts = $this->indexBy($amountsQb->getQuery()->getScalarResult());

        $rows = [];
        $totals = ['effectif' => 0, 'attendu' => 0.0, 'encaisse' => 0.0];
        foreach ($classrooms as $classroom) {
            $id = (int) $classroom->getId();
            $expected = (float) ($amounts[$id]['attendu'] ?? 0);
            $collected = (float) ($amounts[$id]['encaisse'] ?? 0);
            $headcount = (int) ($effectifs[$id]['nb'] ?? 0);

            $rows[] = [
                'classe' => $classroom->getName(),
                'effectif' => $headcount,
                'montant_attendu_fcfa' => $this->fcfa($expected),
                'dont_arrieres_anterieurs_fcfa' => $this->fcfa($amounts[$id]['arrieres'] ?? 0),
                'montant_encaisse_fcfa' => $this->fcfa($collected),
                'reste_a_payer_fcfa' => $this->fcfa(max(0.0, $expected - $collected)),
                'taux_recouvrement_pct' => $this->rate($collected, $expected),
            ];
            $totals['effectif'] += $headcount;
            $totals['attendu'] += $expected;
            $totals['encaisse'] += $collected;
        }

        [$rows, $truncated] = $this->truncate($rows);

        return [
            'annee_scolaire' => $year->getName(),
            'categorie' => $category ?? 'toutes',
            'nombre_classes' => count($classrooms),
            'tronque' => $truncated,
            // Total des classes retenues (tout l'établissement si aucune classe n'est demandée).
            'total' => [
                'effectif' => $totals['effectif'],
                'montant_attendu_fcfa' => $this->fcfa($totals['attendu']),
                'montant_encaisse_fcfa' => $this->fcfa($totals['encaisse']),
                'reste_a_payer_fcfa' => $this->fcfa(max(0.0, $totals['attendu'] - $totals['encaisse'])),
                'taux_recouvrement_pct' => $this->rate($totals['encaisse'], $totals['attendu']),
            ],
            'classes' => $rows,
        ];
    }

    private function rate(float $collected, float $expected): ?float
    {
        return $expected > 0 ? round($collected / $expected * 100, 1) : null;
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<int, array<string, mixed>>
     */
    private function indexBy(array $rows): array
    {
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(int) $row['cid']] = $row;
        }

        return $indexed;
    }
}
