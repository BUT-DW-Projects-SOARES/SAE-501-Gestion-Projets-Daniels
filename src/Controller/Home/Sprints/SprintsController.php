<?php

namespace App\Controller\Home\Sprints;

use App\Controller\Home\BoardController;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Service\Board\BoardSoumission;
use App\Service\Board\SprintsBoardService;
use App\Service\Projet\ProjetService;
use App\Service\Sprint\SprintService;
use App\Service\Tache\TacheService;
use Symfony\Bridge\Doctrine\Attribute\MapEntity;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sprints du projet: création, modification, suppression des sprints (chef ou admin) et de leurs tâches
 * (gardes par tâche, comme le kanban), sans projet-id: premier projet actif.
 */
final class SprintsController extends BoardController
{
    #[Route('/home/sprints', name: 'app_sprints')]
    public function index(
        Request $request,
        SprintsBoardService $sprintsBoardService,
        ProjetRepository $projetRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $projet = $this->premierProjetActif($projetRepository, $user);

        if (null !== $projet) {
            // L'URL doit refléter le projet affiché.
            return $this->redirectToRoute('app_sprints_projet', ['id' => $projet->getId()]);
        }

        return $this->rendu($request, null, $user, $sprintsBoardService, 'app_sprints', []);
    }

    /**
     * Sprints du projet choisi : 403 si non-membre non-admin, 404 si projet
     * archivé ou inconnu.
     */
    #[Route('/home/sprints/projet-{id}', name: 'app_sprints_projet', requirements: ['id' => '\d+'])]
    public function projet(
        Request $request,
        Projet $projet,
        ProjetService $projetService,
        SprintsBoardService $sprintsBoardService,
    ): Response {
        $user = $this->requireUtilisateur();

        if (!$projetService->peutVoir($projet, $user)) {
            throw $this->createAccessDeniedException();
        }

        if ($projet->isArchive()) {
            throw $this->createNotFoundException();
        }

        return $this->rendu($request, $projet, $user, $sprintsBoardService, 'app_sprints_projet', ['id' => $projet->getId()]);
    }

    /**
     * Déplacement d'un sprint (drop du drag-and-drop) : réponse courte
     * (statut + message) sur tous les cas, le JS en fait le rollback et le toast.
     */
    #[Route('/home/sprints/projet-{id}/sprint/{sprintId}/deplacer', name: 'app_sprints_sprint_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'sprintId' => '\d+'])]
    public function deplacerSprint(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'sprintId')]
        Sprint $sprint,
        ProjetService $projetService,
        SprintService $sprintService,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_sprints_projet', $paramsRoute);

        if (!$projetService->peutGerer($projet, $user)) {
            return $echec('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $echec('Projet archivé.', Response::HTTP_NOT_FOUND);
        }

        // Le sprint déplacé doit être sur le board de ce projet.
        if ($sprint->getProjet()->getId() !== $projet->getId()) {
            return $echec('Sprint introuvable.', Response::HTTP_NOT_FOUND);
        }

        $form = $this->container->get('form.factory')
            ->createNamedBuilder('sprint_'.$sprint->getId().'_deplacer', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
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

            $avant = $sprintRepository->find((int) $position);

            if (null === $avant) {
                return $echec("Ce sprint n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($avant->getProjet()->getId() !== $projet->getId()) {
                return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $sprintService->deplacer($sprint, $avant);
        } catch (\InvalidArgumentException) {
            return $echec('Position invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Sprint déplacé.');

            return $this->redirectToRoute('app_sprints_projet', $paramsRoute);
        }

        return new Response(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Déplacement d'une tâche entre sprints : réponse courte sur tous les
     * cas, "sans-sprint" = tâche orpheline (sprint NULL).
     */
    #[Route('/home/sprints/projet-{id}/tache/{tacheId}/deplacer-sprint', name: 'app_sprints_tache_deplacer', methods: ['POST'], requirements: ['id' => '\d+', 'tacheId' => '\d+'])]
    public function deplacerTacheSprint(
        Request $request,
        Projet $projet,
        #[MapEntity(id: 'tacheId')]
        Tache $tache,
        ProjetService $projetService,
        TacheService $tacheService,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $paramsRoute = ['id' => $projet->getId()];
        $echec = fn (string $message, int $statut) => $this->jsonDeplacement($message, $statut, $request, 'app_sprints_projet', $paramsRoute);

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
            ->createNamedBuilder('tache_'.$tache->getId().'_deplacer_sprint', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
            ->add('sprint', TextType::class)
            ->getForm();
        $form->handleRequest($request);

        if (!$form->isValid()) {
            $message = $this->estJetonInvalide($form) ? 'Requête invalide.' : 'Déplacement refusé.';

            return $echec($message, Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $cible = null;
        $cibleSoumise = (string) $form->get('sprint')->getData();

        if ('sans-sprint' !== $cibleSoumise) {
            if (!ctype_digit($cibleSoumise)) {
                return $echec('Sprint invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            $cible = $sprintRepository->find((int) $cibleSoumise);

            if (null === $cible) {
                return $echec("Ce sprint n'existe plus.", Response::HTTP_NOT_FOUND);
            }

            if ($cible->getProjet()->getId() !== $projet->getId()) {
                return $echec('Sprint invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
            }
        }

        try {
            $tacheService->deplacerSprint($tache, $cible);
        } catch (\InvalidArgumentException) {
            return $echec('Sprint invalide.', Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        if ($this->estModeFormulaire($request)) {
            $this->addFlash('success', 'Tâche déplacée.');

            return $this->redirectToRoute('app_sprints_projet', $paramsRoute);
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
        SprintsBoardService $sprintsBoardService,
        string $route,
        array $paramsRoute,
    ): Response {
        if (null === $projet) {
            // État vide : aucun projet actif, pas de projet-id dans l'URL.
            return $this->render('home/sprints.html.twig', [
                'projet' => null,
                'lignes' => [],
                'tachesParSprint' => [],
                'tachesSansSprint' => [],
                'taches' => [],
                'compteurs' => ['total' => 0, 'aFaire' => 0, 'enCours' => 0, 'fait' => 0, 'enRetard' => 0],
                'membres' => [],
                'peutGerer' => false,
                'peutModifier' => [],
                'peutSupprimer' => [],
                'forms' => [],
            ]);
        }

        $board = $sprintsBoardService->charger($projet, $user);
        $soumission = $sprintsBoardService->soumission($request, $board, $user);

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
            BoardSoumission::REFUS => $this->reRenduTemplate('home/sprints.html.twig', $board->vars(), Response::HTTP_FORBIDDEN, null),
            BoardSoumission::ERREURS => $this->reRenduTemplate('home/sprints.html.twig', $board->vars(), Response::HTTP_UNPROCESSABLE_ENTITY, $soumission->modaleOuverte),
            default => $this->render('home/sprints.html.twig', $board->vars()),
        };
    }
}
