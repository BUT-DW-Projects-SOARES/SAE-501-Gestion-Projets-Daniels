<?php

namespace App\Tests\Unit\Dashboard;

use App\Service\Dashboard\Retard;
use PHPUnit\Framework\TestCase;

/**
 * Calcul pur des retards : heures depuis l'échéance (arrondi, plancher
 * 0) et façonnage des lignes (plafond de 10, totaux sur
 * l'intégralité, responsable).
 */
final class RetardTest extends TestCase
{
    private const MAINTENANT = '2026-10-22 12:00:00';

    private function service(): Retard
    {
        return new Retard();
    }

    /**
     * Heures d'écart sur l'échéance : 3 jours = 72h, écart partiel arrondi,
     * échéance future plafonnée à 0h.
     */
    public function testHeuresDepuisArronditEtPlafonneAZero(): void
    {
        $maintenant = new \DateTimeImmutable(self::MAINTENANT);
        $service = $this->service();

        $this->assertSame(72, $service->heuresDepuis(new \DateTimeImmutable('2026-10-19 12:00:00'), $maintenant));
        $this->assertSame(1, $service->heuresDepuis(new \DateTimeImmutable('2026-10-22 11:20:00'), $maintenant), '40 minutes arrondies à 1h.');
        $this->assertSame(0, $service->heuresDepuis(new \DateTimeImmutable('2026-10-22 11:55:00'), $maintenant), '5 minutes arrondies à 0h.');
        $this->assertSame(0, $service->heuresDepuis(new \DateTimeImmutable('2026-10-22 14:00:00'), $maintenant), 'Échéance future : plancher 0h.');
    }

    /**
     * Façonnage de 11 lignes : 10 affichées (la plus en retard masquée),
     * total et heures portés sur les 11, responsable posée ou absente.
     */
    public function testFormerPlafonneA10LignesEtTotaliseSurLintegralite(): void
    {
        $maintenant = new \DateTimeImmutable(self::MAINTENANT);
        $lignes = [];
        for ($heures = 1; $heures <= 11; $heures++) {
            $lignes[] = [
                'titre' => 'Tache '.$heures,
                'dateEcheance' => $maintenant->modify('-'.$heures.' hours')->format('Y-m-d H:i:s'),
                'responsablePrenom' => $heures % 2 === 0 ? 'Jean' : null,
                'responsableNom' => $heures % 2 === 0 ? 'Dupont' : null,
            ];
        }

        $result = $this->service()->former($maintenant, $lignes);

        $this->assertSame(11, $result['total']);
        $this->assertSame(66, $result['totalHeures'], 'Total sur les 11 (1+...+11), pas sur les 10 affichées.');
        $this->assertCount(11, $result['toutes']);
        $this->assertCount(10, $result['lignes']);
        $this->assertSame('Tache 10', $result['lignes'][9]['titre'], 'La 11e ligne (la plus en retard) est masquée.');
        $this->assertSame(10, $result['lignes'][9]['heures']);
        $this->assertNull($result['lignes'][0]['responsable']);
        $this->assertSame('Jean Dupont', $result['lignes'][1]['responsable']);
    }

    /**
     * Sans ligne en retard : aucun tableau, total 0.
     */
    public function testFormerSansLigneRenvoieLeTotalZero(): void
    {
        $result = $this->service()->former(new \DateTimeImmutable(self::MAINTENANT), []);

        $this->assertSame([], $result['lignes']);
        $this->assertSame([], $result['toutes']);
        $this->assertSame(0, $result['total']);
        $this->assertSame(0, $result['totalHeures']);
    }
}
