<?php

namespace App\Tests\Functional\Home\Dashboard;

use App\Service\Dashboard\BurndownChartImage;
use PHPUnit\Framework\TestCase;

/**
 * Rendu du burndown en PNG (extension GD, pour le rapport PDF): signature
 * PNG en base64, legende et series dessinees, canvas de la hauteur etendue.
 */
final class BurndownChartImageTest extends TestCase
{
    public function testRendreBase64ReturnsThePngOfTheChart(): void
    {
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagettftext')) {
            $this->markTestSkipped('Extension GD (avec FreeType) non chargée.');
        }

        $base64 = (new BurndownChartImage())->rendreBase64($this->burndown());

        $this->assertNotNull($base64, 'GD charge: un PNG doit etre rendu.');
        // Signature PNG en base64 (89 50 4E 47 0D 0A 1A 0A).
        $this->assertStringStartsWith('iVBORw0KGgo', $base64);
        $this->assertGreaterThan(2000, strlen($base64), 'Le PNG porte le graphique, pas une image vide.');

        // Canvas: (560 x (320 + bande de legende 22)) a l'echelle 2.
        $image = \imagecreatefromstring(base64_decode($base64));
        $this->assertSame(1120, imagesx($image));
        $this->assertSame((320 + 22) * 2, imagesy($image));

        // Pixels: legende et premier point de chaque serie aux positions du
        // SVG (echelle 2, bande legende de 22 px au-dessus de l'origine).
        $jaune = (242 << 16) | (201 << 8) | 76;
        $rouge = (230 << 16) | (57 << 8) | 70;
        $this->assertSame($jaune, imagecolorat($image, 80, 16), 'Segment de legende de la serie ideale.');
        $this->assertSame($jaune, imagecolorat($image, 80, 68), 'Point de la serie ideale.');
        $this->assertSame($rouge, imagecolorat($image, 80, 344), 'Point de la serie reelle.');
    }

    /**
     * @return array<string, mixed>
     */
    private function burndown(): array
    {
        return [
            'grid' => [
                ['label' => 0, 'y' => 290],
                ['label' => 5, 'y' => 12],
            ],
            'days' => [
                ['label' => '10/10', 'x' => 40],
                ['label' => '20/10', 'x' => 520],
            ],
            'series' => [
                ['key' => 'ideal', 'label' => 'Charge idéale', 'color' => '#F2C94C', 'points' => [[40, 12], [520, 290]]],
                ['key' => 'actual', 'label' => 'Charge réelle', 'color' => '#E63946', 'points' => [[40, 150], [520, 290]]],
            ],
            'dayLabelY' => 310,
            'nbJours' => 2,
        ];
    }
}
