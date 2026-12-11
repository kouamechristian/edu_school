<?php

namespace App\Controller;

use App\Controller\Concern\HandlesEntityDeletion;
use App\Entity\Classroom;
use App\Entity\Level;
use App\Entity\PreRegistration;
use App\Entity\Registration;
use App\Form\RegistrationEnrollType;
use App\Form\RegistrationType;
use App\Repository\ClassroomRepository;
use App\Repository\LevelRepository;
use App\Repository\PreRegistrationRepository;
use App\Repository\RegistrationRepository;
use App\Service\EnrollmentService;
use App\Service\SchoolContextService;
use Doctrine\ORM\EntityManagerInterface;
use Dompdf\Dompdf;
use Dompdf\Options;
use Knp\Component\Pager\PaginatorInterface;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * CRUD des inscriptions (table registration).
 *
 * Une inscription part TOUJOURS d'une préinscription validée : à la création,
 * EnrollmentService crée l'élève (table student) à partir des informations de la
 * préinscription s'il n'existe pas encore, sinon réutilise l'élève existant
 * (réinscription, sans doublon). L'inscription garde un lien vers sa préinscription.
 */
#[Route('/admin/registrations', name: 'admin_registration_')]
#[IsGranted('ROLE_INSCRIPTION')]
class RegistrationController extends AbstractController
{
    use HandlesEntityDeletion;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private SchoolContextService $schoolContextService,
        private EnrollmentService $enrollmentService,
    ) {
    }

    /**
     * Index des inscriptions groupées par niveau : pour chaque niveau, ses classes
     * (avec occupation/capacité), ses inscriptions et le nombre d'élèves en attente
     * d'inscription (préinscriptions validées du niveau). Un bouton par niveau ouvre
     * l'inscription en masse.
     */
    #[Route('/', name: 'index', methods: ['GET'])]
    public function index(
        RegistrationRepository $registrationRepository,
        ClassroomRepository $classroomRepository,
        PreRegistrationRepository $preRegistrationRepository,
        LevelRepository $levelRepository
    ): Response {
        $school = $this->schoolContextService->getCurrentSchool();
        $schoolYear = $this->schoolContextService->getCurrentSchoolYear();

        if (!$school) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement pour voir les inscriptions.');
            return $this->redirectToRoute('admin_student_index');
        }

        $levels = $levelRepository->findBySchool($school->getId());
        $registrations = $registrationRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId());
        $classrooms = $classroomRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId());
        $enrolledByClassroom = $registrationRepository->countActiveByClassroom($school->getId(), $schoolYear?->getId());
        // Élèves en attente d'inscription, en excluant ceux déjà inscrits pour l'année.
        $pending = array_values(array_filter(
            $preRegistrationRepository->findReadyForEnrollment($school->getId(), $schoolYear?->getId()),
            fn (PreRegistration $p) => !$this->isAlreadyRegistered($p, $schoolYear?->getId(), $registrationRepository)
        ));

        // Inscriptions et préinscriptions en attente, regroupées par niveau.
        $regsByLevel = [];
        foreach ($registrations as $reg) {
            $levelId = $reg->getClassroom()?->getLevel()?->getId() ?? 0;
            $regsByLevel[$levelId][] = $reg;
        }
        $pendingByLevel = [];
        foreach ($pending as $preReg) {
            $levelId = $preReg->getRequestedLevel()?->getId() ?? 0;
            $pendingByLevel[$levelId] = ($pendingByLevel[$levelId] ?? 0) + 1;
        }

        // Détail des classes par niveau (occupation / capacité / places restantes).
        $classesByLevel = [];
        foreach ($classrooms as $classroom) {
            $levelId = $classroom->getLevel()?->getId() ?? 0;
            $count = $enrolledByClassroom[$classroom->getId()] ?? 0;
            $capacity = $classroom->getCapacity();
            $classesByLevel[$levelId][] = [
                'classroom' => $classroom,
                'count' => $count,
                'capacity' => $capacity,
                'remaining' => $capacity !== null ? max(0, $capacity - $count) : null,
            ];
        }

        // Construction de la vue par niveau.
        $levelGroups = [];
        foreach ($levels as $level) {
            $lid = $level->getId();
            $classes = $classesByLevel[$lid] ?? [];
            $seats = 0;
            $unlimited = false;
            foreach ($classes as $c) {
                if ($c['remaining'] === null) {
                    $unlimited = true;
                } else {
                    $seats += $c['remaining'];
                }
            }
            $levelGroups[] = [
                'level' => $level,
                'registrations' => $regsByLevel[$lid] ?? [],
                'classes' => $classes,
                'pending' => $pendingByLevel[$lid] ?? 0,
                'seats' => $seats,
                'unlimited' => $unlimited,
            ];
        }

        return $this->render('registration/index.html.twig', [
            'level_groups' => $levelGroups,
            'unassigned' => $regsByLevel[0] ?? [],
            'pending_no_level' => $pendingByLevel[0] ?? 0,
            'current_school' => $school,
            'current_school_year' => $schoolYear,
        ]);
    }

    /**
     * Liste à plat de tous les élèves inscrits pour l'année scolaire courante, avec
     * leur situation financière (total / payé / annulé / restant). Une seule grande
     * table, recherche instantanée côté page.
     */
    #[Route('/inscrits', name: 'enrolled', methods: ['GET'])]
    public function enrolled(
        Request $request,
        RegistrationRepository $registrationRepository,
        PaginatorInterface $paginator
    ): Response {
        $school = $this->schoolContextService->getCurrentSchool();
        $schoolYear = $this->schoolContextService->getCurrentSchoolYear();

        if (!$school) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement pour voir les inscrits.');
            return $this->redirectToRoute('admin_student_index');
        }

        $allRegistrations = $registrationRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId());

        // Recherche en base sur tous les inscrits ; les statistiques restent globales.
        $search = trim((string) $request->query->get('search', ''));
        $listed = $search !== ''
            ? $registrationRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId(), null, $search)
            : $allRegistrations;

        // Totaux calculés sur l'ensemble des inscrits (pas seulement la page courante).
        $totals = ['tuition' => 0.0, 'discount' => 0.0, 'paid' => 0.0, 'cancelled' => 0.0, 'remaining' => 0.0];
        foreach ($allRegistrations as $reg) {
            $totals['tuition'] += $reg->getTotalTuition();
            $totals['discount'] += $reg->getTotalDiscount();
            $totals['paid'] += $reg->getTotalPaid();
            $totals['cancelled'] += $reg->getTotalCancelled();
            $totals['remaining'] += $reg->getRemainingTuition();
        }

        $registrations = $paginator->paginate($listed, $request->query->getInt('page', 1), 50);

        return $this->render('registration/enrolled.html.twig', [
            'registrations' => $registrations,
            'total_count' => count($allRegistrations),
            'totals' => $totals,
            'search' => $search,
            'current_school' => $school,
            'current_school_year' => $schoolYear,
        ]);
    }

    /**
     * Export Excel de la liste des inscrits de l'année scolaire courante, avec leur
     * situation financière (total / payé / annulé / restant).
     */
    #[Route('/inscrits/export', name: 'enrolled_export', methods: ['GET'])]
    public function enrolledExport(RegistrationRepository $registrationRepository): Response
    {
        $school = $this->schoolContextService->getCurrentSchool();
        $schoolYear = $this->schoolContextService->getCurrentSchoolYear();

        if (!$school) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement pour exporter les inscrits.');
            return $this->redirectToRoute('admin_student_index');
        }

        $registrations = $registrationRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId());

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Inscrits');

        $headers = ['Mle interne', 'Nom', 'Prénom', 'Classe', 'Remise', 'Taux / motif remise', 'Montant total', 'Payé', 'Annulé', 'Restant', 'Statut'];
        $sheet->fromArray($headers, null, 'A1');
        $sheet->getStyle('A1:K1')->getFont()->setBold(true);

        $rowNum = 2;
        foreach ($registrations as $reg) {
            $student = $reg->getStudent();
            $sheet->fromArray([
                $student?->getMatriculeInterne(),
                $student?->getLastName(),
                $student?->getFirstName(),
                $reg->getClassroom()?->getName(),
                $reg->getTotalDiscount(),
                $reg->hasDiscount() ? trim($reg->getDiscountLabel() . ' — ' . $reg->getDiscountReason(), ' —') : '',
                $reg->getTotalTuition(),
                $reg->getTotalPaid(),
                $reg->getTotalCancelled(),
                $reg->getRemainingTuition(),
                $student?->getStatusLabel(),
            ], null, 'A' . $rowNum);
            $rowNum++;
        }

        foreach (range('A', 'K') as $col) {
            $sheet->getColumnDimension($col)->setAutoSize(true);
        }

        $filename = 'inscrits_' . ($school->getCode() ?: 'export')
            . ($schoolYear ? '_' . str_replace(['/', ' '], '-', $schoolYear->getName()) : '')
            . '_' . date('Ymd_His') . '.xlsx';

        $response = new StreamedResponse(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
        });
        $response->headers->set('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $response->headers->set('Content-Disposition', 'attachment; filename="' . $filename . '"');
        $response->headers->set('Cache-Control', 'max-age=0');

        return $response;
    }

    /**
     * Liste imprimable (PDF) de tous les inscrits de l'année scolaire courante,
     * regroupés par classe (classes triées par niveau puis par nom), avec l'âge de
     * chaque élève devant son nom.
     */
    #[Route('/inscrits/imprimer', name: 'enrolled_print', methods: ['GET'])]
    public function enrolledPrint(RegistrationRepository $registrationRepository): Response
    {
        $school = $this->schoolContextService->getCurrentSchool();
        $schoolYear = $this->schoolContextService->getCurrentSchoolYear();

        if (!$school) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement pour imprimer les inscrits.');
            return $this->redirectToRoute('admin_student_index');
        }

        $registrations = $registrationRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId());
        $today = new \DateTimeImmutable('today');

        // Photos incorporées en base64 (Dompdf ne charge pas les fichiers distants).
        $publicDir = $this->getParameter('kernel.project_dir') . '/public/';
        $toDataUri = static function (?string $relative) use ($publicDir): ?string {
            if (!$relative) {
                return null;
            }
            $path = $publicDir . ltrim($relative, '/');
            if (!is_file($path)) {
                return null;
            }
            $mime = mime_content_type($path) ?: 'image/jpeg';
            return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path));
        };

        // Regroupement par classe ; les élèves restent triés par nom (ordre du repository).
        $groups = [];
        foreach ($registrations as $reg) {
            $classroom = $reg->getClassroom();
            $key = $classroom ? (string) $classroom->getId() : 'none';
            if (!isset($groups[$key])) {
                $groups[$key] = [
                    'name' => $classroom?->getName() ?? 'Sans classe',
                    'levelOrder' => $classroom?->getLevel()?->getOrderNumber() ?? PHP_INT_MAX,
                    'students' => [],
                ];
            }
            $student = $reg->getStudent();
            $birth = $student?->getDateOfBirth() ?? $reg->getPreRegistration()?->getDateOfBirth();
            $groups[$key]['students'][] = [
                'lastName' => $student?->getLastName() ?? $reg->getPreRegistration()?->getLastName(),
                'firstName' => $student?->getFirstName() ?? $reg->getPreRegistration()?->getFirstName(),
                'matricule' => $student?->getMatriculeInterne() ?: $student?->getMatriculeNational(),
                'gender' => $student?->getGender(),
                'dateOfBirth' => $birth,
                'age' => $birth ? $birth->diff($today)->y : null,
                'photo' => $toDataUri($student?->getPhoto() ?: $reg->getPreRegistration()?->getPhoto()),
            ];
        }

        uasort($groups, function (array $a, array $b) {
            if ($a['name'] === 'Sans classe' || $b['name'] === 'Sans classe') {
                return ($a['name'] === 'Sans classe') <=> ($b['name'] === 'Sans classe');
            }
            return [$a['levelOrder'], $a['name']] <=> [$b['levelOrder'], $b['name']];
        });

        $logoData = null;
        if ($school->getLogo()) {
            $logoPath = $this->getParameter('kernel.project_dir') . '/public/' . ltrim($school->getLogo(), '/');
            if (is_file($logoPath)) {
                $mime = mime_content_type($logoPath) ?: 'image/png';
                $logoData = 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($logoPath));
            }
        }

        $html = $this->renderView('registration/enrolled_print_pdf.html.twig', [
            'groups' => array_values($groups),
            'total' => count($registrations),
            'school' => $school,
            'school_year' => $schoolYear,
            'logo_data' => $logoData,
            'generated_at' => new \DateTime(),
        ]);

        $options = new Options();
        $options->set('defaultFont', 'Helvetica');
        $options->set('isHtml5ParserEnabled', true);
        $options->set('isRemoteEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'portrait');
        $dompdf->render();

        $filename = 'LISTE_INSCRITS_PAR_CLASSE'
            . ($schoolYear ? '_' . str_replace(['/', ' '], '-', $schoolYear->getName()) : '') . '.pdf';

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s"', $filename),
        ]);
    }

    /**
     * Inscription d'un élève à partir d'une préinscription validée. Le formulaire
     * (RegistrationEnrollType) expose la préinscription, la classe et les champs de
     * l'inscription (redoublant, boursier). À la soumission, EnrollmentService
     * crée/réutilise l'élève, crée l'inscription et affecte les frais ; on applique
     * ensuite les champs choisis.
     */
    #[Route('/new', name: 'new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        PreRegistrationRepository $preRegistrationRepository,
        ClassroomRepository $classroomRepository,
        RegistrationRepository $registrationRepository
    ): Response {
        $school = $this->schoolContextService->getCurrentSchool();
        $schoolYear = $this->schoolContextService->getCurrentSchoolYear();

        if (!$school) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement pour créer une inscription.');
            return $this->redirectToRoute('admin_student_index');
        }

        // Préinscriptions validées disponibles : conditionnent l'affichage du formulaire.
        $preRegistrations = $preRegistrationRepository->findReadyForEnrollment($school->getId(), $schoolYear?->getId());

        // Capacité des classes : on exclut du choix les classes pleines (capacité atteinte)
        // et on affiche les places restantes sur les classes disponibles.
        $classrooms = $classroomRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId());
        $enrolledByClassroom = $registrationRepository->countActiveByClassroom($school->getId(), $schoolYear?->getId());
        $fullClassroomIds = [];
        $remainingByClassroom = [];
        foreach ($classrooms as $classroom) {
            $capacity = $classroom->getCapacity();
            if ($capacity === null) {
                continue; // capacité non renseignée : pas de limite.
            }
            $remaining = $capacity - ($enrolledByClassroom[$classroom->getId()] ?? 0);
            $remainingByClassroom[$classroom->getId()] = $remaining;
            if ($remaining <= 0) {
                $fullClassroomIds[] = $classroom->getId();
            }
        }

        // Classes disponibles (non pleines) regroupées par niveau : sert au JS pour
        // n'afficher, à la sélection d'une préinscription, que les classes de SON niveau.
        $classroomsByLevel = [];
        $allAvailable = [];
        foreach ($classrooms as $classroom) {
            if (in_array($classroom->getId(), $fullClassroomIds, true)) {
                continue;
            }
            $entry = [
                'id' => $classroom->getId(),
                'name' => $classroom->getName(),
                'remaining' => $remainingByClassroom[$classroom->getId()] ?? null,
            ];
            $allAvailable[] = $entry;
            $levelId = $classroom->getLevel()?->getId();
            if ($levelId) {
                $classroomsByLevel[$levelId][] = $entry;
            }
        }

        // Pour chaque préinscription : les classes de son niveau demandé. Si la
        // préinscription n'a pas de niveau, on propose toutes les classes disponibles.
        $enrollData = [];
        foreach ($preRegistrations as $preReg) {
            $levelId = $preReg->getRequestedLevel()?->getId();
            $enrollData[$preReg->getId()] = [
                'level' => $preReg->getRequestedLevel()?->getName(),
                'classes' => $levelId ? ($classroomsByLevel[$levelId] ?? []) : $allAvailable,
            ];
        }

        $form = $this->createForm(RegistrationEnrollType::class, null, [
            'excluded_classroom_ids' => $fullClassroomIds,
            'remaining_by_classroom' => $remainingByClassroom,
        ]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $data = $form->getData();
            /** @var PreRegistration $preRegistration */
            $preRegistration = $data['preRegistration'];
            /** @var Classroom|null $classroom */
            $classroom = $data['classroom'];

            if ($preRegistration->getStatus() !== 'validated'
                || $preRegistration->getSchool()?->getId() !== $school->getId()) {
                $this->addFlash('error', 'Préinscription introuvable ou non valide pour l\'inscription.');
                return $this->redirectToRoute('admin_registration_new');
            }

            // Aucune classe choisie → affectation automatique. On remplit une classe
            // avant d'ouvrir la suivante : on prend la PREMIÈRE classe non pleine du
            // niveau demandé (ordre alphabétique), sans équilibrage entre classes.
            if ($classroom === null) {
                $requestedLevel = $preRegistration->getRequestedLevel();
                $candidates = [];
                foreach ($classrooms as $candidate) {
                    if (in_array($candidate->getId(), $fullClassroomIds, true)) {
                        continue; // classe pleine
                    }
                    if ($requestedLevel !== null && $candidate->getLevel()?->getId() !== $requestedLevel->getId()) {
                        continue; // niveau différent
                    }
                    $candidates[] = $candidate;
                }
                usort($candidates, fn (Classroom $a, Classroom $b) => strcmp((string) $a->getName(), (string) $b->getName()));
                $classroom = $candidates[0] ?? null;

                if ($classroom === null) {
                    $this->addFlash('error', $requestedLevel !== null
                        ? sprintf('Aucune classe non pleine disponible pour le niveau %s.', $requestedLevel->getName())
                        : 'Aucune classe non pleine disponible pour cette inscription.');
                    return $this->redirectToRoute('admin_registration_new');
                }
            }

            // Garde-fou : la classe a pu se remplir entre l'affichage et la soumission.
            if (in_array($classroom->getId(), $fullClassroomIds, true)) {
                $this->addFlash('error', sprintf('La classe %s est complète.', $classroom->getName()));
                return $this->redirectToRoute('admin_registration_new');
            }

            // Sécurité (indépendante du JS) : la classe doit appartenir au niveau
            // demandé par la préinscription.
            $requestedLevel = $preRegistration->getRequestedLevel();
            if ($requestedLevel !== null && $classroom->getLevel()?->getId() !== $requestedLevel->getId()) {
                $this->addFlash('error', sprintf(
                    'La classe %s n\'appartient pas au niveau demandé (%s).',
                    $classroom->getName(),
                    $requestedLevel->getName()
                ));
                return $this->redirectToRoute('admin_registration_new');
            }

            try {
                $registration = $this->enrollmentService->enrollFromPreRegistration($preRegistration, $classroom, $schoolYear);
            } catch (\RuntimeException $e) {
                $this->addFlash('error', $e->getMessage());
                return $this->redirectToRoute('admin_registration_new');
            }

            // Application des champs choisis sur le formulaire d'inscription.
            $registration->setIsRepeating((bool) $data['isRepeating']);
            $registration->setBoursier((bool) $data['boursier']);
            // Statut « active » par défaut (entité Registration::$isActive = true).
            $this->entityManager->flush();

            $verbe = $preRegistration->isReturning() ? 'réinscrit' : 'inscrit';
            $this->addFlash('success', sprintf(
                'L\'élève %s a été %s avec succès en classe de %s.',
                $registration->getStudent()?->getFullName(),
                $verbe,
                $classroom->getName()
            ));

            return $this->redirectToRoute('admin_registration_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('registration/new.html.twig', [
            'form' => $form,
            'preRegistrations' => $preRegistrations,
            'enroll_data' => $enrollData,
            'current_school_year' => $schoolYear,
        ]);
    }

    /**
     * Inscription en masse des élèves d'un niveau : on sélectionne plusieurs
     * préinscriptions validées du niveau et le système les affecte automatiquement aux
     * classes du niveau par remplissage séquentiel (on remplit entièrement une classe,
     * dans l'ordre, avant d'ouvrir la suivante).
     */
    #[Route('/niveau/{id}', name: 'level', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function levelEnroll(
        Level $level,
        Request $request,
        PreRegistrationRepository $preRegistrationRepository,
        ClassroomRepository $classroomRepository,
        RegistrationRepository $registrationRepository
    ): Response {
        $school = $this->schoolContextService->getCurrentSchool();
        $schoolYear = $this->schoolContextService->getCurrentSchoolYear();

        if (!$school || $level->getSchool()?->getId() !== $school->getId()) {
            $this->addFlash('error', 'Niveau introuvable pour l\'établissement courant.');
            return $this->redirectToRoute('admin_registration_index');
        }

        // Préinscriptions validées de CE niveau, en attente d'inscription, en excluant
        // les élèves déjà inscrits pour l'année (pas de seconde classe).
        $yearId = $schoolYear?->getId();
        $pending = array_values(array_filter(
            $preRegistrationRepository->findReadyForEnrollment($school->getId(), $yearId),
            fn (PreRegistration $p) => $p->getRequestedLevel()?->getId() === $level->getId()
                && !$this->isAlreadyRegistered($p, $yearId, $registrationRepository)
        ));

        // Classes du niveau avec places restantes (ordre : numéro/nom).
        $enrolledByClassroom = $registrationRepository->countActiveByClassroom($school->getId(), $schoolYear?->getId());
        $classes = [];
        foreach ($classroomRepository->findBySchoolAndYear($school->getId(), $schoolYear?->getId()) as $classroom) {
            if ($classroom->getLevel()?->getId() !== $level->getId()) {
                continue;
            }
            $capacity = $classroom->getCapacity();
            $classes[] = [
                'classroom' => $classroom,
                'count' => $enrolledByClassroom[$classroom->getId()] ?? 0,
                'capacity' => $capacity,
                'remaining' => $capacity !== null ? max(0, $capacity - ($enrolledByClassroom[$classroom->getId()] ?? 0)) : null,
            ];
        }

        // Ordre stable (alphabétique) : le remplissage séquentiel remplit une classe
        // avant d'ouvrir la suivante en suivant cet ordre.
        usort($classes, fn (array $a, array $b) => strcmp((string) $a['classroom']->getName(), (string) $b['classroom']->getName()));

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('level_enroll' . $level->getId(), (string) $request->request->get('_token'))) {
                $this->addFlash('error', 'Jeton de sécurité invalide, veuillez réessayer.');
                return $this->redirectToRoute('admin_registration_level', ['id' => $level->getId()]);
            }

            $selectedIds = array_map('intval', (array) $request->request->all('pre_registrations'));
            if ($selectedIds === []) {
                $this->addFlash('warning', 'Veuillez sélectionner au moins un élève à inscrire.');
                return $this->redirectToRoute('admin_registration_level', ['id' => $level->getId()]);
            }

            // Préinscriptions sélectionnées (dans l'ordre de la liste affichée).
            $byId = [];
            foreach ($pending as $p) {
                $byId[$p->getId()] = $p;
            }
            $selected = [];
            foreach ($selectedIds as $id) {
                if (isset($byId[$id])) {
                    $selected[] = $byId[$id];
                }
            }

            // Affectation automatique : remplissage séquentiel. On remplit entièrement
            // une classe (dans l'ordre) avant d'ouvrir la suivante — pas d'équilibrage.
            $remaining = [];
            $count = [];
            foreach ($classes as $c) {
                $cid = $c['classroom']->getId();
                $remaining[$cid] = $c['remaining']; // null = illimité
                $count[$cid] = $c['count'];          // effectif courant
            }

            $enrolled = 0;
            $placedByClass = [];
            $unplaced = [];
            $errors = 0;
            $seenStudentIds = []; // dédoublonnage : un élève n'est inscrit qu'une fois

            foreach ($selected as $preReg) {
                // Un même élève (ancien élève) sélectionné via plusieurs préinscriptions
                // n'est inscrit qu'une seule fois (jamais dans deux classes).
                $existingStudentId = $preReg->getExistingStudent()?->getId();
                if ($existingStudentId !== null && isset($seenStudentIds[$existingStudentId])) {
                    continue;
                }

                // Première classe (dans l'ordre) ayant encore de la place : on remplit
                // une classe avant de passer à la suivante.
                $target = null;
                foreach ($classes as $c) {
                    $cid = $c['classroom']->getId();
                    $hasSpace = $remaining[$cid] === null || $remaining[$cid] > 0;
                    if ($hasSpace) {
                        $target = $c['classroom'];
                        break;
                    }
                }

                if ($target === null) {
                    $unplaced[] = $preReg->getFullName();
                    continue;
                }

                try {
                    $registration = $this->enrollmentService->enrollFromPreRegistration($preReg, $target, $schoolYear);
                    $registration->setIsRepeating($preReg->isRepeating());
                    $tid = $target->getId();
                    $count[$tid]++;
                    if ($remaining[$tid] !== null) {
                        $remaining[$tid]--;
                    }
                    $enrolled++;
                    $placedByClass[$target->getName()] = ($placedByClass[$target->getName()] ?? 0) + 1;
                    if ($existingStudentId !== null) {
                        $seenStudentIds[$existingStudentId] = true;
                    }
                } catch (\RuntimeException $e) {
                    $errors++;
                }
            }

            $this->entityManager->flush();

            if ($enrolled > 0) {
                $detail = [];
                foreach ($placedByClass as $name => $n) {
                    $detail[] = sprintf('%s : %d', $name, $n);
                }
                $this->addFlash('success', sprintf(
                    '%d élève(s) inscrit(s) automatiquement (%s).',
                    $enrolled,
                    implode(' · ', $detail)
                ));
            }
            if ($unplaced !== []) {
                $this->addFlash('warning', sprintf(
                    'Plus de place dans les classes du niveau : %d élève(s) non inscrit(s) (%s).',
                    count($unplaced),
                    implode(', ', $unplaced)
                ));
            }
            if ($errors > 0) {
                $this->addFlash('error', sprintf('%d inscription(s) ont échoué (élève déjà inscrit ?).', $errors));
            }

            return $this->redirectToRoute('admin_registration_level', ['id' => $level->getId()], Response::HTTP_SEE_OTHER);
        }

        $totalSeats = 0;
        $unlimited = false;
        foreach ($classes as $c) {
            if ($c['remaining'] === null) {
                $unlimited = true;
            } else {
                $totalSeats += $c['remaining'];
            }
        }

        return $this->render('registration/level.html.twig', [
            'level' => $level,
            'pending' => $pending,
            'classes' => $classes,
            'total_seats' => $totalSeats,
            'unlimited' => $unlimited,
            'current_school_year' => $schoolYear,
        ]);
    }

    /**
     * Vrai si la préinscription concerne un élève (ancien élève) déjà inscrit pour
     * l'année : on évite ainsi de l'inscrire dans une seconde classe.
     */
    private function isAlreadyRegistered(PreRegistration $preReg, ?int $yearId, RegistrationRepository $registrationRepository): bool
    {
        $student = $preReg->getExistingStudent();

        return $student !== null
            && $student->getId() !== null
            && $registrationRepository->findOneByStudentAndYear($student->getId(), $yearId) !== null;
    }

    #[Route('/{id}/edit', name: 'edit', methods: ['GET', 'POST'])]
    public function edit(Request $request, Registration $registration): Response
    {
        $form = $this->createForm(RegistrationType::class, $registration);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', 'L\'inscription a été modifiée avec succès.');

            return $this->redirectToRoute('admin_registration_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('registration/edit.html.twig', [
            'registration' => $registration,
            'form' => $form,
        ]);
    }

    #[Route('/{id}/delete', name: 'delete', methods: ['POST'])]
    #[IsGranted('ROLE_ADMIN')]
    public function delete(Request $request, Registration $registration): Response
    {
        if ($this->isCsrfTokenValid('delete' . $registration->getId(), $request->request->get('_token'))) {
            $this->deleteEntity(
                $this->entityManager,
                $registration,
                'L\'inscription a été supprimée avec succès.',
                'Suppression impossible : cette inscription est liée à des frais ou paiements existants.'
            );
        }

        return $this->redirectToRoute('admin_registration_index', [], Response::HTTP_SEE_OTHER);
    }

    /**
     * Suppression définitive d'inscriptions (super-administrateur) : chaque inscription
     * est supprimée avec ses frais de l'année et leurs paiements (+ écritures
     * comptables). L'élève et sa préinscription sont conservés.
     */
    #[Route('/bulk-delete', name: 'bulk_delete', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function bulkDelete(
        Request $request,
        RegistrationRepository $registrationRepository,
        \App\Service\CascadeDeletionService $cascadeDeletion,
        \Doctrine\Persistence\ManagerRegistry $registry
    ): Response {
        $back = $request->headers->get('referer') ?: $this->generateUrl('admin_registration_enrolled');
        if (!$this->isCsrfTokenValid('bulk_delete_registrations', (string) $request->request->get('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide. Veuillez réessayer.');
            return $this->redirect($back);
        }

        $school = $this->schoolContextService->getCurrentSchool();
        $deleted = 0;
        $failed = [];

        foreach (array_unique(array_filter(array_map('intval', $request->request->all('ids')))) as $id) {
            $registration = $registrationRepository->find($id);
            if (!$registration || ($school && $registration->getSchool()?->getId() !== $school->getId())) {
                continue;
            }
            $label = $registration->getStudent()?->getFullName() ?? ('#' . $id);

            try {
                $cascadeDeletion->deleteRegistration($registration);
                $deleted++;
            } catch (\Throwable) {
                $registry->resetManager();
                $failed[] = $label;
            }
        }

        if ($deleted > 0) {
            $this->addFlash('success', sprintf('%d inscription(s) supprimée(s) avec leurs frais et paiements.', $deleted));
        }
        if ($failed) {
            $this->addFlash('error', sprintf('Suppression impossible pour : %s.', implode(', ', $failed)));
        }

        return $this->redirect($back);
    }

    #[Route('/{id}/toggle', name: 'toggle', methods: ['POST'])]
    public function toggle(Request $request, Registration $registration): Response
    {
        if ($this->isCsrfTokenValid('toggle' . $registration->getId(), $request->request->get('_token'))) {
            $registration->setIsActive(!$registration->isActive());
            $this->entityManager->flush();

            $status = $registration->isActive() ? 'réactivée' : 'annulée';
            $this->addFlash('success', "L'inscription a été {$status} avec succès.");
        }

        return $this->redirectToRoute('admin_registration_index', [], Response::HTTP_SEE_OTHER);
    }
}
