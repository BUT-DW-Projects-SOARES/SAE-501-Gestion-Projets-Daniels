<?php

namespace App\Controller\Home;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\Dashboard\BurndownChartImage;
use App\Service\Projet\ProjetService;
use Dompdf\Dompdf;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

/**
 * Tableau de bord dynamique : /home/dashboard redirige vers le premier
 * projet actif, /home/dashboard/projet-{id} les données du projet choisi,
 * exports CSV et PDF du rapport.
 */
final class HomeController extends AbstractController
{
    /**
     * Dashboard : redirection vers le premier projet actif du compte (admin :
     * id minimal), état vide sans projet-id dans l'URL si aucun projet.
     */
    #[Route('/home/dashboard', name: 'app_dashboard')]
    public function dashboard(
        ProjetRepository $projetRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        $projet = $this->premierProjetActif($projetRepository, $user);

        if (null === $projet) {
            return $this->render('home/index.html.twig', [
                'projet' => null,
            ]);
        }

        // L'URL doit refléter le projet affiché.
        return $this->redirectToRoute('app_dashboard_projet', ['id' => $projet->getId()]);
    }

    /**
     * Tableau de bord du projet choisi : membres (tout rôle) et admin
     * seulement, projet archivé ou inconnu en 404, projet d'autrui en 403.
     */
    #[Route('/home/dashboard/projet-{id}', name: 'app_dashboard_projet', requirements: ['id' => '\d+'])]
    public function dashboardProjet(
        Projet $projet,
        ProjetService $projetService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        return $this->rendu($projet, $colonneRepository, $tacheRepository, $membreProjetRepository, $sprintRepository);
    }

    /**
     * Export CSV des tâches du projet : même garde que le dashboard
     * (membre ou admin, archivé en 404), une ligne par tâche.
     */
    #[Route('/home/dashboard/projet-{id}/export/csv', name: 'app_dashboard_export_csv', requirements: ['id' => '\d+'])]
    public function exportCsv(
        Projet $projet,
        ProjetService $projetService,
        TacheRepository $tacheRepository,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        $lignes = ['id;titre;création;priorité;responsable;échéance;terminaison;colonne;sprint;statut'];
        foreach ($tacheRepository->findProjet($projet->getId()) as $tache) {
            $responsable = null !== $tache->getResponsable()
                ? $tache->getResponsable()->getPrenom().' '.$tache->getResponsable()->getNom()
                : '';

            $lignes[] = implode(';', [
                (string) $tache->getId(),
                $this->champCsv($tache->getTitre()),
                $this->champCsv($tache->getDateCreation()->format('Y-m-d H:i')),
                $this->champCsv($tache->getPriorite()),
                $this->champCsv($responsable),
                $this->champCsv(null !== $tache->getDateEcheance() ? $tache->getDateEcheance()->format('Y-m-d H:i') : ''),
                $this->champCsv(null !== $tache->getDateTerminaison() ? $tache->getDateTerminaison()->format('Y-m-d H:i') : ''),
                $this->champCsv($tache->getColonne()->getNom()),
                $this->champCsv(null !== $tache->getSprint() ? $tache->getSprint()->getNom() : ''),
                $this->champCsv($this->libelleStatut($tache->getColonne()->getType())),
            ]);
        }

        // BOM UTF-8 : Excel reconnaît le fichier comme UTF-8 (accents lisibles).
        $contenu = "\u{FEFF}".implode("\n", $lignes);

        return new Response($contenu, Response::HTTP_OK, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="taches-'.$this->slugProjet($projet).'-'.$projet->getId().'-'.(new \DateTimeImmutable())->format('Y-m-d').'.csv"',
        ]);
    }

    /**
     * Export PDF (dompdf) du rapport du projet : même garde que le
     * dashboard, mêmes données réelles que le rendu.
     */
    #[Route('/home/dashboard/projet-{id}/export/pdf', name: 'app_dashboard_export_pdf', requirements: ['id' => '\d+'])]
    public function exportPdf(
        Projet $projet,
        ProjetService $projetService,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        BurndownChartImage $burndownChartImage,
        LoggerInterface $logger,
        Environment $twig,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        $donnees = $this->donneesTaches($projet, $tacheRepository);

        // Répartition : tous les membres du projet, même sans tâche assignée.
        $tachesParMembre = [];
        foreach ($donnees['taches'] as $tache) {
            if (null !== ($responsable = $tache->getResponsable()) && null !== $responsable->getId()) {
                $tachesParMembre[$responsable->getId()][] = $tache;
            }
        }

        $membres = [];
        foreach ($membreProjetRepository->findProjet($projet->getId()) as $membre) {
            $membres[] = [
                'nom' => $membre->getUtilisateur()->getPrenom().' '.$membre->getUtilisateur()->getNom(),
                'taches' => count($tachesParMembre[$membre->getUtilisateur()->getId()] ?? []),
            ];
        }

        // Graphique du burndown (PNG en base64) : dompdf ne rend pas le SVG.
        $compteurs = $donnees['compteurs'];
        $burndown = $this->burndown($projet, $tacheRepository, $compteurs['total'], $compteurs['terminees']);
        $base64 = null;
        if (0 < $compteurs['total'] && 0 < $burndown['nbJours'] && null !== ($png = $burndownChartImage->rendreBase64($burndown))) {
            $base64 = 'data:image/png;base64,'.$png;
        }

        $html = $twig->load('report/projet-pdf.html.twig')->render([
            'projet' => $projet,
            'dateGeneration' => new \DateTimeImmutable(),
            'compteurs' => $compteurs,
            'membres' => $membres,
            // Rapport durable: liste des retards complète (le dashboard
            // plafonne son tableau à 10 lignes).
            'retards' => $donnees['retardsTous'],
            'totalRetards' => $donnees['totalRetards'],
            'totalRetardHeures' => $donnees['totalRetardHeures'],
            'burndownPng' => $base64,
            'burndownVide' => $burndown['messageVide'],
        ]);

        // dompdf n'a pas de logger par défaut: ses erreurs internes seraient
        // sinon des 500 sans trace.
        try {
            $dompdf = new Dompdf();
            $dompdf->loadHtml($html);
            $dompdf->setPaper('A4');
            $dompdf->render();
        } catch (\Throwable $e) {
            $logger->error('Export PDF du projet {id} en échec: {message}', ['id' => $projet->getId(), 'message' => $e->getMessage()]);
            throw $e;
        }

        return new Response($dompdf->output(), Response::HTTP_OK, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'attachment; filename="rapport-'.$this->slugProjet($projet).'-'.$projet->getId().'-'.(new \DateTimeImmutable())->format('Y-m-d').'.pdf"',
        ]);
    }

    /**
     * Données tâches du projet en lecture seule : mêmes définitions pour le
     * rendu du dashboard et le rapport PDF (compteurs, retards).
     *
     * @return array<string, mixed>
     */
    private function donneesTaches(Projet $projet, TacheRepository $tacheRepository): array
    {
        $maintenant = new \DateTimeImmutable();
        $taches = $tacheRepository->findProjet($projet->getId());

        // Retards en heures, aucun plancher journalier (5h d'écart affiche 5h,
        // pas 0 j): le tableau du dashboard plafonne à 10 lignes, le rapport
        // PDF porte la liste complète, le total porte sur l'intégralité.
        $retardsTous = $tacheRepository->findEnRetardProjet($projet->getId(), Colonne::TYPE_FIN);
        $retardsTousFormes = [];
        $totalRetardHeures = 0;
        foreach ($retardsTous as $ligne) {
            // dateEcheance arrive en string (requête scalaire), pas en DateTime.
            $echeance = new \DateTimeImmutable((string) $ligne['dateEcheance']);
            $heures = max(0, (int) round(($maintenant->getTimestamp() - $echeance->getTimestamp()) / 3600));
            $totalRetardHeures += $heures;

            $retardsTousFormes[] = [
                'titre' => $ligne['titre'],
                'responsable' => null !== $ligne['responsablePrenom']
                    ? $ligne['responsablePrenom'].' '.$ligne['responsableNom']
                    : null,
                'heures' => $heures,
            ];
        }

        $retards = array_slice($retardsTousFormes, 0, 10);

        // Statuts par colonne (mêmes libellés que le kanban); une tâche hors
        // des trois colonnes connues ne compte que dans le total.
        $total = count($taches);
        $compteurs = [
            'total' => $total,
            'aFaire' => $tacheRepository->countParColonneProjet($projet->getId(), Colonne::TYPE_A_FAIRE),
            'enCours' => $tacheRepository->countParColonneProjet($projet->getId(), Colonne::TYPE_EN_COURS),
            'terminees' => $tacheRepository->countParColonneProjet($projet->getId(), Colonne::TYPE_FIN),
            'enRetard' => $tacheRepository->countEnRetardProjet($projet->getId(), Colonne::TYPE_FIN),
        ];

        return [
            'taches' => $taches,
            'retards' => $retards,
            'retardsTous' => $retardsTousFormes,
            'totalRetards' => count($retardsTous),
            'totalRetardHeures' => $totalRetardHeures,
            'compteurs' => $compteurs,
        ];
    }

    private function rendu(
        Projet $projet,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
        MembreProjetRepository $membreProjetRepository,
        SprintRepository $sprintRepository,
    ): Response {
        $donnees = $this->donneesTaches($projet, $tacheRepository);
        /** @var list<Tache> $taches */
        $taches = $donnees['taches'];

        // Regroupement des tâches par colonne (une requête, pas une par colonne).
        $tachesParColonne = [];
        foreach ($taches as $tache) {
            $tachesParColonne[$tache->getColonne()->getId()][] = $tache;
        }

        // Tâches par membre, pour la répartition de la charge.
        $tachesParMembre = [];
        foreach ($taches as $tache) {
            if (null !== ($responsable = $tache->getResponsable()) && null !== $responsable->getId()) {
                $tachesParMembre[$responsable->getId()][] = $tache;
            }
        }

        // Board des sprints, lecture seule : entités (dates, objectif, nom) et
        // tâches regroupées par sprint, le compteur est fait dans le template.
        $tachesParSprint = [];
        foreach ($taches as $tache) {
            if (null !== ($sprintTache = $tache->getSprint()) && null !== $sprintTache->getId()) {
                $tachesParSprint[$sprintTache->getId()][] = $tache;
            }
        }
        // Même tri que la page sprints: le drag-and-drop insère toujours en
        // fin de sprint, l'ordre est tache.ordre puis tache.id.
        $comparateurOrdre = static fn (Tache $a, Tache $b): int => [$a->getOrdre(), $a->getId()] <=> [$b->getOrdre(), $b->getId()];
        foreach ($tachesParSprint as &$tachesSprint) {
            usort($tachesSprint, $comparateurOrdre);
        }
        unset($tachesSprint);

        $lignesSprints = $sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS);

        $sprints = [];
        foreach ($lignesSprints as $ligne) {
            $sprints[] = $ligne['sprint'];
        }

        // Deuxième rangée de statistiques : sprints du projet, mêmes
        // définitions que la page sprints (en retard exclusif de Terminé).
        $aujourdhui = (new \DateTimeImmutable())->format('Y-m-d');
        $compteursSprints = ['total' => count($lignesSprints), 'aFaire' => 0, 'enCours' => 0, 'termines' => 0, 'enRetard' => 0];
        foreach ($lignesSprints as $ligne) {
            $sprint = $ligne['sprint'];

            if ($aujourdhui > $sprint->getDateFin()->format('Y-m-d')) {
                if (0 < $ligne['enCours'] + $ligne['aFaire']) {
                    $compteursSprints['enRetard']++;
                } else {
                    $compteursSprints['termines']++;
                }
            } elseif ($aujourdhui < $sprint->getDateDebut()->format('Y-m-d')) {
                $compteursSprints['aFaire']++;
            } else {
                $compteursSprints['enCours']++;
            }
        }

        $compteurs = $donnees['compteurs'];

        return $this->render('home/index.html.twig', [
            'projet' => $projet,
            'colonnes' => $colonneRepository->findProjet($projet->getId()),
            'tachesParColonne' => $tachesParColonne,
            'membres' => $membreProjetRepository->findProjet($projet->getId()),
            'tachesParMembre' => $tachesParMembre,
            'retards' => $donnees['retards'],
            'totalRetards' => $donnees['totalRetards'],
            'totalRetardHeures' => $donnees['totalRetardHeures'],
            'compteurs' => $compteurs,
            'sprints' => $sprints,
            'tachesParSprint' => $tachesParSprint,
            'compteursSprints' => $compteursSprints,
            'burndown' => $this->burndown($projet, $tacheRepository, $compteurs['total'], $compteurs['terminees']),
        ]);
    }

    /**
     * Premier projet actif du compte (admin : id minimal) : cible commune du
     * dashboard, de la page sprints et du kanban sans projet-id.
     */
    private function premierProjetActif(ProjetRepository $projetRepository, Utilisateur $user): ?Projet
    {
        if (in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true)) {
            return $projetRepository->createQueryBuilder('p')
                ->andWhere('p.archive = :archive')
                ->setParameter('archive', false)
                ->orderBy('p.id', \SortDirection::Ascending)
                ->setMaxResults(1)
                ->getQuery()
                ->getOneOrNullResult();
        }

        return $projetRepository->findPremierActifUtilisateur($user->getId());
    }

    private function requireUtilisateur(): Utilisateur
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }

    /**
     * Burndown réel du projet : fenêtre du jour de début (dateDebut, sinon la
     * plus vieille tâche) à aujourd'hui; droite idéale (total du premier jour
     * vers 0) et travail restant réel par jour.
     */
    private function burndown(Projet $projet, TacheRepository $tacheRepository, int $total, int $terminees): array
    {
        $width = 560;
        $height = 320;
        // Marges latérales symétriques : le graphique est centré dans le viewBox.
        $left = 40;
        $right = 40;
        $top = 12;
        $bottom = 30;
        $plotW = $width - $left - $right;
        $plotH = $height - $top - $bottom;

        $finJour = (new \DateTimeImmutable())->format('Y-m-d');

        $lignes = $tacheRepository->findBurndownProjet($projet->getId());
        $datesCreation = [];
        $datesTerminaison = [];
        foreach ($lignes as $ligne) {
            $datesCreation[] = substr((string) $ligne['dateCreation'], 0, 10);
            $datesTerminaison[] = null === $ligne['dateTerminaison'] ? null : substr((string) $ligne['dateTerminaison'], 0, 10);
        }

        $debutJour = $projet->getDateDebut() instanceof \DateTimeInterface
            ? $projet->getDateDebut()->format('Y-m-d')
            : (null !== ($plusVieille = $tacheRepository->findMinDateCreationProjet($projet->getId()))
                ? $plusVieille->format('Y-m-d')
                : null);

        // Fenêtre inexistante (pas de début, pas de tâche, ou début dans le
        // futur) : graphique neutre, aucune série.
        if (null === $debutJour || $debutJour > $finJour || [] === $lignes) {
            $pasGrille = 1;
            $grid = [];
            for ($value = 0; $value <= 1; $value += $pasGrille) {
                $grid[] = [
                    'label' => $value,
                    'y' => round($top + (1 - $value) * $plotH, 1),
                ];
            }

            // Pas de fenêtre calculable: le dashboard/PDF affichent le message
            // au lieu d'une grille neutre sans série.
            return [
                'grid' => $grid,
                'days' => [],
                'series' => [],
                'dayLabelY' => $height - 10,
                'nbJours' => 0,
                'messageVide' => [] === $lignes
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

    /**
     * Champ CSV : guillemetage si séparateur, guillemet ou retour à la ligne
     * (le guillemet interne est doublé); 1er caractère de formule (=, +, -,
     * @) préfixé d'un tab, invisible et non évalué par Excel/LibreOffice.
     */
    private function champCsv(string $valeur): string
    {
        if (preg_match('/^[=+@-]/', $valeur)) {
            $valeur = "\t".$valeur;
        }

        if (preg_match('/[;"\r\n]/', $valeur)) {
            return '"'.str_replace('"', '""', $valeur).'"';
        }

        return $valeur;
    }

    /**
     * Nom de fichier ASCII d'un projet: accents posés, séparé par tiret,
     * repli "projet" si le nom ne laisse aucun caractère utilisable.
     */
    private function slugProjet(Projet $projet): string
    {
        $slug = strtr(strtolower($projet->getNom()), [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c',
            'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'ö' => 'o', 'û' => 'u', 'ü' => 'u', 'ù' => 'u', 'œ' => 'oe',
        ]);
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', $slug), '-');

        return '' === $slug ? 'projet' : $slug;
    }

    /**
     * Libellé d'affichage du statut (type de colonne), repli sur la valeur
     * brute pour un type inconnu.
     */
    private function libelleStatut(string $type): string
    {
        return [
            Colonne::TYPE_A_FAIRE => 'À faire',
            Colonne::TYPE_EN_COURS => 'En cours',
            Colonne::TYPE_FIN => 'Terminée',
            Colonne::TYPE_LIBRE => 'Libre',
        ][$type] ?? $type;
    }
}
