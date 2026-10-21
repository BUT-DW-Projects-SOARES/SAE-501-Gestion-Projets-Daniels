<?php

namespace App\Service\Dashboard;

/**
 * Graphique du burndown pour le rapport PDF: PNG dessiné en GD avec les
 * memes données et coordonnees que le SVG du dashboard (dompdf ne rend pas
 * le SVG).
 */
final class BurndownChartImage
{
    private const LARGEUR = 560;
    private const HAUTEUR = 320;
    // Bande de legende au-dessus du graphique (viewBox etendu du SVG).
    private const LEGENDE = 22;
    private const ECHELLE = 2;

    /**
     * PNG du graphique en base64, ou null quand GD n'est pas charge
     * (le rapport est alors genere sans le graphique).
     *
     * @param array<string, mixed> $burndown forme de HomeController::burndown()
     */
    public function rendreBase64(array $burndown): ?string
    {
        // Le texte passe par FreeType: un GD sans lui n'est pas utilisable,
        // on degrade vers l'absence de graphique comme sans GD.
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagettftext')) {
            return null;
        }

        $e = self::ECHELLE;
        // Bande haute de legende: le canvas fait la hauteur du graphique
        // plus LEGENDE, et toutes les ordonnnees sont decalees de LEGENDE
        // (le viewBox du SVG est etendu de la meme facon).
        $bande = self::LEGENDE * $e;
        $image = imagecreatetruecolor(self::LARGEUR * $e, (self::HAUTEUR + self::LEGENDE) * $e);
        $blanc = imagecolorallocate($image, 255, 255, 255);
        imagefill($image, 0, 0, $blanc);
        // Meme taille que .db-burndown-axis du dashboard (11px).
        $taille = 11 * $e;
        $police = $this->police();

        $grille = imagecolorallocate($image, 204, 204, 204);
        $texte = imagecolorallocate($image, 85, 85, 85);

        // Legende: segment + libelle par serie, meme positions que le SVG.
        $rayon = (int) ceil(3 * $e / 2);
        $xLegende = 40;
        foreach ($burndown['series'] as $serie) {
            $couleur = $this->couleurHex($image, $serie['color']);
            $yLegende = $bande - 14 * $e;
            $this->ligneEpaisse($image, (int) round($xLegende * $e), (int) round($yLegende), (int) round(($xLegende + 14) * $e), (int) round($yLegende), $rayon, $couleur);
            $this->texte($image, (string) $serie['label'], (int) round(($xLegende + 18) * $e), (int) round($bande - 10 * $e), $texte, $police, $taille, 'start');
            // Avance calee sur la largeur max des libelles (104px a 11px).
            $xLegende += 142;
        }

        foreach ($burndown['grid'] as $ligne) {
            $y = (int) round($ligne['y'] * $e) + $bande;
            imageline($image, 40 * $e, $y, 520 * $e, $y, $grille);
            $this->texte($image, (string) $ligne['label'], 32 * $e, $y + 4 * $e, $texte, $police, $taille, 'end');
        }

        foreach ($burndown['days'] as $jour) {
            $this->texte($image, (string) $jour['label'], (int) round($jour['x'] * $e), (int) round($burndown['dayLabelY'] * $e) + $bande, $texte, $police, $taille, 'middle');
        }

        // Ligne epaisse: cercles pleins espaces le long du segment (GD ne
        // dessine que des lignes d'1px).
        foreach ($burndown['series'] as $serie) {
            $couleur = $this->couleurHex($image, $serie['color']);
            $points = $serie['points'];

            foreach ($points as $i => $point) {
                if (0 === $i) {
                    continue;
                }

                $this->ligneEpaisse($image, (int) round($points[$i - 1][0] * $e), (int) round($points[$i - 1][1] * $e) + $bande, (int) round($point[0] * $e), (int) round($point[1] * $e) + $bande, $rayon, $couleur);
            }
        }

        foreach ($burndown['series'] as $serie) {
            $couleur = $this->couleurHex($image, $serie['color']);

            foreach ($serie['points'] as $point) {
                imagefilledellipse($image, (int) round($point[0] * $e), (int) round($point[1] * $e) + $bande, 8 * $e, 8 * $e, $couleur);
            }
        }

        ob_start();
        imagepng($image);
        $png = (string) ob_get_clean();
        imagedestroy($image);

        return base64_encode($png);
    }

    /**
     * DejaVu Sans (TTF de dompdf, police du corps du rapport) avec repli sur
     * des polices systeme, puis sur la police builtin de GD.
     */
    private function police(): ?string
    {
        $chemins = [
            __DIR__ . '/../../../vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            'C:/Windows/Fonts/DejaVuSans.ttf',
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
     * Texte aligne sur sa baseline (meme ancre que le text-anchor du SVG).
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

    /**
     * Segment de ligne epais : cercles pleins de rayon donne, places tous les
     * pixels du segment (les cercles se chevauchent en continu).
     */
    private function ligneEpaisse(\GdImage $image, int $x1, int $y1, int $x2, int $y2, int $rayon, int $couleur): void
    {
        $distance = (int) ceil(sqrt(($x2 - $x1) ** 2 + ($y2 - $y1) ** 2));

        for ($i = 0; $i <= $distance; $i++) {
            $t = $distance > 0 ? $i / $distance : 0;
            imagefilledellipse($image, (int) round($x1 + ($x2 - $x1) * $t), (int) round($y1 + ($y2 - $y1) * $t), 2 * $rayon, 2 * $rayon, $couleur);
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
