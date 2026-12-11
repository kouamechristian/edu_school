<?php

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Prépare une photo d'élève pour les PDF (Dompdf) : data URI JPEG, redressée et
 * recadrée au format photo d'identité.
 *
 * - Orientation EXIF : les photos de téléphone sont souvent stockées « couchées »
 *   avec une balise qui demande la rotation à l'affichage. Les navigateurs
 *   l'appliquent, pas Dompdf : sans correction, la photo sort pivotée de 90°.
 * - Recadrage 5:6 centré : Dompdf ne gère pas object-fit, une photo carrée ou
 *   paysage serait sinon déformée dans le cadre.
 */
class IdPhotoRenderer
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @param string|null $relativePath chemin relatif à public/ (ex. uploads/students/x.jpg)
     */
    public function dataUri(?string $relativePath, int $width = 250, int $height = 300): ?string
    {
        if (!$relativePath) {
            return null;
        }
        $path = $this->projectDir . '/public/' . ltrim($relativePath, '/');
        if (!is_file($path)) {
            return null;
        }

        $bytes = (string) file_get_contents($path);
        $src = function_exists('imagecreatefromstring') ? @imagecreatefromstring($bytes) : false;
        if ($src === false) {
            // GD indisponible ou format illisible : image brute si Dompdf sait la lire.
            $mime = mime_content_type($path) ?: '';

            return \in_array($mime, ['image/jpeg', 'image/png', 'image/gif'], true)
                ? 'data:' . $mime . ';base64,' . base64_encode($bytes)
                : null;
        }

        $src = $this->applyOrientation($src, $this->exifOrientation($path, $bytes));

        $w = imagesx($src);
        $h = imagesy($src);
        $ratio = $width / $height;
        if ($w / $h > $ratio) {
            $cropH = $h;
            $cropW = (int) round($h * $ratio);
        } else {
            $cropW = $w;
            $cropH = (int) round($w / $ratio);
        }
        $x = (int) (($w - $cropW) / 2);
        // Portrait plus haut que le cadre : on garde plutôt le haut (visage).
        $y = $h > $cropH ? (int) (($h - $cropH) * 0.2) : 0;

        $dst = imagecreatetruecolor($width, $height);
        imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255)); // fond blanc (PNG transparents)
        imagecopyresampled($dst, $src, 0, 0, $x, $y, $width, $height, $cropW, $cropH);

        ob_start();
        imagejpeg($dst, null, 88);
        $jpeg = (string) ob_get_clean();
        imagedestroy($src);
        imagedestroy($dst);

        return 'data:image/jpeg;base64,' . base64_encode($jpeg);
    }

    private function applyOrientation(\GdImage $img, int $orientation): \GdImage
    {
        // 2/4/5/7 = variantes en miroir ; 3 = 180°, 6 = 90° horaire, 8 = 90° anti-horaire.
        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($img, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => -90,
            7, 8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($img, $angle, 0);
            if ($rotated !== false) {
                imagedestroy($img);
                $img = $rotated;
            }
        }

        return $img;
    }

    private function exifOrientation(string $path, string $bytes): int
    {
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return 1; // pas un JPEG
        }
        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($path);

            return (int) ($exif['Orientation'] ?? 1);
        }

        return $this->parseJpegOrientation($bytes);
    }

    /**
     * Lecture minimale de la balise Orientation (0x0112) dans le segment APP1/Exif,
     * pour les serveurs sans l'extension exif.
     */
    private function parseJpegOrientation(string $bytes): int
    {
        $len = \strlen($bytes);
        $pos = 2;
        while ($pos + 4 <= $len && $bytes[$pos] === "\xFF") {
            $marker = \ord($bytes[$pos + 1]);
            $size = unpack('n', substr($bytes, $pos + 2, 2))[1];
            if ($marker === 0xE1 && substr($bytes, $pos + 4, 6) === "Exif\0\0") {
                $tiff = $pos + 10;
                $le = substr($bytes, $tiff, 2) === 'II';
                $u16 = static fn (int $o) => unpack($le ? 'v' : 'n', substr($bytes, $o, 2))[1];
                $u32 = static fn (int $o) => unpack($le ? 'V' : 'N', substr($bytes, $o, 4))[1];
                $ifd = $tiff + $u32($tiff + 4);
                if ($ifd + 2 > $len) {
                    return 1;
                }
                $entries = $u16($ifd);
                for ($i = 0; $i < $entries; $i++) {
                    $entry = $ifd + 2 + $i * 12;
                    if ($entry + 12 > $len) {
                        break;
                    }
                    if ($u16($entry) === 0x0112) {
                        $value = $u16($entry + 8);

                        return $value >= 1 && $value <= 8 ? $value : 1;
                    }
                }

                return 1;
            }
            if ($marker === 0xDA) {
                break; // début des données image : plus d'en-têtes
            }
            $pos += 2 + $size;
        }

        return 1;
    }
}
