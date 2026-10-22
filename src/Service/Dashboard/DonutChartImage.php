<?php

namespace App\Service\Dashboard;

/**
 * Donut de répartition des tâches par statut pour le rapport PDF : PNG dessiné
 * en GD, mêmes proportions que le SVG du dashboard (dompdf ne rend pas le SVG).
 */
final class DonutChartImage
{
    private const COT = 400;
    // SVG du dashboard : viewBox 200, cercle r=75, trait 26, x2 ici.
    private const RAYON_EXT = 176;
    private const RAYON_INT = 124;

    /**
     * PNG du donut en base64, ou null sans segment ni GD/FreeType (le rapport
     * est alors généré sans graphique).
     *
     * @param list<array{libelle: string, valeur: int, couleurHex: string}> $segments segments de Donut::segments()
     */
    public function rendreBase64(array $segments, int $total): ?string
    {
        if ([] === $segments || !\function_exists('imagecreatetruecolor') || !\function_exists('imagettftext')) {
            return null;
        }

        $centre = (int) (self::COT / 2);
        $image = imagecreatetruecolor(self::COT, self::COT);
        $blanc = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $blanc);

        $somme = 0;
        foreach ($segments as $segment) {
            $somme += $segment['valeur'];
        }

        // Secteurs pleins (imagefilledarc, les arcs 1px concentriques de
        // imagearc laissent des points blancs dans l'anneau épais), le trou
        // du donut est incrusté en blanc après les segments.
        $angle = 270.0; // midi, sens horaire (comme le SVG).
        foreach ($segments as $segment) {
            $couleur = $this->couleurHex($image, $segment['couleurHex']);
            $fin = $angle + $segment['valeur'] / $somme * 360;
            imagefilledarc($image, $centre, $centre, 2 * self::RAYON_EXT, 2 * self::RAYON_EXT, (int) floor($angle), (int) ceil($fin), $couleur, IMG_ARC_PIE);
            $angle = $fin;
        }
        imagefilledellipse($image, $centre, $centre, 2 * self::RAYON_INT, 2 * self::RAYON_INT, $blanc);

        // Total au centre, mêmes positions et tailles que le SVG (x2).
        $texte = $this->couleurHex($image, '#111111');
        $sousTexte = $this->couleurHex($image, '#555555');
        $this->texte($image, (string) $total, $centre, $centre + 8, $texte, $this->police('DejaVuSans-Bold.ttf'), 64, 'middle');
        $this->texte($image, 'tâches', $centre, $centre + 56, $sousTexte, $this->police('DejaVuSans.ttf'), 24, 'middle');

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return base64_encode($png);
    }

    /**
     * TTF de dompdf (police du corps du rapport) avec repli sur des polices
     * système.
     */
    private function police(string $nom): ?string
    {
        $chemins = [
            __DIR__ . '/../../../vendor/dompdf/dompdf/lib/fonts/'.$nom,
            '/usr/share/fonts/truetype/dejavu/'.$nom,
            'C:/Windows/Fonts/'.$nom,
            'C:/Windows/Fonts/arial.ttf',
        ];

        foreach ($chemins as $chemin) {
            if (is_file($chemin)) {
                return $chemin;
            }
        }

        return null;
    }

    /**
     * Texte aligné sur sa baseline (même ancre que le text-anchor du SVG).
     */
    private function texte(\GdImage $image, string $texte, int $x, int $yBase, int $couleur, ?string $police, int $taille, string $alignement): void
    {
        if (null === $police) {
            $largeur = imagefontwidth(5) * \strlen($texte);
        } else {
            $cadre = imagettfbbox($taille, 0, $police, $texte);
            $largeur = $cadre[2] - $cadre[0];
        }

        $x = match ($alignement) {
            'middle' => (int) round($x - $largeur / 2),
            'end' => $x - $largeur,
            default => $x,
        };

        if (null === $police) {
            imagestring($image, 5, $x, $yBase - 12, $texte, $couleur);
        } else {
            imagettftext($image, $taille, 0, $x, $yBase, $couleur, $police, $texte);
        }
    }

    private function couleurHex(\GdImage $image, string $hex): int
    {
        $hex = ltrim($hex, '#');

        return imagecolorallocate(
            $image,
            (int) hexdec(substr($hex, 0, 2)),
            (int) hexdec(substr($hex, 2, 2)),
            (int) hexdec(substr($hex, 4, 2)),
        );
    }
}
