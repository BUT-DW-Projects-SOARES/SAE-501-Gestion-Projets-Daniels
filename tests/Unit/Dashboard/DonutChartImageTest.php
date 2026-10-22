<?php

namespace App\Tests\Unit\Dashboard;

use App\Service\Dashboard\DonutChartImage;
use PHPUnit\Framework\TestCase;

/**
 * Rendu du donut en PNG (extension GD, pour le rapport PDF): signature PNG
 * en base64, segments dessines en demi-anneaux, trou incruste en blanc.
 */
final class DonutChartImageTest extends TestCase
{
    public function testRendreBase64ReturnsThePngOfTheDonut(): void
    {
        if (!\function_exists('imagecreatetruecolor') || !\function_exists('imagettftext')) {
            $this->markTestSkipped('Extension GD (avec FreeType) non chargée.');
        }

        $base64 = (new DonutChartImage())->rendreBase64([
            ['libelle' => 'À faire', 'valeur' => 2, 'couleurHex' => '#236579'],
            ['libelle' => 'Terminées', 'valeur' => 2, 'couleurHex' => '#0a6505'],
        ], 4);

        $this->assertNotNull($base64, 'GD charge: un PNG doit etre rendu.');
        // Signature PNG en base64 (89 50 4E 47 0D 0A 1A 0A).
        $this->assertStringStartsWith('iVBORw0KGgo', $base64);
        $this->assertGreaterThan(2000, strlen($base64), 'Le PNG porte le graphique, pas une image vide.');

        // Canvas carre de 400 px, 1er segment a midi, sens horaire: est =
        // 1er segment, ouest = 2e segment, trou = blanc.
        $image = \imagecreatefromstring(base64_decode($base64));
        $this->assertSame(400, imagesx($image));
        $this->assertSame(400, imagesy($image));
        $this->assertSame((35 << 16) | (101 << 8) | 121, imagecolorat($image, 350, 200), 'Pixel est de l\'anneau: 1er segment.');
        $this->assertSame((10 << 16) | (101 << 8) | 5, imagecolorat($image, 50, 200), 'Pixel ouest de l\'anneau: 2e segment.');
        $this->assertSame(0xFFFFFF, imagecolorat($image, 110, 200), 'Pixel du trou: blanc.');
    }

    public function testRendreBase64WithoutSegmentsReturnsNull(): void
    {
        $this->assertNull((new DonutChartImage())->rendreBase64([], 0));
    }
}
