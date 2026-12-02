<?php

namespace App\Tests\Assistant\Tool;

use App\Assistant\AgentContext;
use App\Assistant\Tool\AgentToolInterface;
use App\Assistant\Tool\InvalidToolInputException;
use App\Assistant\Tool\ListerArrieresTool;
use App\Assistant\Tool\PaiementsPeriodeTool;
use App\Assistant\Tool\RechercherElevesTool;
use App\Assistant\Tool\RedigerRelanceTool;
use App\Assistant\Tool\StatistiquesClasseTool;
use App\Entity\Classroom;
use App\Entity\Fee;
use App\Entity\Level;
use App\Entity\OnlinePayment;
use App\Entity\Payment;
use App\Entity\PreRegistration;
use App\Entity\Registration;
use App\Entity\School;
use App\Entity\SchoolYear;
use App\Entity\Student;
use App\Entity\StudentFee;
use App\Entity\User;
use App\Service\RecouvrementService;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

/**
 * Isolation multi-établissements des outils de l'assistant IA.
 *
 * Deux établissements A et B ont des données volontairement homonymes (même nom
 * de famille, même nom de classe). Un utilisateur de A ne doit JAMAIS obtenir de
 * données de B, quels que soient les paramètres fournis par le modèle.
 *
 * Base SQLite en mémoire, autonome : le test ne dépend pas de la base MySQL de test
 * et n'active aucun listener Doctrine applicatif.
 */
final class ToolIsolationTest extends TestCase
{
    private EntityManagerInterface $em;
    private SchoolYear $year;
    private School $schoolA;
    private School $schoolB;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__, 3) . '/src/Entity'], true);
        $config->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->em = new EntityManager($connection, $config);
        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $this->year = (new SchoolYear())
            ->setName('2026-2027')
            ->setStartDate(new \DateTime('2026-09-01'))
            ->setEndDate(new \DateTime('2027-07-31'));
        $this->em->persist($this->year);

        $level = (new Level())->setName('6ème')->setOrderNumber(1);
        $this->em->persist($level);

        $this->schoolA = $this->school('Collège A', 'COL-A');
        $this->schoolB = $this->school('Collège B', 'COL-B');

        // Établissement A : 1 élève, 150 000 dus, 50 000 payés en espèces.
        $classA = $this->classroom($this->schoolA, $level, '6ème A', 'A-6A');
        $studentA = $this->student($this->schoolA, 'KOUASSI', 'Awa', 'A001');
        $regA = $this->registration($this->schoolA, $classA, $studentA);
        $feeA = $this->fee($this->schoolA, 'SCO-A');
        $this->studentFee($studentA, $feeA, $regA, '150000', '50000');
        $this->payment($studentA, $feeA, 'PAY-A1', '50000', 'espèces');

        // Établissement B : élève homonyme, classe homonyme, 300 000 dus, 80 000 via GeniusPay.
        $classB = $this->classroom($this->schoolB, $level, '6ème A', 'B-6A');
        $studentB = $this->student($this->schoolB, 'KOUASSI', 'Bintou', 'B001');
        $regB = $this->registration($this->schoolB, $classB, $studentB);
        $feeB = $this->fee($this->schoolB, 'SCO-B');
        $this->studentFee($studentB, $feeB, $regB, '300000', '80000');
        $paymentB = $this->payment($studentB, $feeB, 'PAY-B1', '80000', 'mobile_money');
        $online = (new OnlinePayment())
            ->setReference('GP-B1')
            ->setSchool($this->schoolB)
            ->setStudent($studentB)
            ->setAmount('80000')
            ->setStatus(OnlinePayment::STATUS_COMPLETED)
            ->setPayment($paymentB);
        $this->em->persist($online);

        $this->em->flush();
        $this->em->clear();
    }

    public function testRechercheParNomNeRenvoiePasLesElevesDunAutreEtablissement(): void
    {
        $result = $this->tool(RechercherElevesTool::class)->execute(['recherche' => 'kouassi'], $this->ctx($this->schoolA));

        self::assertSame(['A001'], array_column($result['eleves'], 'matricule'));
    }

    public function testRechercheParMatriculeDunAutreEtablissementEstVide(): void
    {
        $result = $this->tool(RechercherElevesTool::class)->execute(['recherche' => 'B001'], $this->ctx($this->schoolA));

        self::assertSame(0, $result['nombre']);
    }

    public function testRechercheParClasseHomonymeNeVoitQueSaPropreClasse(): void
    {
        $result = $this->tool(RechercherElevesTool::class)->execute(['classe' => '6ème A'], $this->ctx($this->schoolA));

        self::assertSame(['A001'], array_column($result['eleves'], 'matricule'));
        self::assertSame('6ème A', $result['eleves'][0]['classe']);
    }

    public function testClasseDunAutreEtablissementEstIntrouvableParSonCode(): void
    {
        $this->expectException(InvalidToolInputException::class);

        $this->tool(RechercherElevesTool::class)->execute(['classe' => 'B-6A'], $this->ctx($this->schoolA));
    }

    public function testArrieresNeComptentQueLetablissementCourant(): void
    {
        $a = $this->tool(ListerArrieresTool::class)->execute([], $this->ctx($this->schoolA));
        $b = $this->tool(ListerArrieresTool::class)->execute([], $this->ctx($this->schoolB));

        self::assertSame(1, $a['nombre_eleves']);
        self::assertSame(100000, $a['total_reste_a_payer_fcfa']);
        self::assertSame(['A001'], array_column($a['eleves'], 'matricule'));

        self::assertSame(220000, $b['total_reste_a_payer_fcfa']);
        self::assertSame(['B001'], array_column($b['eleves'], 'matricule'));
    }

    public function testArrieresIgnorentUnParametreEtablissementInjecte(): void
    {
        // Un paramètre inconnu (ex. injecté par le modèle) n'a aucun effet sur le périmètre.
        $result = $this->tool(ListerArrieresTool::class)->execute(
            ['etablissement_id' => $this->schoolB->getId(), 'school_id' => $this->schoolB->getId()],
            $this->ctx($this->schoolA),
        );

        self::assertSame(['A001'], array_column($result['eleves'], 'matricule'));
    }

    public function testPaiementsPeriodeNeComptentQueLetablissementCourant(): void
    {
        $input = ['date_debut' => '2026-11-01', 'date_fin' => '2026-11-30'];

        $a = $this->tool(PaiementsPeriodeTool::class)->execute($input, $this->ctx($this->schoolA));
        $b = $this->tool(PaiementsPeriodeTool::class)->execute($input, $this->ctx($this->schoolB));

        self::assertSame(50000, $a['total_encaisse_fcfa']);
        self::assertSame(['Espèces'], array_column($a['par_mode_de_paiement'], 'mode'));

        self::assertSame(80000, $b['total_encaisse_fcfa']);
        self::assertSame(['GeniusPay (en ligne)'], array_column($b['par_mode_de_paiement'], 'mode'));
    }

    public function testStatistiquesClasseNeComptentQueLetablissementCourant(): void
    {
        $result = $this->tool(StatistiquesClasseTool::class)->execute([], $this->ctx($this->schoolA));

        self::assertSame(1, $result['nombre_classes']);
        self::assertSame(1, $result['classes'][0]['effectif']);
        self::assertSame(150000, $result['classes'][0]['montant_attendu_fcfa']);
        self::assertSame(50000, $result['classes'][0]['montant_encaisse_fcfa']);
        self::assertEqualsWithDelta(33.3, $result['classes'][0]['taux_recouvrement_pct'], 0.05);
    }

    public function testRelanceRefuseUnEleveDunAutreEtablissement(): void
    {
        $result = $this->tool(RedigerRelanceTool::class)->execute(['matricule' => 'B001'], $this->ctx($this->schoolA));

        self::assertFalse($result['trouve']);
        self::assertStringNotContainsString('Bintou', json_encode($result, JSON_UNESCAPED_UNICODE));
    }

    public function testRelanceDeSonEtablissementSansCoordonnees(): void
    {
        $result = $this->tool(RedigerRelanceTool::class)->execute(['matricule' => 'A001'], $this->ctx($this->schoolA));

        self::assertTrue($result['trouve']);
        self::assertSame(100000, $result['situation']['reste_a_payer_fcfa']);
        $json = json_encode($result, JSON_UNESCAPED_UNICODE);
        self::assertStringNotContainsString('0700000000', $json, 'Le téléphone du parent ne doit pas être renvoyé.');
    }

    public function testAucunOutilNacceptDidentifiantDEtablissement(): void
    {
        foreach ($this->allTools() as $tool) {
            $properties = array_keys($tool->inputSchema()['properties'] ?? []);
            foreach ($properties as $property) {
                self::assertDoesNotMatchRegularExpression('/etablissement|school|ecole/i', $property, $tool->name());
            }
            self::assertFalse($tool->inputSchema()['additionalProperties'] ?? true, $tool->name());
        }
    }

    // ── Fabriques ──────────────────────────────────────────────────────────

    private function ctx(School $school): AgentContext
    {
        return new AgentContext(
            user: new User(),
            school: $this->em->getReference(School::class, $school->getId()),
            schoolYear: $this->em->getReference(SchoolYear::class, $this->year->getId()),
            roles: ['ROLE_ASSISTANT_IA', 'ROLE_DIRECTEUR', 'ROLE_COMPTABLE', 'ROLE_USER'],
            today: new \DateTimeImmutable('2026-11-25'),
        );
    }

    /**
     * @template T of AgentToolInterface
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function tool(string $class): AgentToolInterface
    {
        return $class === RedigerRelanceTool::class
            ? new RedigerRelanceTool($this->em, new RecouvrementService())
            : new $class($this->em);
    }

    /** @return list<AgentToolInterface> */
    private function allTools(): array
    {
        return array_map(fn (string $c) => $this->tool($c), [
            RechercherElevesTool::class,
            ListerArrieresTool::class,
            PaiementsPeriodeTool::class,
            StatistiquesClasseTool::class,
            RedigerRelanceTool::class,
        ]);
    }

    private function school(string $name, string $code): School
    {
        $school = (new School())->setName($name)->setCode($code)->setType('COLLEGE');
        $this->em->persist($school);

        return $school;
    }

    private function classroom(School $school, Level $level, string $name, string $code): Classroom
    {
        $classroom = (new Classroom())
            ->setName($name)
            ->setCode($code)
            ->setSchool($school)
            ->setSchoolYear($this->year)
            ->setLevel($level);
        $this->em->persist($classroom);

        return $classroom;
    }

    private function student(School $school, string $lastName, string $firstName, string $matricule): Student
    {
        $student = (new Student())
            ->setLastName($lastName)
            ->setFirstName($firstName)
            ->setMatriculeInterne($matricule)
            ->setParentName('Parent ' . $firstName)
            ->setParentPhone('0700000000')
            ->setSchool($school);
        $this->em->persist($student);

        return $student;
    }

    private function registration(School $school, Classroom $classroom, Student $student): Registration
    {
        $pre = (new PreRegistration())
            ->setFirstName((string) $student->getFirstName())
            ->setLastName((string) $student->getLastName())
            ->setSchool($school)
            ->setSchoolYear($this->year)
            ->setStudent($student);
        $this->em->persist($pre);
        $student->setPreRegistration($pre);

        $registration = (new Registration())
            ->setSchool($school)
            ->setSchoolYear($this->year)
            ->setClassroom($classroom)
            ->setPreRegistration($pre);
        $this->em->persist($registration);

        return $registration;
    }

    private function fee(School $school, string $code): Fee
    {
        $fee = (new Fee())
            ->setName('Scolarité')
            ->setCode($code)
            ->setSchool($school)
            ->setAmount('150000')
            ->setCategory('scolarite');
        $this->em->persist($fee);

        return $fee;
    }

    private function studentFee(Student $student, Fee $fee, Registration $registration, string $amount, string $paid): void
    {
        $studentFee = (new StudentFee())
            ->setStudent($student)
            ->setFee($fee)
            ->setRegistration($registration)
            ->setAmount($amount)
            ->setPaidAmount($paid);
        $this->em->persist($studentFee);
    }

    private function payment(Student $student, Fee $fee, string $number, string $amount, string $method): Payment
    {
        $payment = (new Payment())
            ->setPaymentNumber($number)
            ->setStudent($student)
            ->setFee($fee)
            ->setAmount($amount)
            ->setPaymentDate(new \DateTime('2026-11-10'))
            ->setPaymentMethod($method)
            ->setStatus('payé');
        $this->em->persist($payment);

        return $payment;
    }
}
