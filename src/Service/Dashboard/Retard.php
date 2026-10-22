<?php

namespace App\Service\Dashboard;

/**
 * Calcul pur des retards du dashboard : heures d'écart sur l'échéance et
 * façonnage des lignes (plafond, totaux sur l'intégralité).
 */
final class Retard
{
    // Le tableau du dashboard plafonne ses lignes, le rapport PDF porte la
    // liste complète.
    private const PLAFOND_LIGNES = 10;

    /**
     * Retard en heures, aucun plancher journalier (5h d'écart affiche 5h,
     * pas 0 j), échéance future affichée 0h.
     */
    public function heuresDepuis(\DateTimeImmutable $echeance, \DateTimeImmutable $maintenant): int
    {
        return max(0, (int) round(($maintenant->getTimestamp() - $echeance->getTimestamp()) / 3600));
    }

    /**
     * Lignes du tableau des retards, les plus en retard d'abord (ordre de
     * l'appelant), totaux portés sur l'intégralité des lignes.
     *
     * @param list<array<string, mixed>> $lignes résultat de findEnRetardProjet (échance en string, requête scalaire)
     *
     * @return array{lignes: list<array<string, mixed>>, toutes: list<array<string, mixed>>, total: int, totalHeures: int}
     */
    public function former(\DateTimeImmutable $maintenant, array $lignes): array
    {
        $toutes = [];
        $totalHeures = 0;
        foreach ($lignes as $ligne) {
            $heures = $this->heuresDepuis(new \DateTimeImmutable((string) $ligne['dateEcheance']), $maintenant);
            $totalHeures += $heures;

            $toutes[] = [
                'titre' => $ligne['titre'],
                'responsable' => null !== $ligne['responsablePrenom']
                    ? $ligne['responsablePrenom'].' '.$ligne['responsableNom']
                    : null,
                'heures' => $heures,
            ];
        }

        return [
            'lignes' => array_slice($toutes, 0, self::PLAFOND_LIGNES),
            'toutes' => $toutes,
            'total' => count($lignes),
            'totalHeures' => $totalHeures,
        ];
    }
}
