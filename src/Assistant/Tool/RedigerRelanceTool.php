<?php

namespace App\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Entity\Student;
use App\Service\RecouvrementService;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Données nécessaires à la rédaction d'un BROUILLON de relance pour le parent
 * d'un élève. L'outil n'envoie rien : le modèle rédige le texte, que
 * l'utilisateur copie et envoie lui-même s'il le souhaite.
 *
 * Données minimales : ni téléphone ni adresse (inutiles pour un brouillon).
 */
final class RedigerRelanceTool extends AbstractAgentTool
{
    public function __construct(
        EntityManagerInterface $em,
        private readonly RecouvrementService $recouvrement,
    ) {
        parent::__construct($em);
    }

    public function name(): string
    {
        return 'rediger_relance';
    }

    public function description(): string
    {
        return 'Fournit les informations nécessaires pour rédiger un brouillon de message de relance de paiement '
            . 'au parent d\'un élève : nom de l\'élève, classe, nom du parent, montants dû / payé / restant pour '
            . 'l\'année en cours (en FCFA), échéances dépassées non payées et prochaine échéance (dates AAAA-MM-JJ). '
            . 'N\'envoie AUCUN message : rédige ensuite le brouillon dans ta réponse. Utilise d\'abord '
            . 'rechercher_eleves si tu ne connais pas le matricule exact.';
    }

    public function inputSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'matricule' => [
                    'type' => 'string',
                    'description' => 'Matricule exact de l\'élève (interne ou national).',
                ],
            ],
            'required' => ['matricule'],
            'additionalProperties' => false,
        ];
    }

    public function rolesAutorises(): array
    {
        return [self::ROLE_DIRECTEUR, self::ROLE_COMPTABLE];
    }

    public function execute(array $input, AgentContext $ctx): array
    {
        $matricule = $this->optionalString($input, 'matricule', 50);
        if ($matricule === null) {
            throw new InvalidToolInputException('Le paramètre « matricule » est obligatoire.');
        }

        /** @var Student[] $students */
        $students = $this->em->createQueryBuilder()
            ->select('s')
            ->from(Student::class, 's')
            ->where('s.school = :school')
            ->andWhere('s.matriculeInterne = :m OR s.matriculeNational = :m')
            ->setParameter('school', $ctx->school)
            ->setParameter('m', $matricule)
            ->setMaxResults(2)
            ->getQuery()
            ->getResult();

        if ($students === []) {
            return ['trouve' => false, 'message' => sprintf('Aucun élève avec le matricule « %s » dans l\'établissement.', $matricule)];
        }
        if (count($students) > 1) {
            return ['trouve' => false, 'message' => 'Plusieurs élèves partagent ce matricule : utilisez rechercher_eleves pour préciser.'];
        }

        $student = $students[0];
        $year = $this->requireYear($ctx);
        $situation = $this->recouvrement->buildForStudent($student, null, $year->getId());
        $classes = $this->classNamesForStudents($ctx, [(int) $student->getId()]);

        $overdue = array_map(fn (array $d) => [
            'frais' => $d['fee'],
            'echeance_numero' => $d['order_number'],
            'date_echeance' => $d['due_date']->format('Y-m-d'),
            'montant_fcfa' => $this->fcfa($d['amount']),
            'jours_de_retard' => $d['days_overdue'],
        ], $situation['overdue_details']);
        [$overdue, $truncated] = $this->truncate($overdue);

        return [
            'trouve' => true,
            'brouillon_uniquement' => true,
            'etablissement' => $ctx->school->getName(),
            'annee_scolaire' => $year->getName(),
            'eleve' => [
                'matricule' => $this->matricule($student->getMatriculeInterne(), $student->getMatriculeNational()),
                'nom' => $student->getLastName(),
                'prenom' => $student->getFirstName(),
                'classe' => $classes[(int) $student->getId()] ?? null,
            ],
            'parent' => [
                'nom' => $student->getParentName() ?: null,
                'lien' => $student->getParentalAuthority() ? $student->getParentalAuthorityLabel() : null,
            ],
            'situation' => [
                'montant_du_fcfa' => $this->fcfa($situation['due']),
                'montant_paye_fcfa' => $this->fcfa($situation['paid']),
                'reste_a_payer_fcfa' => $this->fcfa($situation['balance']),
                'montant_echu_impaye_fcfa' => $this->fcfa($situation['overdue']),
                'prochaine_echeance' => $situation['next_due_date']?->format('Y-m-d'),
                'montant_prochaine_echeance_fcfa' => $this->fcfa($situation['next_due_amount']),
            ],
            'echeances_en_retard' => $overdue,
            'tronque' => $truncated,
        ];
    }
}
