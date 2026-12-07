<?php

namespace App\Service;

use App\Entity\Classroom;
use App\Entity\Evaluation;
use App\Entity\Grade;
use App\Entity\Period;
use App\Entity\Subject;
use App\Repository\CourseRepository;
use App\Repository\StudentRepository;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Relevé des moyennes d'une classe pour une matière et une période (« moyennes par matière ») :
 * une colonne par évaluation validée, la moyenne de la matière, la moyenne coefficientée
 * et le rang de chaque élève, plus la moyenne de classe.
 *
 * La moyenne suit la même règle que le bulletin
 * (GradeRepository::calculateAverageByStudentSubjectAndPeriod, notes validées) :
 * Σ(note × coef. de l'évaluation) / Σ(coef. de l'évaluation), absences / dispenses exclues.
 */
class SubjectAverageSheetService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private StudentRepository $studentRepository,
        private CourseRepository $courseRepository,
    ) {
    }

    public function build(Classroom $classroom, Subject $subject, Period $period): array
    {
        /** @var Evaluation[] $evaluations */
        $evaluations = $this->entityManager->getRepository(Evaluation::class)->createQueryBuilder('e')
            ->andWhere('e.classroom = :classroom')
            ->andWhere('e.subject = :subject')
            ->andWhere('e.period = :period')
            ->andWhere('e.isActive = true')
            ->andWhere('e.isValidated = true')
            ->setParameter('classroom', $classroom->getId())
            ->setParameter('subject', $subject->getId())
            ->setParameter('period', $period->getId())
            ->orderBy('e.date', 'ASC')
            ->addOrderBy('e.id', 'ASC')
            ->getQuery()
            ->getResult();

        // Notes indexées [evaluationId][studentId].
        $gradeMap = [];
        if ($evaluations) {
            /** @var Grade[] $grades */
            $grades = $this->entityManager->getRepository(Grade::class)->createQueryBuilder('g')
                ->andWhere('g.evaluation IN (:evaluations)')
                ->setParameter('evaluations', $evaluations)
                ->getQuery()
                ->getResult();
            foreach ($grades as $grade) {
                $gradeMap[$grade->getEvaluation()->getId()][$grade->getStudent()->getId()] = $grade;
            }
        }

        $subjectCoef = (float) ($subject->getCoefficient() ?: 1);
        $students = $this->studentRepository->findActiveByClassroom($classroom->getId());

        $rows = [];
        $colSums = [];
        $colCounts = [];
        foreach ($students as $student) {
            $cells = [];
            $points = 0.0;
            $coefs = 0.0;
            foreach ($evaluations as $evaluation) {
                $eid = $evaluation->getId();
                $grade = $gradeMap[$eid][$student->getId()] ?? null;

                if ($grade === null) {
                    $cells[$eid] = null;
                    continue;
                }
                if ($grade->getStatus() !== null || $grade->getValue() === null) {
                    // Absent, dispensé… : affiché mais exclu du calcul.
                    $cells[$eid] = ['label' => $grade->getStatusLabel() ?: '-'];
                    continue;
                }

                $value = (float) $grade->getValue();
                $coef = (float) $evaluation->getCoefficient();
                $cells[$eid] = $value;
                $points += $value * $coef;
                $coefs += $coef;
                $colSums[$eid] = ($colSums[$eid] ?? 0) + $value;
                $colCounts[$eid] = ($colCounts[$eid] ?? 0) + 1;
            }

            $average = $coefs > 0 ? round($points / $coefs, 2) : null;
            $rows[] = [
                'student' => $student,
                'cells' => $cells,
                'average' => $average,
                'weighted' => $average !== null ? round($average * $subjectCoef, 2) : null,
                'rank' => null,
                'ex_aequo' => false,
            ];
        }

        // Rang « compétition » (1, 2, 2, 4…) sur les élèves ayant une moyenne.
        $averages = array_values(array_filter(array_column($rows, 'average'), static fn ($a) => $a !== null));
        rsort($averages);
        $counts = array_count_values(array_map('strval', $averages));
        foreach ($rows as &$row) {
            if ($row['average'] === null) {
                continue;
            }
            $row['rank'] = array_search($row['average'], $averages, false) + 1;
            $row['ex_aequo'] = ($counts[(string) $row['average']] ?? 0) > 1;
        }
        unset($row);

        $columnAverages = [];
        foreach ($evaluations as $evaluation) {
            $eid = $evaluation->getId();
            $columnAverages[$eid] = !empty($colCounts[$eid]) ? round($colSums[$eid] / $colCounts[$eid], 2) : null;
        }
        $classAverage = $averages ? round(array_sum($averages) / \count($averages), 2) : null;

        return [
            'classroom' => $classroom,
            'subject' => $subject,
            'period' => $period,
            'school' => $classroom->getSchool(),
            'school_year' => $period->getSchoolYear(),
            'subject_coefficient' => $subjectCoef,
            'teacher_name' => $this->resolveTeacherName($classroom, $subject, $evaluations),
            'evaluations' => $evaluations,
            'rows' => $rows,
            'column_averages' => $columnAverages,
            'class_average' => $classAverage,
            'class_weighted_average' => $classAverage !== null ? round($classAverage * $subjectCoef, 2) : null,
            'graded_count' => \count($averages),
        ];
    }

    /**
     * Professeur de la matière dans la classe (emploi du temps), à défaut celui des évaluations.
     *
     * @param Evaluation[] $evaluations
     */
    private function resolveTeacherName(Classroom $classroom, Subject $subject, array $evaluations): ?string
    {
        foreach ($this->courseRepository->findByClassroom($classroom->getId()) as $course) {
            if ($course->getSubject()?->getId() === $subject->getId() && $course->getTeacher()) {
                return $course->getTeacher()->getFullName();
            }
        }
        foreach ($evaluations as $evaluation) {
            if ($evaluation->getTeacher()) {
                return $evaluation->getTeacher()->getFullName();
            }
        }

        return null;
    }
}
