<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Entity\OnlinePayment;
use App\Entity\Payment;
use Doctrine\ORM\QueryBuilder;

/**
 * Total encaissé sur une période, ventilé par mode de paiement.
 *
 * Seuls les paiements « payé » et « partiellement_payé » sont comptés (les
 * paiements en attente, annulés ou remboursés sont exclus). Les paiements
 * GeniusPay sont des Payment « mobile_money » reliés à un OnlinePayment : ils
 * sont isolés dans leur propre ligne.
 */
final class PaiementsPeriodeTool extends AbstractAgentTool
{
    private const COUNTED_STATUSES = ['payé', 'partiellement_payé'];
    private const MAX_DAYS = 3660;

    private const METHOD_LABELS = [
        'espèces' => 'Espèces',
        'chèque' => 'Chèque',
        'virement' => 'Virement',
        'carte' => 'Carte bancaire',
        'mobile_money' => 'Mobile Money (guichet)',
        'ecobank' => 'ECOBANK',
        'bank' => 'Banque',
    ];

    public function name(): string
    {
        return 'paiements_periode';
    }

    public function description(): string
    {
        return 'Calcule le total encaissé par l\'établissement entre deux dates incluses (date du paiement), ventilé '
            . 'par mode de paiement : Espèces, Chèque, Virement, Carte bancaire, Mobile Money (guichet), '
            . 'GeniusPay (paiement en ligne), ECOBANK, Banque. Montants en FCFA. Ne compte que les paiements validés '
            . '(statuts payé et partiellement payé), pas ceux en attente, annulés ou remboursés. '
            . 'Dates au format AAAA-MM-JJ.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'date_debut' => ['type' => 'string', 'description' => 'Premier jour inclus, format AAAA-MM-JJ.'],
                'date_fin' => ['type' => 'string', 'description' => 'Dernier jour inclus, format AAAA-MM-JJ.'],
            ],
            'required' => ['date_debut', 'date_fin'],
            'additionalProperties' => false,
        ];
    }

    public function rolesAutorises(): array
    {
        return [self::ROLE_DIRECTEUR, self::ROLE_COMPTABLE];
    }

    public function execute(array $input, AgentContext $ctx): array
    {
        $start = $this->requireDate($input, 'date_debut');
        $end = $this->requireDate($input, 'date_fin');
        if ($end < $start) {
            throw new InvalidToolInputException('« date_fin » doit être postérieure ou égale à « date_debut ».');
        }
        if ($start->diff($end)->days > self::MAX_DAYS) {
            throw new InvalidToolInputException('La période ne peut pas dépasser 10 ans.');
        }

        // Paiements hors GeniusPay, par mode de paiement.
        $offline = $this->baseQuery($ctx, $start, $end)
            ->select('p.paymentMethod AS mode, SUM(p.amount) AS total, COUNT(p.id) AS nb')
            ->leftJoin(OnlinePayment::class, 'op', 'WITH', 'op.payment = p')
            ->andWhere('op.id IS NULL')
            ->groupBy('p.paymentMethod')
            ->getQuery()
            ->getScalarResult();

        // Paiements GeniusPay (en ligne).
        $online = $this->baseQuery($ctx, $start, $end)
            ->select('SUM(p.amount) AS total, COUNT(p.id) AS nb')
            ->innerJoin(OnlinePayment::class, 'op', 'WITH', 'op.payment = p AND op.school = :school')
            ->getQuery()
            ->getSingleResult();

        $lines = [];
        foreach ($offline as $row) {
            $lines[] = [
                'mode' => self::METHOD_LABELS[$row['mode']] ?? (string) $row['mode'],
                'montant_fcfa' => $this->fcfa($row['total']),
                'nombre_paiements' => (int) $row['nb'],
            ];
        }
        if ((int) $online['nb'] > 0) {
            $lines[] = [
                'mode' => 'GeniusPay (en ligne)',
                'montant_fcfa' => $this->fcfa($online['total']),
                'nombre_paiements' => (int) $online['nb'],
            ];
        }
        usort($lines, static fn (array $a, array $b) => $b['montant_fcfa'] <=> $a['montant_fcfa']);

        return [
            'periode' => ['du' => $start->format('Y-m-d'), 'au' => $end->format('Y-m-d')],
            'total_encaisse_fcfa' => array_sum(array_column($lines, 'montant_fcfa')),
            'nombre_paiements' => array_sum(array_column($lines, 'nombre_paiements')),
            'par_mode_de_paiement' => $lines,
        ];
    }

    private function baseQuery(AgentContext $ctx, \DateTimeImmutable $start, \DateTimeImmutable $end): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->from(Payment::class, 'p')
            ->innerJoin('p.student', 's')
            ->where('s.school = :school')
            ->andWhere('p.status IN (:statuses)')
            ->andWhere('p.paymentDate BETWEEN :start AND :end')
            ->setParameter('school', $ctx->school)
            ->setParameter('statuses', self::COUNTED_STATUSES)
            ->setParameter('start', $start->format('Y-m-d'))
            ->setParameter('end', $end->format('Y-m-d'));
    }
}
