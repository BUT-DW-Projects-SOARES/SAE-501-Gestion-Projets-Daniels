<?php

namespace App\Controller\Api\Sprint;

use App\Api\SprintInput;
use App\Controller\Api\ApiBaseController;
use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Sprint;
use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Service\Projet\ProjetService;
use App\Service\Sprint\SprintService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * API JSON des sprints d'un projet (/api/sprints): lecture membre ou admin, écriture chef ou admin, mêmes gardes et service que le board web.
 */
final class SprintApiController extends ApiBaseController
{
    #[Route('/api/sprints', name: 'api_sprints', methods: ['GET'])]
    public function liste(
        Request $request,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        SprintRepository $sprintRepository,
    ): Response {
        $user = $this->requireUtilisateur();
        $projetId = $this->projetIdRequete($request);

        if (null === $projetId) {
            return $this->jsonValidation(['projetId' => ["Saisissez l'identifiant du projet."]]);
        }

        $projet = $this->gardeProjet($projetRepository->find($projetId), $projetService, $user);

        if ($projet instanceof Response) {
            return $projet;
        }

        // Progression par sprint (terminées / en cours / à faire), même
        // requête que le board web du projet.
        $json = [];
        foreach ($sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS) as $ligne) {
            $json[] = $this->sprintJson($ligne['sprint'], $ligne['terminees'], $ligne['enCours'], $ligne['aFaire']);
        }

        return $this->jsonOk($json);
    }

    #[Route('/api/sprints', name: 'api_sprint_create', methods: ['POST'])]
    public function creer(
        Request $request,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        SprintService $sprintService,
        ValidatorInterface $validator,
    ): Response {
        $user = $this->requireUtilisateur();
        $corps = $this->corpsJson($request);

        if (null === $corps) {
            return $this->jsonErreur('Le corps de la requête doit être un JSON valide.', Response::HTTP_BAD_REQUEST);
        }

        // Garde d'écriture avant validation : un POST non autorisé est
        // refusé (403) quel que soit le corps.
        if (!isset($corps['projetId'])) {
            return $this->jsonValidation(['projetId' => ["Saisissez l'identifiant du projet."]]);
        }

        $erreurs = [];
        $projetId = $this->idCorps($corps, 'projetId', "Saisissez l'identifiant du projet.", $erreurs);

        if (null === $projetId) {
            return $this->jsonValidation($erreurs);
        }

        $projet = $this->gardeEcritureProjet($projetRepository->find($projetId), $projetService, $user);

        if ($projet instanceof Response) {
            return $projet;
        }

        $input = new SprintInput();
        $input->nom = $this->chaine($corps['nom'] ?? null);
        $input->objectif = $this->chaine($corps['objectif'] ?? null);
        $input->dateDebut = $this->chaine($corps['dateDebut'] ?? null);
        $input->dateFin = $this->chaine($corps['dateFin'] ?? null);

        $erreurs = $this->erreursParChamp($validator->validate($input));
        $dateDebut = $this->dateOuNull($input->dateDebut, 'dateDebut', $erreurs);
        $dateFin = $this->dateOuNull($input->dateFin, 'dateFin', $erreurs);

        if (null !== $dateDebut && null !== $dateFin && $dateDebut > $dateFin) {
            $erreurs['dateFin'][] = 'La date de fin doit être postérieure ou égale à la date de début.';
        }

        if ([] !== $erreurs) {
            return $this->jsonValidation($erreurs);
        }

        $sprint = $sprintService->creer(
            $projet,
            $this->texteOuNull($input->nom),
            $this->texteOuNull($input->objectif),
            $dateDebut,
            $dateFin,
        );

        // Sprint neuf : pas encore de tâches dans sa progression.
        return $this->jsonOk($this->sprintJson($sprint, 0, 0, 0), Response::HTTP_CREATED);
    }

    #[Route('/api/sprints/{id}', name: 'api_sprint_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function modifier(
        Request $request,
        int $id,
        SprintRepository $sprintRepository,
        ProjetService $projetService,
        SprintService $sprintService,
        ValidatorInterface $validator,
    ): Response {
        $user = $this->requireUtilisateur();
        $sprint = $sprintRepository->find($id);

        if (null === $sprint) {
            return $this->jsonErreur('Sprint introuvable.', Response::HTTP_NOT_FOUND);
        }

        $projet = $this->gardeEcritureProjet($sprint->getProjet(), $projetService, $user);

        if ($projet instanceof Response) {
            return $projet;
        }

        $corps = $this->corpsJson($request);

        if (null === $corps) {
            return $this->jsonErreur('Le corps de la requête doit être un JSON valide.', Response::HTTP_BAD_REQUEST);
        }

        $input = new SprintInput();
        $input->nom = $this->chaine($corps['nom'] ?? null);
        $input->objectif = $this->chaine($corps['objectif'] ?? null);
        $input->dateDebut = $this->chaine($corps['dateDebut'] ?? null);
        $input->dateFin = $this->chaine($corps['dateFin'] ?? null);

        $erreurs = $this->erreursParChamp($validator->validate($input));
        $dateDebut = $this->dateOuNull($input->dateDebut, 'dateDebut', $erreurs);
        $dateFin = $this->dateOuNull($input->dateFin, 'dateFin', $erreurs);

        if (null !== $dateDebut && null !== $dateFin && $dateDebut > $dateFin) {
            $erreurs['dateFin'][] = 'La date de fin doit être postérieure ou égale à la date de début.';
        }

        if ([] !== $erreurs) {
            return $this->jsonValidation($erreurs);
        }

        $sprintService->modifier($sprint, $this->texteOuNull($input->nom), $this->texteOuNull($input->objectif), $dateDebut, $dateFin);

        $progression = $this->progressionSprint($sprintRepository, $projet->getId(), $sprint->getId());

        return $this->jsonOk($this->sprintJson($sprint, $progression['terminees'], $progression['enCours'], $progression['aFaire']));
    }

    #[Route('/api/sprints/{id}', name: 'api_sprint_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function supprimer(
        int $id,
        SprintRepository $sprintRepository,
        ProjetService $projetService,
        SprintService $sprintService,
    ): Response {
        $user = $this->requireUtilisateur();
        $sprint = $sprintRepository->find($id);

        if (null === $sprint) {
            return $this->jsonErreur('Sprint introuvable.', Response::HTTP_NOT_FOUND);
        }

        $projet = $this->gardeEcritureProjet($sprint->getProjet(), $projetService, $user);

        if ($projet instanceof Response) {
            return $projet;
        }

        // Les tâches sont conservées (FK SET NULL), orphelines dans leur colonne: comptées dans la réponse (service partagé).
        $orphelines = $sprintService->supprimer($sprint);

        return $this->jsonOk(['orphelines' => $orphelines]);
    }

    /**
     * Garde d'écriture sprint : chef_projet du projet ou admin global,
     * projet archivé introuvable (garde identique au board web).
     */
    private function gardeEcritureProjet(
        ?Projet $projet,
        ProjetService $projetService,
        Utilisateur $user,
    ): Projet|Response {
        if (null === $projet) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        if (!$projetService->peutGerer($projet, $user)) {
            return $this->jsonErreur('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        return $projet;
    }

    /**
     * Progression du sprint dans le projet (mêmes compteurs que le board).
     *
     * @return array{terminees: int, enCours: int, aFaire: int}
     */
    private function progressionSprint(SprintRepository $sprintRepository, int $projetId, int $sprintId): array
    {
        foreach ($sprintRepository->findProjet($projetId, Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS) as $ligne) {
            if ($ligne['sprint']->getId() === $sprintId) {
                return ['terminees' => $ligne['terminees'], 'enCours' => $ligne['enCours'], 'aFaire' => $ligne['aFaire']];
            }
        }

        return ['terminees' => 0, 'enCours' => 0, 'aFaire' => 0];
    }

    /**
     * Sérialisation JSON du sprint, noms de champs de l'entité + progression.
     *
     * @return array<string, mixed>
     */
    private function sprintJson(Sprint $sprint, int $terminees, int $enCours, int $aFaire): array
    {
        return [
            'id' => $sprint->getId(),
            'nom' => $sprint->getNom(),
            'objectif' => $sprint->getObjectif(),
            'dateDebut' => $sprint->getDateDebut()->format('Y-m-d'),
            'dateFin' => $sprint->getDateFin()->format('Y-m-d'),
            'ordre' => $sprint->getOrdre(),
            'progression' => [
                'terminees' => $terminees,
                'enCours' => $enCours,
                'aFaire' => $aFaire,
            ],
        ];
    }
}
