<?php

namespace App\Controller\Home\Kanban;

use App\Controller\Home\BoardController;
use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\ProjetRepository;
use App\Repository\TacheRepository;
use App\Service\Board\BoardSoumission;
use App\Service\Board\KanbanBoard;
use App\Service\Board\KanbanBoardService;
use App\Service\Projet\ProjetService;
use App\Service\Tache\TacheService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Kanban du projet: tâches et colonnes (édition/suppression gardées par tâche, drag-and-drop), sans projet-id: premier projet actif.
 */
final class KanbanController extends BoardController
{
    #[Route('/home/kanban', name: 'app_kanban')]
    public function index(
        Request $request,
        KanbanBoardService $kanbanBoardService,
        ProjetRepository $projetRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $projet = $this->premierProjetActif($projetRepository, $user);

        if (null !== $projet) {
            // L'URL doit refléter le projet affiché.
            return $this->redirectToRoute('app_kanban_projet', ['id' => $projet->getId()]);
        }

        return $this->rendu($request, null, $user, $kanbanBoardService, 'app_kanban', []);
    }

    /**
     * Kanban du projet choisi : 403 si non-membre non-admin, 404 si projet
     * archivé ou inconnu.
     */
    #[Route('/home/kanban/projet-{id}', name: 'app_kanban_projet', requirements: ['id' => '\d+'])]
    public function projet(
        Request $request,
        Projet $projet,
        ProjetService $projetService,
        KanbanBoardService $kanbanBoardService,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        return $this->rendu($request, $projet, $user, $kanbanBoardService, 'app_kanban_projet', ['id' => $projet->getId()]);
    }

    /**
     * Déplacement d'une tâche (drop du drag-and-drop) : réponse courte
     * (statut + message) sur tous les cas, le JS en fait le rollback et le toast.
     */
    #[Route('/home/kanban/projet-{id}/tache/{tacheId}/deplacer', name: 'app_kanban_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'tacheId' => '\d+'])]
    public function deplacer(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'tacheId')]
        Tache $tache,
        ProjetService $projetService,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
        TacheRepository $tacheRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_kanban_projet', $paramsRoute);

        if (!$projetService->peutVoir($projet, $user)) {
            return $echec('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $echec('Projet archivé.', Response::HTTP_NOT_FOUND);
        }

        // La tâche déplacée doit être sur le board de ce projet (FK colonne).
        if ($tache->getColonne()->getProjet()->getId() !== $projet->getId()) {
            return $echec('Tâche introuvable.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->container->get('form.factory')
            ->createNamedBuilder('tache_'.$tache->getId().'_deplacer', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
            ->add('colonne', IntegerType::class)
            ->add('position', TextType::class)
            ->getForm();
        $form->handleRequest($request);

        if (!$form->isValid()) {
            $message = $this->estJetonInvalide($form) ? 'Requête invalide.' : 'Déplacement refusé.';

            return $echec($message, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cible = $colonneRepository->find((int) $form->get('colonne')->getData());

        if (null === $cible) {
            return $echec("Cette colonne n'existe plus.", Response::HTTP_NOT_FOUND);
        }

        if ($cible->getProjet()->getId() !== $projet->getId()) {
            return $echec('Colonne invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $position = (string) $form->get('position')->getData();
        $avant = null;

        if ('fin' !== $position) {
            if (!ctype_digit($position)) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $avant = $tacheRepository->find((int) $position);

            if (null === $avant) {
                return $echec("Cette tâche n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($avant->getColonne()->getProjet()->getId() !== $projet->getId()
                || $avant->getColonne()->getId() !== $cible->getId()) {
                // Le point d'insertion doit être une carte de la colonne cible.
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $tacheService->deplacer($tache, $cible, $avant);
        } catch (\InvalidArgumentException) {
            return $echec('Colonne invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Tâche déplacée.');

            return $this->redirectToRoute('app_kanban_projet', $paramsRoute);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Déplacement d'une colonne (drop du drag-and-drop) : réponse courte
     * (statut + message) sur tous les cas, le JS en fait le rollback et le toast.
     */
    #[Route('/home/kanban/projet-{id}/colonne/{colonneId}/deplacer', name: 'app_kanban_colonne_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'colonneId' => '\d+'])]
    public function deplacerColonne(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'colonneId')]
        Colonne $colonne,
        ProjetService $projetService,
        TacheService $tacheService,
        ColonneRepository $colonneRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_kanban_projet', $paramsRoute);

        if (!$projetService->peutVoir($projet, $user)) {
            return $echec('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $echec('Projet archivé.', Response::HTTP_NOT_FOUND);
        }

        // La colonne déplacée doit être sur le board de ce projet.
        if ($colonne->getProjet()->getId() !== $projet->getId()) {
            return $echec('Colonne introuvable.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->container->get('form.factory')
            ->createNamedBuilder('colonne_'.$colonne->getId().'_deplacer', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
            ->add('position', TextType::class)
            ->getForm();
        $form->handleRequest($request);

        if (!$form->isValid()) {
            $message = $this->estJetonInvalide($form) ? 'Requête invalide.' : 'Déplacement refusé.';

            return $echec($message, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $position = (string) $form->get('position')->getData();
        $avant = null;

        if ('fin' !== $position) {
            if (!ctype_digit($position)) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $avant = $colonneRepository->find((int) $position);

            if (null === $avant) {
                return $echec("Cette colonne n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($avant->getProjet()->getId() !== $projet->getId()) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $tacheService->deplacerColonne($colonne, $avant);
        } catch (\InvalidArgumentException) {
            return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Colonne déplacée.');

            return $this->redirectToRoute('app_kanban_projet', $paramsRoute);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Rendu du board: le service porte le chargement, l'assemblage des
     * formulaires et le dispatch des soumissions, le contrôleur porte la
     * réponse (flashes, redirect PRG, re-rendu 422/403, rendu final).
     */
    private function rendu(
        Request $request,
        ?Projet $projet,
        Utilisateur $user,
        KanbanBoardService $kanbanBoardService,
        string $route,
        array $paramsRoute,
    ): Response {
        if (null === $projet) {
            // État vide : aucun projet actif, pas de projet-id dans l'URL.
            return $this->render('home/kanban.html.twig', [
                'projet' => null,
                'colonnes' => [],
                'colonnesTetes' => [],
                'taches' => [],
                'tachesParColonne' => [],
                'membres' => [],
                'peutModifier' => [],
                'peutSupprimer' => [],
                'forms' => [],
                'icones' => $this->iconesBootstrap(),
            ]);
        }

        $board = $kanbanBoardService->charger($projet, $user);
        $soumission = $kanbanBoardService->soumission($request, $board, $user);

        foreach ($soumission->flashes as [$type, $message]) {
            $this->addFlash($type, $message);
        }

        // Re-rendu des erreurs: le toast "Requête invalide." n'apparaît que
        // si l'échec vient du jeton falsifié.
        if ($soumission->verifieJeton) {
            $this->flashJetonInvalide($soumission->formErreur);
        }

        return match ($soumission->type) {
            BoardSoumission::ANCIEN, BoardSoumission::SUCCES => $this->redirectToRoute($route, $paramsRoute),
            BoardSoumission::REFUS => $this->reRenduTemplate('home/kanban.html.twig', $this->varsKanban($board), Response::HTTP_FORBIDDEN, null),
            BoardSoumission::ERREURS => $this->reRenduTemplate('home/kanban.html.twig', $this->varsKanban($board), Response::HTTP_UNPROCESSABLE_ENTITY, $soumission->modaleOuverte),
            default => $this->render('home/kanban.html.twig', $this->varsKanban($board)),
        };
    }

    /**
     * Variables du board pour le template, icônes lues par le contrôleur
     * (source unique, pas de cache statique côté service).
     *
     * @return array<string, mixed>
     */
    private function varsKanban(KanbanBoard $board): array
    {
        return $board->vars() + ['icones' => $this->iconesBootstrap()];
    }

    /**
     * Icônes Bootstrap triées, lues à chaque appel depuis la source unique
     * assets/data/bootstrap-icons.json (nom => point de code), pas de cache statique.
     *
     * @return list<string>
     */
    private function iconesBootstrap(): array
    {
        $chemin = $this->getParameter('kernel.project_dir') . '/assets/data/bootstrap-icons.json';

        if (!is_file($chemin) || false === ($contenu = file_get_contents($chemin))) {
            return [];
        }

        $brut = json_decode($contenu, true);

        if (!is_array($brut)) {
            return [];
        }

        // Les clés JSON ne sont pas supposées string: une clé numérique
        // n'est pas un nom d'icône, elle est ignorée.
        $noms = [];
        foreach (array_keys($brut) as $nom) {
            if (is_string($nom)) {
                $noms[] = 'bi-' . $nom;
            }
        }
        sort($noms);

        return $noms;
    }
}
