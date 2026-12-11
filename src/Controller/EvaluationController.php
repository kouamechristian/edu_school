<?php

namespace App\Controller;

use App\Controller\Concern\HandlesEntityDeletion;
use App\Entity\Classroom;
use App\Entity\Evaluation;
use App\Entity\Grade;
use App\Entity\User;
use App\Form\EvaluationType;
use App\Repository\ClassroomRepository;
use App\Repository\CourseRepository;
use App\Repository\EvaluationRepository;
use App\Repository\GradeRepository;
use App\Repository\PeriodRepository;
use App\Repository\StudentRepository;
use App\Repository\SubjectRepository;
use App\Service\GradeCalculationService;
use App\Service\SchoolContextService;
use App\Service\SubjectAverageSheetService;
use Dompdf\Dompdf;
use Dompdf\Options;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/admin/evaluations')]
// Enseignants (et hiérarchie) + opérateurs de saisie, qui saisissent les notes pour les enseignants.
#[IsGranted(new Expression("is_granted('ROLE_ENSEIGNANT') or is_granted('ROLE_OPERATEUR_DE_SAISIR')"))]
class EvaluationController extends AbstractController
{
    use HandlesEntityDeletion;

    /**
     * Un enseignant « simple » ne voit et ne crée que SES évaluations. Le directeur
     * (et au-dessus) comme l'opérateur de saisie travaillent sur tout l'établissement.
     */
    private function isRestrictedToOwnEvaluations(): bool
    {
        return $this->isGranted('ROLE_ENSEIGNANT')
            && !$this->isGranted('ROLE_DIRECTEUR')
            && !$this->isGranted('ROLE_OPERATEUR_DE_SAISIR');
    }

    #[Route('/', name: 'admin_evaluation_index', methods: ['GET'])]
    public function index(
        EvaluationRepository $evaluationRepository,
        ClassroomRepository $classroomRepository,
        PeriodRepository $periodRepository,
        SchoolContextService $contextService,
        Request $request,
        \Knp\Component\Pager\PaginatorInterface $paginator
    ): Response {
        $currentSchool = $contextService->getCurrentSchool();
        $currentYear = $contextService->getCurrentSchoolYear();
        
        if (!$currentSchool || !$currentYear) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement et une année scolaire.');
            return $this->render('evaluation/index.html.twig', [
                'evaluations' => [],
                'classrooms' => [],
                'periods' => [],
            ]);
        }

        $classrooms = $classroomRepository->findBySchool($currentSchool->getId());
        $periods = $periodRepository->findBySchoolAndYear(
            $currentSchool->getId(),
            $currentYear->getId()
        );

        $selectedClassroom = $request->query->getInt('classroom') ?: null;
        $selectedPeriod = $request->query->getInt('period') ?: null;

        // Un enseignant « simple » (sans rôle directeur) ne voit que SES évaluations.
        $user = $this->getUser();
        $restrictToTeacher = $this->isRestrictedToOwnEvaluations();
        $teacherId = ($restrictToTeacher && $user instanceof User) ? $user->getId() : null;

        // Par défaut (sans filtre), on affiche toutes les évaluations de l'établissement / année.
        $evaluations = $evaluationRepository->findFiltered(
            $currentSchool->getId(),
            $currentYear->getId(),
            $selectedClassroom,
            $selectedPeriod,
            $teacherId
        );
        $evaluations = $paginator->paginate($evaluations, $request->query->getInt('page', 1), 50);

        return $this->render('evaluation/index.html.twig', [
            'evaluations' => $evaluations,
            'classrooms' => $classrooms,
            'periods' => $periods,
            'selected_classroom' => $selectedClassroom,
            'selected_period' => $selectedPeriod,
            'current_school' => $currentSchool,
            'current_year' => $currentYear,
        ]);
    }

    #[Route('/new', name: 'admin_evaluation_new', methods: ['GET', 'POST'])]
    public function new(
        Request $request,
        EntityManagerInterface $entityManager,
        SchoolContextService $contextService
    ): Response {
        $currentSchool = $contextService->getCurrentSchool();
        
        if (!$currentSchool) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement.');
            return $this->redirectToRoute('admin_evaluation_index');
        }

        $evaluation = new Evaluation();
        // Un enseignant « simple » : pré-sélectionner lui-même comme enseignant.
        if ($this->isRestrictedToOwnEvaluations()) {
            $evaluation->setTeacher($this->getUser());
        }
        $form = $this->createForm(EvaluationType::class, $evaluation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->persist($evaluation);
            $entityManager->flush();

            $this->addFlash('success', 'L\'évaluation a été créée avec succès.');
            return $this->redirectToRoute('admin_evaluation_grades', ['id' => $evaluation->getId()]);
        }

        return $this->render('evaluation/new.html.twig', [
            'evaluation' => $evaluation,
            'form' => $form,
        ]);
    }

    /**
     * Matières liées au niveau d'une classe (JSON) — alimente le sélecteur de matières
     * en cascade sur le formulaire d'évaluation.
     */
    #[Route('/subjects-by-classroom/{id}', name: 'admin_evaluation_subjects_by_classroom', methods: ['GET'])]
    public function subjectsByClassroom(
        Classroom $classroom,
        SubjectRepository $subjectRepository,
        CourseRepository $courseRepository
    ): JsonResponse {
        $schoolId = $classroom->getSchool()?->getId();
        $level = $classroom->getLevel();

        $subjects = $level
            ? $subjectRepository->findBySchoolAndLevel($schoolId, $level->getId())
            : $subjectRepository->findBySchool($schoolId);

        // Enseignant « simple » : restreindre à ses propres matières.
        $allowed = $this->allowedSubjectIds($courseRepository);

        $data = [];
        foreach ($subjects as $subject) {
            if ($allowed !== null && !isset($allowed[$subject->getId()])) {
                continue;
            }
            $data[] = ['id' => $subject->getId(), 'name' => $subject->getName()];
        }

        return new JsonResponse(['subjects' => $data, 'level' => $level?->getName()]);
    }

    /**
     * Matières autorisées (id => true) pour un enseignant « simple » ; null = toutes.
     */
    private function allowedSubjectIds(CourseRepository $courseRepository): ?array
    {
        if (!$this->isRestrictedToOwnEvaluations()) {
            return null;
        }

        $allowed = [];
        $user = $this->getUser();
        if ($user instanceof User) {
            foreach ($courseRepository->findByTeacher($user->getId()) as $course) {
                if ($course->getSubject()) {
                    $allowed[$course->getSubject()->getId()] = true;
                }
            }
            foreach ($user->getTeachingSubjects() as $subject) {
                $allowed[$subject->getId()] = true;
            }
        }

        return $allowed;
    }

    /**
     * Moyennes par matière : choix de la classe, de la matière et de la période,
     * aperçu à l'écran puis impression PDF.
     */
    #[Route('/moyennes', name: 'admin_evaluation_averages', methods: ['GET'])]
    public function averages(
        Request $request,
        ClassroomRepository $classroomRepository,
        PeriodRepository $periodRepository,
        SubjectRepository $subjectRepository,
        CourseRepository $courseRepository,
        SchoolContextService $contextService,
        SubjectAverageSheetService $sheetService
    ): Response {
        $currentSchool = $contextService->getCurrentSchool();
        $currentYear = $contextService->getCurrentSchoolYear();

        if (!$currentSchool || !$currentYear) {
            $this->addFlash('warning', 'Veuillez sélectionner un établissement et une année scolaire.');
            return $this->redirectToRoute('admin_evaluation_index');
        }

        $selection = $this->resolveAverageSelection($request, $classroomRepository, $periodRepository, $subjectRepository, $courseRepository, $currentSchool->getId(), $currentYear->getId());

        return $this->render('evaluation/averages.html.twig', [
            'classrooms' => $classroomRepository->findBySchool($currentSchool->getId()),
            'periods' => $periodRepository->findBySchoolAndYear($currentSchool->getId(), $currentYear->getId()),
            'selected_classroom' => $selection['classroom']?->getId(),
            'selected_subject' => $selection['subject'],
            'selected_period' => $selection['period']?->getId(),
            'sheet' => $selection['complete'] ? $sheetService->build($selection['classroom'], $selection['subject'], $selection['period']) : null,
            'current_school' => $currentSchool,
            'current_year' => $currentYear,
        ]);
    }

    #[Route('/moyennes/pdf', name: 'admin_evaluation_averages_pdf', methods: ['GET'])]
    public function averagesPdf(
        Request $request,
        ClassroomRepository $classroomRepository,
        PeriodRepository $periodRepository,
        SubjectRepository $subjectRepository,
        CourseRepository $courseRepository,
        SchoolContextService $contextService,
        SubjectAverageSheetService $sheetService
    ): Response {
        $currentSchool = $contextService->getCurrentSchool();
        $currentYear = $contextService->getCurrentSchoolYear();
        if (!$currentSchool || !$currentYear) {
            throw $this->createNotFoundException();
        }

        $selection = $this->resolveAverageSelection($request, $classroomRepository, $periodRepository, $subjectRepository, $courseRepository, $currentSchool->getId(), $currentYear->getId());
        if (!$selection['complete']) {
            $this->addFlash('warning', 'Sélectionnez une classe, une matière et une période.');
            return $this->redirectToRoute('admin_evaluation_averages', $request->query->all());
        }

        $sheet = $sheetService->build($selection['classroom'], $selection['subject'], $selection['period']);
        $html = $this->renderView('evaluation/averages_pdf.html.twig', array_merge($sheet, [
            'logo_data' => $this->imageDataUri($currentSchool->getLogo()),
            'generated_at' => new \DateTime(),
        ]));

        $options = new Options();
        $options->set('defaultFont', 'Helvetica');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        // Paysage au-delà de 6 évaluations pour garder des colonnes lisibles.
        $dompdf->setPaper('A4', \count($sheet['evaluations']) > 6 ? 'landscape' : 'portrait');
        $dompdf->render();

        $filename = sprintf(
            'MOYENNES_%s_%s_%s.pdf',
            $selection['classroom']->getName(),
            $selection['period']->getName(),
            $selection['subject']->getName()
        );
        $filename = preg_replace('/[^A-Za-z0-9_.-]+/', '_', strtoupper(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $filename) ?: $filename));

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s"', $filename),
        ]);
    }

    /**
     * Matrice des moyennes (PDF paysage) d'une classe pour une période : moyenne et
     * rang de chaque élève dans chaque matière, moyenne générale et rang, moyenne
     * de la classe par matière.
     */
    #[Route('/matrice/pdf', name: 'admin_evaluation_matrix_pdf', methods: ['GET'])]
    public function matrixPdf(
        Request $request,
        ClassroomRepository $classroomRepository,
        PeriodRepository $periodRepository,
        SchoolContextService $contextService,
        GradeCalculationService $gradeCalculationService
    ): Response {
        $currentSchool = $contextService->getCurrentSchool();
        $currentYear = $contextService->getCurrentSchoolYear();
        if (!$currentSchool || !$currentYear) {
            throw $this->createNotFoundException();
        }

        $classroom = ($id = $request->query->getInt('classroom')) ? $classroomRepository->find($id) : null;
        if ($classroom && $classroom->getSchool()?->getId() !== $currentSchool->getId()) {
            $classroom = null;
        }
        $period = ($id = $request->query->getInt('period')) ? $periodRepository->find($id) : null;
        if ($period && ($period->getSchool()?->getId() !== $currentSchool->getId() || $period->getSchoolYear()?->getId() !== $currentYear->getId())) {
            $period = null;
        }
        if (!$classroom || !$period || !$classroom->getLevel()) {
            $this->addFlash('warning', 'Sélectionnez une classe et une période pour éditer la matrice des moyennes.');

            return $this->redirectToRoute('admin_evaluation_index', $request->query->all());
        }

        // Toutes les matières de la classe y figurent : un enseignant « simple » n'y a
        // accès que s'il est le professeur principal de la classe.
        if ($this->isRestrictedToOwnEvaluations() && $classroom->getMainTeacher() !== $this->getUser()) {
            throw $this->createAccessDeniedException('Réservé à la direction et au professeur principal de la classe.');
        }

        $matrix = $gradeCalculationService->generateMatrix($period, $classroom);
        $html = $this->renderView('evaluation/matrix_pdf.html.twig', array_merge($matrix, [
            'logo_data' => $this->imageDataUri($currentSchool->getLogo()),
        ]));

        $options = new Options();
        $options->set('defaultFont', 'Helvetica');
        $options->set('isHtml5ParserEnabled', true);

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml($html);
        $dompdf->setPaper('A4', 'landscape');
        $dompdf->render();

        $filename = sprintf('MATRICE_%s_%s.pdf', $classroom->getName(), $period->getName());
        $filename = preg_replace('/[^A-Za-z0-9_.-]+/', '_', strtoupper(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $filename) ?: $filename));

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => sprintf('inline; filename="%s"', $filename),
        ]);
    }

    /**
     * Lit classe / matière / période depuis la requête en vérifiant qu'elles appartiennent
     * à l'établissement et à l'année courants (et aux matières de l'enseignant le cas échéant).
     *
     * @return array{classroom: ?Classroom, subject: ?\App\Entity\Subject, period: ?\App\Entity\Period, complete: bool}
     */
    private function resolveAverageSelection(
        Request $request,
        ClassroomRepository $classroomRepository,
        PeriodRepository $periodRepository,
        SubjectRepository $subjectRepository,
        CourseRepository $courseRepository,
        int $schoolId,
        int $yearId
    ): array {
        $classroom = ($id = $request->query->getInt('classroom')) ? $classroomRepository->find($id) : null;
        if ($classroom && $classroom->getSchool()?->getId() !== $schoolId) {
            $classroom = null;
        }

        $period = ($id = $request->query->getInt('period')) ? $periodRepository->find($id) : null;
        if ($period && ($period->getSchool()?->getId() !== $schoolId || $period->getSchoolYear()?->getId() !== $yearId)) {
            $period = null;
        }

        $subject = ($id = $request->query->getInt('subject')) ? $subjectRepository->find($id) : null;
        if ($subject && $subject->getSchool() && $subject->getSchool()->getId() !== $schoolId) {
            $subject = null;
        }
        $allowed = $this->allowedSubjectIds($courseRepository);
        if ($subject && $allowed !== null && !isset($allowed[$subject->getId()])) {
            $subject = null;
        }

        return [
            'classroom' => $classroom,
            'subject' => $subject,
            'period' => $period,
            'complete' => $classroom && $subject && $period,
        ];
    }

    private function imageDataUri(?string $relativePath): ?string
    {
        if (!$relativePath) {
            return null;
        }

        $path = $this->getParameter('kernel.project_dir') . '/public/' . ltrim($relativePath, '/');
        if (!is_file($path)) {
            return null;
        }

        $mime = mime_content_type($path) ?: 'image/png';

        return 'data:' . $mime . ';base64,' . base64_encode((string) file_get_contents($path));
    }

    #[Route('/{id}/show', name: 'admin_evaluation_show', methods: ['GET'])]
    public function show(
        Evaluation $evaluation,
        GradeRepository $gradeRepository
    ): Response {
        $grades = $gradeRepository->findByEvaluation($evaluation->getId());
        $statistics = $gradeRepository->getEvaluationStatistics($evaluation->getId());

        return $this->render('evaluation/show.html.twig', [
            'evaluation' => $evaluation,
            'grades' => $grades,
            'statistics' => $statistics,
        ]);
    }

    #[Route('/{id}/edit', name: 'admin_evaluation_edit', methods: ['GET', 'POST'])]
    public function edit(
        Request $request,
        Evaluation $evaluation,
        EntityManagerInterface $entityManager
    ): Response {
        $form = $this->createForm(EvaluationType::class, $evaluation);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $entityManager->flush();

            $this->addFlash('success', 'L\'évaluation a été modifiée avec succès.');
            return $this->redirectToRoute('admin_evaluation_index', [], Response::HTTP_SEE_OTHER);
        }

        return $this->render('evaluation/edit.html.twig', [
            'evaluation' => $evaluation,
            'form' => $form,
        ]);
    }

    /**
     * Suppression d'une évaluation, réservée au super-admin : ses notes sont supprimées avec elle.
     */
    #[Route('/{id}/delete', name: 'admin_evaluation_delete', methods: ['POST'])]
    #[IsGranted('ROLE_SUPER_ADMIN')]
    public function delete(
        Request $request,
        Evaluation $evaluation,
        EntityManagerInterface $entityManager
    ): Response {
        if (!$this->isCsrfTokenValid('delete'.$evaluation->getId(), $request->getPayload()->getString('_token'))) {
            $this->addFlash('error', 'Jeton de sécurité invalide, suppression annulée.');
        } elseif ($evaluation->isLockedByBulletin()) {
            // Les notes ont servi à un bulletin : les supprimer fausserait les bulletins déjà générés.
            $this->addFlash('warning', 'Suppression impossible : un bulletin a déjà été généré pour cette évaluation.');
        } else {
            // Les notes référencent l'évaluation (clé étrangère sans cascade) : les retirer d'abord,
            // dans une transaction pour ne pas perdre les notes si l'évaluation ne peut être supprimée.
            $connection = $entityManager->getConnection();
            $connection->beginTransaction();
            $entityManager->createQueryBuilder()
                ->delete(Grade::class, 'g')
                ->where('g.evaluation = :evaluation')
                ->setParameter('evaluation', $evaluation->getId())
                ->getQuery()
                ->execute();

            $deleted = $this->deleteEntity(
                $entityManager,
                $evaluation,
                "L'évaluation et ses notes ont été supprimées avec succès.",
                "Suppression impossible : cette évaluation est encore liée à d'autres données."
            );
            $deleted ? $connection->commit() : $connection->rollBack();
        }

        return $this->redirectToRoute('admin_evaluation_index', array_filter([
            'classroom' => $request->getPayload()->getInt('classroom') ?: null,
            'period' => $request->getPayload()->getInt('period') ?: null,
        ]), Response::HTTP_SEE_OTHER);
    }

    #[Route('/{id}/grades', name: 'admin_evaluation_grades', methods: ['GET', 'POST'])]
    public function grades(
        Evaluation $evaluation,
        GradeRepository $gradeRepository,
        StudentRepository $studentRepository,
        EntityManagerInterface $entityManager,
        Request $request
    ): Response {
        // Protection : la saisie n'est possible que tant que l'évaluation est
        // éditable (ni validée, ni verrouillée par un bulletin). On bloque ici
        // l'accès direct par URL (GET comme POST) et on renvoie vers le détail.
        if (!$evaluation->isEditable()) {
            $this->addFlash('warning', $evaluation->isLockedByBulletin()
                ? 'Ces notes sont verrouillées : un bulletin a déjà été généré pour cette évaluation.'
                : 'Cette évaluation est validée. Annulez la validation depuis le détail pour modifier les notes.');

            return $this->redirectToRoute('admin_evaluation_show', ['id' => $evaluation->getId()]);
        }

        // Récupérer tous les élèves de la classe (entités Student, liées aux notes).
        $students = $studentRepository->findActiveByClassroom($evaluation->getClassroom()->getId());

        // Récupérer les notes existantes
        $existingGrades = $gradeRepository->findByEvaluation($evaluation->getId());
        $gradesById = [];
        foreach ($existingGrades as $grade) {
            $gradesById[$grade->getStudent()->getId()] = $grade;
        }

        // Traiter la soumission du formulaire (bouton « Valider » : enregistre + valide)
        if ($request->isMethod('POST')) {
            $gradesData = $request->request->all('grades');

            foreach ($students as $student) {
                $value = $gradesData[$student->getId()]['value'] ?? null;
                $value = is_string($value) ? trim($value) : $value;

                $grade = $gradesById[$student->getId()] ?? null;

                // Aucune note saisie : on n'enregistre rien (et on n'écrase pas).
                if ($value === null || $value === '') {
                    continue;
                }

                if (!$grade) {
                    $grade = new Grade();
                    $grade->setEvaluation($evaluation);
                    $grade->setStudent($student);
                    $entityManager->persist($grade);
                }

                $grade->setEnteredBy($this->getUser());
                $grade->setValue($value);
                $grade->setStatus(null);
                $grade->setComment(null);
            }

            // Valider l'évaluation (verrouille les notes jusqu'à « Annuler »).
            $evaluation->setIsValidated(true);
            $entityManager->flush();
            $this->addFlash('success', 'Les notes ont été enregistrées et l\'évaluation a été validée.');

            return $this->redirectToRoute('admin_evaluation_grades', ['id' => $evaluation->getId()]);
        }

        $statistics = $gradeRepository->getEvaluationStatistics($evaluation->getId());

        return $this->render('evaluation/grades.html.twig', [
            'evaluation' => $evaluation,
            'students' => $students,
            'grades' => $gradesById,
            'statistics' => $statistics,
            'editable' => $evaluation->isEditable(),
        ]);
    }

    /**
     * Annule la validation pour permettre de modifier les notes
     * (impossible si un bulletin a déjà été généré).
     */
    #[Route('/{id}/grades/cancel', name: 'admin_evaluation_grades_cancel', methods: ['POST'])]
    public function cancelValidation(
        Request $request,
        Evaluation $evaluation,
        EntityManagerInterface $entityManager
    ): Response {
        if ($this->isCsrfTokenValid('cancel_validation'.$evaluation->getId(), $request->getPayload()->getString('_token'))) {
            if ($evaluation->isLockedByBulletin()) {
                $this->addFlash('warning', 'Modification impossible : un bulletin a déjà été généré pour cette évaluation.');
            } else {
                $evaluation->setIsValidated(false);
                $entityManager->flush();
                $this->addFlash('info', 'Validation annulée. Vous pouvez à nouveau modifier les notes.');
            }
        }

        return $this->redirectToRoute('admin_evaluation_grades', ['id' => $evaluation->getId()]);
    }

    #[Route('/{id}/publish', name: 'admin_evaluation_publish', methods: ['POST'])]
    // Publier les notes aux parents reste une décision pédagogique : pas l'opérateur de saisie.
    #[IsGranted('ROLE_ENSEIGNANT')]
    public function publish(
        Request $request,
        Evaluation $evaluation,
        EntityManagerInterface $entityManager
    ): Response {
        if ($this->isCsrfTokenValid('publish'.$evaluation->getId(), $request->getPayload()->getString('_token'))) {
            $evaluation->setIsPublished(!$evaluation->isPublished());
            $entityManager->flush();

            $status = $evaluation->isPublished() ? 'publiée' : 'dépubliée';
            $this->addFlash('success', "L'évaluation a été {$status} avec succès.");
        }

        return $this->redirectToRoute('admin_evaluation_show', ['id' => $evaluation->getId()]);
    }
}

