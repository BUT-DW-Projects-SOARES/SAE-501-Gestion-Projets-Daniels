<?php

namespace App\Tests\Unit\Dashboard;

use App\Service\Dashboard\Burndown;
use PHPUnit\Framework\TestCase;

/**
 * Calcul pur du burndown : fenêtre, plafond d'un an, séries idéale et
 * réelle (dernière valeur sur le compteur terminées), grille, libellés
 * de jours (7 au plus), cas vides.
 */
final class BurndownTest extends TestCase
{
    private function service(): Burndown
    {
        return new Burndown();
    }

    /**
     * Fenêtre de 10 jours, 4 tâches créées au jour 1 dont 1 terminée au
     * jour 5 : idéale de 4 vers 0, réelle au travail restant, dernière
     * valeur = total - terminées, 2 séries, 7 libellés de jours au plus.
     */
    public function testCalculeLesSeriesSurUneFenetreDeDixJours(): void
    {
        $result = $this->service()->calculer(
            new \DateTimeImmutable('2026-10-10 12:00:00'),
            '2026-10-01',
            ['2026-10-01', '2026-10-01', '2026-10-01', '2026-10-01'],
            ['2026-10-05', null, null, null],
            4,
            1,
        );

        $this->assertSame(10, $result['nbJours']);
        $this->assertNull($result['messageVide']);
        $this->assertSame(310, $result['dayLabelY']);
        $this->assertCount(2, $result['series']);
        $this->assertSame(['ideal', 'actual'], array_map(static fn (array $serie): string => $serie['key'], $result['series']));

        // Idéale : 4 présentes au premier jour, droite vers 0 (yMax 4,
        // plot 480 x 278, marges 40 / 12).
        $this->assertSame('40,12 93.3,12 146.7,81.5 200,81.5 253.3,151 306.7,151 360,220.5 413.3,220.5 466.7,290 520,290', $result['series'][0]['line']);
        // Réelle : 4 restants jusqu'au jour 4, 3 à partir de la
        // complétion du jour 5, dernière valeur = 4 - 1 = 3.
        $this->assertSame('40,12 93.3,12 146.7,12 200,12 253.3,81.5 306.7,81.5 360,81.5 413.3,81.5 466.7,81.5 520,81.5', $result['series'][1]['line']);

        $this->assertSame([
            ['label' => 0, 'y' => 290.0],
            ['label' => 2, 'y' => 151.0],
            ['label' => 4, 'y' => 12.0],
        ], $result['grid']);

        // 7 libellés de jours au plus, répartis sur la fenêtre.
        $this->assertCount(7, $result['days']);
        $this->assertSame(['01/10', '03/10', '04/10', '06/10', '07/10', '09/10', '10/10'], array_map(static fn (array $jour): string => $jour['label'], $result['days']));
    }

    /**
     * Dernière valeur réelle alignée sur le compteur "Terminées" du
     * dashboard, pas sur l'historique de complétion (ici 0 dans
     * l'historique, total - terminées = 1).
     */
    public function testDerniereValeurReelleAligneeSurLeCompteurTerminees(): void
    {
        $result = $this->service()->calculer(
            new \DateTimeImmutable('2026-10-10 12:00:00'),
            '2026-10-01',
            ['2026-10-01'],
            ['2026-10-05'],
            2,
            1,
        );

        $this->assertSame(10, $result['nbJours']);
        $pointsReels = $result['series'][1]['points'];
        // Jour 5 (index 4) : la tâche est terminée, l'historique compte 0
        // (yMax 1, y du bas = 290).
        $this->assertSame(290.0, $pointsReels[4][1]);
        // Dernier jour (index 9) : valeur forcée à total - terminées = 1.
        $this->assertSame(12.0, $pointsReels[9][1]);
    }

    /**
     * Fenêtre d'un seul jour (début = aujourd'hui) : une valeur par série
     * (idéale au total du premier jour, réelle au travail restant),
     * un seul libellé de jour.
     */
    public function testFenetreDUnSeulJour(): void
    {
        $result = $this->service()->calculer(
            new \DateTimeImmutable('2026-10-22 12:00:00'),
            '2026-10-22',
            ['2026-10-22', '2026-10-22', '2026-10-22'],
            [null, null, null],
            3,
            1,
        );

        $this->assertSame(1, $result['nbJours']);
        // yMax = 3, idéale 3 (haut, y = 12), réelle 3 - 1 = 2.
        $this->assertSame('40,12', $result['series'][0]['line']);
        $this->assertSame('40,104.7', $result['series'][1]['line']);
        $this->assertCount(1, $result['days']);
        $this->assertSame('22/10', $result['days'][0]['label']);
    }

    /**
     * Aucune tâche : fenêtre nulle, aucune série, message d'état vide
     * "aucune tâche", grille neutre 0/1.
     */
    public function testAucuneTacheRenvoieLeMessageVide(): void
    {
        $result = $this->service()->calculer(
            new \DateTimeImmutable('2026-10-22 12:00:00'),
            null,
            [],
            [],
            0,
            0,
        );

        $this->assertSame(0, $result['nbJours']);
        $this->assertSame([], $result['series']);
        $this->assertSame([], $result['days']);
        $this->assertSame('Aucune tâche sur ce projet : le diagramme reste vide.', $result['messageVide']);
        $this->assertSame([
            ['label' => 0, 'y' => 290.0],
            ['label' => 1, 'y' => 12.0],
        ], $result['grid']);
    }

    /**
     * Début postérieur à aujourd'hui avec des tâches : fenêtre nulle,
     * message d'état vide "le projet démarre le...".
     */
    public function testDebutDansLeFuturRenvoieLeMessageDeDemarrage(): void
    {
        $result = $this->service()->calculer(
            new \DateTimeImmutable('2026-10-22 12:00:00'),
            '2026-11-01',
            ['2026-11-02'],
            [null],
            1,
            0,
        );

        $this->assertSame(0, $result['nbJours']);
        $this->assertSame([], $result['series']);
        $this->assertSame('Le projet démarre le 01/11/2026 : le diagramme de burndown est vide pour l\'instant.', $result['messageVide']);
    }

    /**
     * Fenêtre plus vieille qu'un an : ramenée aux 365 jours les plus
     * récents (début clampé au -365 jours de la fenêtre).
     */
    public function testFenetrePlusVieilleQuUnAnEstRameneeAux365JoursLesPlusRecents(): void
    {
        $result = $this->service()->calculer(
            new \DateTimeImmutable('2026-10-22 12:00:00'),
            '2025-01-01',
            ['2025-06-01'],
            [null],
            1,
            0,
        );

        // 2025-01-01 clampé à 2026-10-22 - 365 jours = 2025-10-22, fenêtre
        // du 22/10 au 22/10 incluse : 366 jours.
        $this->assertSame(366, $result['nbJours']);
        $this->assertCount(366, $result['series'][0]['points']);
        $this->assertCount(366, $result['series'][1]['points']);
        $this->assertSame('22/10', $result['days'][0]['label']);
        $this->assertSame('22/10', $result['days'][count($result['days']) - 1]['label']);
        $this->assertCount(7, $result['days']);
    }
}
