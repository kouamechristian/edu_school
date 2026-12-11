<?php

namespace App\Service;

use App\Entity\Classroom;
use App\Entity\Level;
use App\Entity\Period;
use App\Entity\School;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

/**
 * Export des moyennes d'une période au format du fichier d'import de la plateforme
 * officielle (« model moyenne.xlsx ») : onglets « Saisie », « Codes matières » et
 * « Mode d'emploi ».
 *
 * Onglet Saisie : une ligne par élève, une colonne par code matière, moyennes sur 20.
 * Codes spéciaux : 21 = non classé (matière du niveau sans note), case vide = matière
 * absente du niveau (la valeur de la plateforme n'est alors pas modifiée).
 */
class MoyennesExcelExporter
{
    /** Codes de l'en-tête, dans l'ordre du modèle => libellé (onglet « Codes matières »). */
    private const CODES = [
        'FRANCAIS' => 'Français',
        'ANGLAIS' => 'Anglais',
        'PHILO' => 'Philosophie',
        'ALL' => 'Allemand',
        'ESP' => 'Espagnol',
        'HG' => 'Histoire-Géographie',
        'MATHS' => 'Mathématiques',
        'PHYSIQUE' => 'Physique-Chimie',
        'SVT' => 'SVT',
        'EPS' => 'EPS',
        'EDHC' => 'EDHC',
        'ART' => 'Art plastique',
        'MUS' => 'Musique',
        'TIC' => 'TIC',
        'CONDUITE' => 'Conduite',
        'BONUS' => 'Bonus',
    ];

    /** Nom de matière normalisé (lettres A-Z, sans « S » final) => code officiel. */
    private const ALIASES = [
        'FRANCAI' => 'FRANCAIS', 'FR' => 'FRANCAIS',
        'ANGLAI' => 'ANGLAIS', 'ANG' => 'ANGLAIS',
        'PHILOSOPHIE' => 'PHILO', 'PHILO' => 'PHILO',
        'ALLEMAND' => 'ALL', 'ALL' => 'ALL',
        'ESPAGNOL' => 'ESP', 'ESP' => 'ESP',
        'HISTOIREGEOGRAPHIE' => 'HG', 'HISTOIREETGEOGRAPHIE' => 'HG', 'HG' => 'HG',
        'MATHEMATIQUE' => 'MATHS', 'MATH' => 'MATHS', 'MAT' => 'MATHS',
        'PHYSIQUECHIMIE' => 'PHYSIQUE', 'PHYSIQUE' => 'PHYSIQUE', 'PC' => 'PHYSIQUE', 'SCIENCESPHYSIQUE' => 'PHYSIQUE',
        'SVT' => 'SVT', 'SCIENCESDELAVIEETDELATERRE' => 'SVT', 'SCIENCEDELAVIEETDELATERRE' => 'SVT',
        'EP' => 'EPS', 'EDUCATIONPHYSIQUEETSPORTIVE' => 'EPS',
        'EDHC' => 'EDHC',
        'ARTPLASTIQUE' => 'ART', 'ART' => 'ART', 'ARTSPLASTIQUE' => 'ART',
        'MUSIQUE' => 'MUS', 'MU' => 'MUS', 'EDUCATIONMUSICALE' => 'MUS',
        'TIC' => 'TIC', 'INFORMATIQUE' => 'TIC',
        'CONDUITE' => 'CONDUITE', 'COND' => 'CONDUITE',
    ];

    public function __construct(private GradeCalculationService $gradeCalculationService)
    {
    }

    /**
     * @return array{spreadsheet: Spreadsheet, filename: string, unmapped: string[]}
     */
    public function build(Period $period, Level $level, School $school, ?Classroom $classroom = null): array
    {
        $data = $this->gradeCalculationService->generateBordereaux($period, $level, $school, $classroom?->getId());
        $periodCode = $this->periodCode((string) $period->getName());
        $yearName = $period->getSchoolYear()?->getName() ?? '';
        $scope = $classroom ? (string) $classroom->getName() : (string) $level->getName();

        // Colonnes du niveau => code officiel (les colonnes non reconnues sont ignorées).
        $columnsByCode = [];
        $unmapped = [];
        foreach ($data['columns'] as $col) {
            $code = $this->officialCode($col['name'] ?? null) ?? $this->officialCode($col['label'] ?? null);
            if ($code === null) {
                $unmapped[] = (string) ($col['name'] ?? $col['label']);
                continue;
            }
            $columnsByCode[$code] = $col;
        }

        $spreadsheet = new Spreadsheet();
        $spreadsheet->getDefaultStyle()->getFont()->setName('Calibri')->setSize(12);

        // ── Onglet « Saisie » ──
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Saisie');
        $sheet->setCellValue('A1', sprintf('Moyennes - %s - %s %s - %s', $periodCode, $school->getCode(), $scope, $yearName));
        $headers = array_merge(['Matricule', 'Nom et prénoms', 'Classe', 'RANG'], array_keys(self::CODES));
        $sheet->fromArray($headers, null, 'A2');

        $r = 3;
        foreach ($data['pages'] as $page) {
            $className = (string) $page['classroom']->getName();
            foreach ($page['rows'] as $row) {
                $st = $row['student'];
                $matricule = (string) ($st->getMatriculeNational() ?: $st->getMatriculeInterne());
                // Matricule en texte (sinon Excel retire les zéros de tête).
                $sheet->setCellValueExplicit('A' . $r, $matricule, DataType::TYPE_STRING);
                $sheet->setCellValue('B' . $r, mb_strtoupper(trim($st->getLastName() . ' ' . $st->getFirstName())));
                $sheet->setCellValue('C' . $r, $className);
                if ($row['rang'] !== null) {
                    $sheet->setCellValue('D' . $r, (int) $row['rang']);
                }

                $c = 5; // colonne E
                foreach (array_keys(self::CODES) as $code) {
                    $col = $columnsByCode[$code] ?? null;
                    if ($col !== null) {
                        $value = $row['cells'][$col['code']] ?? null;
                        $bareme = (int) ($col['bareme'] ?? 20) ?: 20;
                        $sheet->setCellValue(
                            [$c, $r],
                            $value === null ? 21 : round($value * 20 / $bareme, 2)
                        );
                    }
                    $c++;
                }
                $r++;
            }
        }

        $widths = ['A' => 12.83, 'B' => 30.83, 'C' => 7.83, 'D' => 7.83, 'E' => 10.83, 'F' => 9.83, 'L' => 10.83, 'S' => 10.83];
        foreach (range('A', 'T') as $letter) {
            $sheet->getColumnDimension($letter)->setWidth($widths[$letter] ?? 7.83);
        }

        // ── Onglet « Codes matières » ──
        $codes = $spreadsheet->createSheet();
        $codes->setTitle('Codes matières');
        $codes->fromArray(['Code', 'Matière'], null, 'A1');
        $codes->fromArray(['RANG', 'Rang ' . $periodCode], null, 'A2');
        $i = 3;
        foreach (self::CODES as $code => $label) {
            $codes->fromArray([$code, $label], null, 'A' . $i++);
        }
        $codes->getColumnDimension('A')->setWidth(10.83);
        $codes->getColumnDimension('B')->setWidth(40.83);

        // ── Onglet « Mode d'emploi » ──
        $help = $spreadsheet->createSheet();
        $help->setTitle("Mode d'emploi");
        $periodLabel = mb_strtoupper((string) $period->getName());
        $lines = [
            sprintf("MODE D'EMPLOI - SAISIE DES MOYENNES (%s)", $periodCode),
            '',
            sprintf('1. Ce fichier contient les élèves de : %s %s (%s %s).', $classroom ? 'Classe' : 'Niveau', $scope, $school->getCode(), mb_strtoupper((string) $school->getName())),
            "2. Saisissez les moyennes dans l'onglet « Saisie », une ligne par élève, une colonne par matière.",
            '3. Valeurs acceptées :',
            '     - de 0 à 20, avec 2 décimales au plus (12,5 ou 12.5) ;',
            '     - 21 : élève NON CLASSÉ dans la matière ;',
            '     - 22 : matière NON ENSEIGNÉE ;',
            "     - la moyenne générale n'est pas à saisir : elle est calculée par la plateforme ;",
            '     - Rang : nombre entier ; Bonus : de 0 à 5 points au maximum (ni 21 ni 22) ;',
            "     - Allemand / Espagnol et Art plastique / Musique : une seule des deux par élève ; l'autre est mise à 22 (NE) automatiquement ;",
            "     - case vide : la valeur actuelle n'est pas modifiée.",
            "4. Ne modifiez pas la colonne « Matricule », ni la ligne des en-têtes : chaque colonne porte le code de la matière (voir l'onglet « Codes matières »).",
            "5. Vous pouvez supprimer des lignes ou des colonnes inutiles ; ne rajoutez pas d'élève.",
            sprintf("6. Ce fichier est prévu pour le %s de l'année %s uniquement.", $periodLabel, $yearName),
            '7. Sur la page de saisie : « Importer un fichier », vérifiez les valeurs affichées, puis « Enregistrer ».',
            "8. Ne sont jamais modifiées : les moyennes d'un élève dont la MGA/DFA est approuvée, d'un trimestre déjà approuvé, les matières clôturées dans AGCS-Note,",
            "    et les matières qui ne concernent pas la série de l'élève.",
            '9. Enregistrez le fichier au format Excel (.xlsx).',
        ];
        foreach ($lines as $n => $line) {
            if ($line !== '') {
                $help->setCellValue('A' . ($n + 1), $line);
            }
        }
        $help->getColumnDimension('A')->setWidth(120.83);

        $spreadsheet->setActiveSheetIndex(0);

        $filename = sprintf(
            'MOYENNES_%s_%s_%s.xlsx',
            $periodCode,
            preg_replace('/[^A-Za-z0-9]+/', '_', $this->ascii($scope)),
            preg_replace('/[^0-9]+/', '-', $yearName)
        );

        return ['spreadsheet' => $spreadsheet, 'filename' => $filename, 'unmapped' => $unmapped];
    }

    /** « 1er Trimestre » => T1, « 2ème Semestre » => S2. */
    private function periodCode(string $name): string
    {
        $prefix = str_contains(mb_strtolower($name), 'semestre') ? 'S' : 'T';

        return preg_match('/(\d+)/', $name, $m) ? $prefix . $m[1] : $name;
    }

    private function officialCode(?string $name): ?string
    {
        if ($name === null || trim($name) === '') {
            return null;
        }
        $key = rtrim(preg_replace('/[^A-Z]/', '', strtoupper($this->ascii($name))) ?? '', 'S');

        return self::ALIASES[$key] ?? self::ALIASES[$key . 'S'] ?? null;
    }

    /** Retire les accents (table explicite : iconv//TRANSLIT varie selon l'OS). */
    private function ascii(string $v): string
    {
        return strtr($v, [
            'à' => 'a', 'â' => 'a', 'ä' => 'a', 'á' => 'a', 'ç' => 'c', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
            'î' => 'i', 'ï' => 'i', 'í' => 'i', 'ô' => 'o', 'ö' => 'o', 'ó' => 'o', 'ù' => 'u', 'û' => 'u', 'ü' => 'u', 'ú' => 'u', 'ÿ' => 'y',
            'À' => 'A', 'Â' => 'A', 'Ä' => 'A', 'Á' => 'A', 'Ç' => 'C', 'É' => 'E', 'È' => 'E', 'Ê' => 'E', 'Ë' => 'E',
            'Î' => 'I', 'Ï' => 'I', 'Í' => 'I', 'Ô' => 'O', 'Ö' => 'O', 'Ó' => 'O', 'Ù' => 'U', 'Û' => 'U', 'Ü' => 'U', 'Ú' => 'U',
        ]);
    }
}
