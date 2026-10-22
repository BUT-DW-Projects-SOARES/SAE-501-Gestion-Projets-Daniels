<?php

namespace App\Service\Dashboard;

/**
 * Calcul pur du donut de répartition des tâches par statut : segments
 * calqués sur les compteurs du dashboard, pourcentages sur la somme des
 * segments (le retard est un surcroît, pas un statut exclusif), segments
 * à zéro omis.
 */
final class Donut
{
    // Rayon du cercle SVG (le template utilise un viewBox 0 0 200 200).
    private const RAYON = 75;

    /**
     * Segments du donut prêts à rendre en SVG (dasharray/dashoffset sur la
     * circonférence 2*PI*RAYON, premier segment à midi, sens horaire).
     * couleurHex est le hex de la variable kanban, pour le PNG du rapport PDF.
     *
     * @param array<string, mixed> $compteurs compteurs tâches du dashboard (aFaire, enCours, terminees, enRetard)
     *
     * @return list<array{key: string, libelle: string, valeur: int, pourcentage: float, couleur: string, couleurHex: string, dasharray: string, dashoffset: float}>
     */
    public function segments(array $compteurs): array
    {
        // Hex des variables kanban fixes de coquille.css (fond blanc du rapport).
        $definitions = [
            ['key' => 'afaire', 'libelle' => 'À faire', 'valeur' => (int) $compteurs['aFaire'], 'couleur' => 'var(--colonne-todo)', 'couleurHex' => '#236579'],
            ['key' => 'encours', 'libelle' => 'En cours', 'valeur' => (int) $compteurs['enCours'], 'couleur' => 'var(--colonne-doing)', 'couleurHex' => '#89600e'],
            ['key' => 'terminees', 'libelle' => 'Terminées', 'valeur' => (int) $compteurs['terminees'], 'couleur' => 'var(--colonne-done)', 'couleurHex' => '#0a6505'],
            ['key' => 'retard', 'libelle' => 'En retard', 'valeur' => (int) $compteurs['enRetard'], 'couleur' => 'var(--tag-urgente-texte)', 'couleurHex' => '#451111'],
        ];

        $somme = 0;
        foreach ($definitions as $definition) {
            $somme += $definition['valeur'];
        }

        if (0 === $somme) {
            return [];
        }

        $circonf = 2 * M_PI * self::RAYON;
        $decalage = 0.0;
        $segments = [];
        foreach ($definitions as $definition) {
            if (0 === $definition['valeur']) {
                continue;
            }

            $arc = $definition['valeur'] / $somme * $circonf;
            $segments[] = [
                'key' => $definition['key'],
                'libelle' => $definition['libelle'],
                'valeur' => $definition['valeur'],
                'pourcentage' => round($definition['valeur'] / $somme * 100, 1),
                'couleur' => $definition['couleur'],
                'couleurHex' => $definition['couleurHex'],
                // Virgules (les espaces seraient aussi valides en SVG).
                'dasharray' => sprintf('%.2f,%.2f', $arc, $circonf - $arc),
                'dashoffset' => round(-$decalage, 2),
            ];
            $decalage += $arc;
        }

        return $segments;
    }
}
