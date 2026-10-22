<?php

namespace App\Tests\Unit\Dashboard;

use App\Service\Dashboard\Donut;
use PHPUnit\Framework\TestCase;

/**
 * Calcul pur du donut : segments calqués sur les compteurs, pourcentages
 * sur la somme des segments, segments à zéro omis, dasharray/dashoffset
 * SVG (circonférence 2*PI*75, cercle fermé).
 */
final class DonutTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    private function compteurs(int $aFaire, int $enCours, int $terminees, int $enRetard): array
    {
        return ['total' => $aFaire + $enCours + $terminees + $enRetard, 'aFaire' => $aFaire, 'enCours' => $enCours, 'terminees' => $terminees, 'enRetard' => $enRetard];
    }

    /**
     * Un par statut (somme des segments = 4) : 4 segments à 25 %, couleurs
     * et libellés du kanban, arcs d'un quart de cercle chacun.
     */
    public function testSegmentsQuatreStatutsAUn(): void
    {
        $segments = (new Donut())->segments($this->compteurs(1, 1, 1, 1));

        $this->assertCount(4, $segments);
        $this->assertSame(['afaire', 'encours', 'terminees', 'retard'], array_map(static fn (array $s): string => $s['key'], $segments));
        $this->assertSame(['À faire', 'En cours', 'Terminées', 'En retard'], array_map(static fn (array $s): string => $s['libelle'], $segments));
        $this->assertSame(
            ['var(--colonne-todo)', 'var(--colonne-doing)', 'var(--colonne-done)', 'var(--tag-urgente-texte)'],
            array_map(static fn (array $s): string => $s['couleur'], $segments),
        );
        $this->assertSame(
            ['#236579', '#89600e', '#0a6505', '#451111'],
            array_map(static fn (array $s): string => $s['couleurHex'], $segments),
        );
        foreach ($segments as $segment) {
            $this->assertSame(1, $segment['valeur']);
            $this->assertSame(25.0, $segment['pourcentage']);
            // Quart de la circonférence 2*PI*75 = 471.24.
            $this->assertSame('117.81,353.43', $segment['dasharray']);
        }
        $this->assertSame(0.0, $segments[0]['dashoffset']);
        $this->assertSame(-117.81, $segments[1]['dashoffset']);
        $this->assertSame(-235.62, $segments[2]['dashoffset']);
        $this->assertSame(-353.43, $segments[3]['dashoffset']);
    }

    /**
     * Pourcentages calculés sur la somme des segments, pas sur le total du
     * projet (le retard est un surcroît) : 2 segments qui se partagent le
     * cercle à 50 %.
     */
    public function testPourcentagesSurLaSommeDesSegments(): void
    {
        $segments = (new Donut())->segments($this->compteurs(1, 1, 2, 0));

        // En retard à zéro : segment omis, 3 segments au total.
        $this->assertCount(3, $segments);
        $this->assertSame([25.0, 25.0, 50.0], array_map(static fn (array $s): float => $s['pourcentage'], $segments));
        $this->assertSame('235.62,235.62', $segments[2]['dasharray'], 'Demi-cercle pour la moitié des segments.');
        $this->assertSame(-235.62, $segments[2]['dashoffset']);
    }

    /**
     * Un seul statut : segment entier, 100 %, cercle fermé (dash =
     * circonférence complète).
     */
    public function testUnSeulStatutRenvoieLeCercleComplet(): void
    {
        $segments = (new Donut())->segments($this->compteurs(2, 0, 0, 0));

        $this->assertCount(1, $segments);
        $this->assertSame('À faire', $segments[0]['libelle']);
        $this->assertSame(2, $segments[0]['valeur']);
        $this->assertSame(100.0, $segments[0]['pourcentage']);
        $this->assertSame('471.24,0.00', $segments[0]['dasharray']);
        $this->assertSame(0.0, $segments[0]['dashoffset']);
    }

    /**
     * Aucun compteur positif : aucun segment, pas de donut au dashboard.
     */
    public function testAucunCompteurPositifRenvoieAucunSegment(): void
    {
        $this->assertSame([], (new Donut())->segments($this->compteurs(0, 0, 0, 0)));
    }
}
