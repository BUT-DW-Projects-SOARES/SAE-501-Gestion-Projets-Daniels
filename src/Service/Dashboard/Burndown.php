<?php

namespace App\Service\Dashboard;

/**
 * Calcul pur du burndown du dashboard et du rapport PDF : fenêtre, séries
 * idéale et réelle, grille, libellés de jours (même contrat de tableau que
 * le rendu SVG et le PNG).
 */
final class Burndown
{
    /**
     * Série du burndown sur la fenêtre du jour de début à aujourd'hui.
     *
     * @param \DateTimeImmutable $maintenant "aujourd'hui" injecté (tests sans horloge système)
     * @param string|null $debutJour date de départ de la fenêtre "Y-m-d" (null sans fenêtre)
     * @param list<string> $datesCreation dates de création des tâches "Y-m-d"
     * @param list<string|null> $datesTerminaison dates de complétion "Y-m-d", null si non terminée
     * @param int $total tâches du projet (compteur du dashboard)
     * @param int $terminees tâches de la colonne fin (compteur du dashboard)
     *
     * @return array<string, mixed>
     */
    public function calculer(
        \DateTimeImmutable $maintenant,
        ?string $debutJour,
        array $datesCreation,
        array $datesTerminaison,
        int $total,
        int $terminees,
    ): array {
        $width = 560;
        $height = 320;
        // Marges latérales symétriques : le graphique est centré dans le viewBox.
        $left = 40;
        $right = 40;
        $top = 12;
        $bottom = 30;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;

        $finJour = $maintenant->format('Y-m-d');

        // Fenêtre inexistante (pas de début, ou début dans le futur) :
        // graphique neutre, aucune série.
        if (null === $debutJour || $debutJour > $finJour || [] === $datesCreation) {
            $pasGrille = 1;
            $grid = [];
            for ($value = 0; $value <= 1; $value += $pasGrille) {
                $grid[] = [
                    'label' => $value,
                    'y' => round($top + (1 - $value) * $plotH, 1),
                ];
            }

            // Pas de fenêtre calculable: le dashboard/PDF affichent le
            // message au lieu d'une grille neutre sans série.
            return [
                'grid' => $grid,
                'days' => [],
                'series' => [],
                'dayLabelY' => $height - 10,
                'nbJours' => 0,
                'messageVide' => [] === $datesCreation
                    ? 'Aucune tâche sur ce projet : le diagramme reste vide.'
                    : 'Le projet démarre le '.(new \DateTimeImmutable($debutJour))->format('d/m/Y').' : le diagramme de burndown est vide pour l\'instant.',
            ];
        }

        // Plafond d'affichage : au-delà d'un an, la fenêtre garde l'année la
        // plus récente (le nombre de points du SVG reste lisible).
        $plafond = (new \DateTimeImmutable($finJour))->modify('-365 days')->format('Y-m-d');
        if ($debutJour < $plafond) {
            $debutJour = $plafond;
        }

        $nbJours = 0;
        for ($jour = new \DateTimeImmutable($debutJour); $jour->format('Y-m-d') <= $finJour; $jour = $jour->modify('+1 day')) {
            $nbJours++;
        }

        // Idéale : droite linéaire du total des tâches présentes au premier
        // jour de la fenêtre vers 0 au dernier jour.
        $totalPremierJour = 0;
        foreach ($datesCreation as $date) {
            if ($date <= $debutJour) {
                $totalPremierJour++;
            }
        }

        $ideal = [];
        for ($i = 0; $i < $nbJours; $i++) {
            $ideal[] = $nbJours > 1 ? (int) round($totalPremierJour * ($nbJours - 1 - $i) / ($nbJours - 1)) : $totalPremierJour;
        }

        // Réelle : pour chaque jour, tâches créées avant ce jour et pas encore
        // terminées (complétion absente ou postérieure).
        $reel = [];
        for ($jour = new \DateTimeImmutable($debutJour); $jour->format('Y-m-d') <= $finJour; $jour = $jour->modify('+1 day')) {
            $cle = $jour->format('Y-m-d');
            $restant = 0;
            foreach ($datesCreation as $i => $date) {
                if ($date <= $cle && (null === $datesTerminaison[$i] || $datesTerminaison[$i] > $cle)) {
                    $restant++;
                }
            }
            $reel[] = $restant;
        }
        // Dernière valeur alignée sur le compteur "Terminées" du dashboard
        // (colonne fin), pas sur l'historique de complétion.
        $reel[count($reel) - 1] = $total - $terminees;

        $maxReel = 0;
        foreach ($reel as $valeur) {
            $maxReel = max($maxReel, $valeur);
        }
        $yMax = max(1, $totalPremierJour, $maxReel);

        $toPoints = static function (array $values) use ($left, $top, $plotW, $plotH, $yMax): array {
            $last = count($values) - 1;
            $points = [];
            foreach ($values as $i => $value) {
                $points[] = [
                    round($left + ($last > 0 ? $i * $plotW / $last : 0), 1),
                    round($top + ($yMax - $value) * $plotH / $yMax, 1),
                ];
            }

            return $points;
        };

        $series = [];
        foreach ([
            ['key' => 'ideal', 'label' => 'Charge idéale', 'color' => '#F2C94C', 'values' => $ideal],
            ['key' => 'actual', 'label' => 'Charge réelle', 'color' => '#E63946', 'values' => $reel],
        ] as $line) {
            $points = $toPoints($line['values']);
            $series[] = [
                'key' => $line['key'],
                'label' => $line['label'],
                'color' => $line['color'],
                'points' => $points,
                'line' => implode(' ', array_map(static fn (array $p): string => $p[0] . ',' . $p[1], $points)),
            ];
        }

        $pasGrille = $yMax < 2 ? 1 : 2;
        $grid = [];
        for ($value = 0; $value <= $yMax; $value += $pasGrille) {
            $grid[] = [
                'label' => $value,
                'y' => round($top + ($yMax - $value) * $plotH / $yMax, 1),
            ];
        }

        // Libellés des jours : 7 au plus, répartis sur la fenêtre (dates courtes).
        $indices = [];
        $nbLabels = min(7, $nbJours);
        for ($i = 0; $i < $nbLabels; $i++) {
            $indices[$nbLabels > 1 ? (int) round($i * ($nbJours - 1) / ($nbLabels - 1)) : 0] = true;
        }

        $days = [];
        for ($i = 0; $i < $nbJours; $i++) {
            if (isset($indices[$i])) {
                $days[] = [
                    'label' => (new \DateTimeImmutable($debutJour))->modify('+'.$i.' days')->format('d/m'),
                    'x' => round($left + ($nbJours > 1 ? $i * $plotW / ($nbJours - 1) : 0), 1),
                ];
            }
        }

        return [
            'grid' => $grid,
            'days' => $days,
            'series' => $series,
            'dayLabelY' => $height - 10,
            'nbJours' => $nbJours,
            'messageVide' => null,
        ];
    }
}
