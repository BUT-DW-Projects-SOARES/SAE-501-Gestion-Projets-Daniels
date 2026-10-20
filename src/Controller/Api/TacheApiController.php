<?php

namespace App\Controller\Api;

use App\Api\TacheInput;
use App\Api\TacheModifierInput;
use App\Entity\Colonne;
use App\Entity\Sprint;
use App\Entity\Tache;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Repository\UtilisateurRepository;
use App\Service\ProjetService;
use App\Service\TacheService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * API JSON des tâches d'un projet (/api/taches) : création ouverte aux
 * membres du projet ou à l'admin, édition gardée par tâche (chef, admin ou
 * responsable), suppression par le créateur (règle G2), mêmes services que
 * le kanban et le board du projet.
 */
final class TacheApiController extends ApiBaseController
{
    #[Route('/api/taches', name: 'api_taches', methods: ['GET'])]
    public function liste(
        Request $request,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        TacheRepository $tacheRepository,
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

        $json = array_map(
            fn (Tache $tache): array => $this->tacheJson($tache),
            $tacheRepository->findProjet($projet->getId()),
        );

        return $this->jsonOk($json);
    }

    #[Route('/api/taches', name: 'api_tache_create', methods: ['POST'])]
    public function creer(
        Request $request,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        TacheService $tacheService,
        SprintRepository $sprintRepository,
        ColonneRepository $colonneRepository,
        UtilisateurRepository $utilisateurRepository,
        ValidatorInterface $validator,
    ): Response {
        $user = $this->requireUtilisateur();
        $corps = $this->corpsJson($request);

        if (null === $corps) {
            return $this->jsonErreur('Le corps de la requête doit être un JSON valide.', Response::HTTP_BAD_REQUEST);
        }

        // Garde d'accès avant validation : création ouverte aux membres du
        // projet (tout rôle) et à l'admin, refus (403) sinon.
        if (!isset($corps['projetId'])) {
            return $this->jsonValidation(['projetId' => ["Saisissez l'identifiant du projet."]]);
        }

        $erreurs = [];
        $projetId = $this->idCorps($corps, 'projetId', "Saisissez l'identifiant du projet.", $erreurs);

        if (null === $projetId) {
            return $this->jsonValidation($erreurs);
        }

        $projet = $this->gardeProjet($projetRepository->find($projetId), $projetService, $user);

        if ($projet instanceof Response) {
            return $projet;
        }

        $input = new TacheInput();
        $input->titre = $this->chaine($corps['titre'] ?? null);
        $input->description = $this->chaine($corps['description'] ?? null);
        $input->priorite = $this->chaine($corps['priorite'] ?? null);
        $input->dateEcheance = $this->chaine($corps['dateEcheance'] ?? null);

        $erreurs = $this->erreursParChamp($validator->validate($input));
        $dateEcheance = $this->dateOuNull($input->dateEcheance, 'dateEcheance', $erreurs);
        $responsable = $this->responsableCorps($corps, $projet->getId(), $projetRepository, $utilisateurRepository, $erreurs);
        $sprint = $this->sprintCorps($corps, $projet->getId(), $sprintRepository, $erreurs);
        $colonne = $this->colonneCorps($corps, $projet->getId(), $colonneRepository, $erreurs);

        if (null === $colonne || [] !== $erreurs) {
            return $this->jsonValidation($erreurs);
        }

        // Priorité absente : défaut "normale" (règle G2).
        $tache = $tacheService->creer(
            $user,
            $this->texteOuNull($input->titre),
            $this->texteOuNull($input->description),
            null !== $input->priorite ? $input->priorite : 'normale',
            $dateEcheance,
            $responsable,
            $colonne,
            $sprint,
        );

        // ordre = fin de colonne (règle G2, service partagé avec le kanban).
        return $this->jsonOk($this->tacheJson($tache), Response::HTTP_CREATED);
    }

    #[Route('/api/taches/{id}', name: 'api_tache_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function modifier(
        Request $request,
        int $id,
        TacheRepository $tacheRepository,
        TacheService $tacheService,
        ProjetRepository $projetRepository,
        SprintRepository $sprintRepository,
        ColonneRepository $colonneRepository,
        UtilisateurRepository $utilisateurRepository,
        ValidatorInterface $validator,
    ): Response {
        $user = $this->requireUtilisateur();
        $tache = $tacheRepository->find($id);

        if (null === $tache) {
            return $this->jsonErreur('Tâche introuvable.', Response::HTTP_NOT_FOUND);
        }

        // Édition : chef_projet, admin global ou responsable de la tâche
        // (garde avant validation, comme le board web).
        if (!$tacheService->peutModifier($tache, $user)) {
            return $this->jsonErreur('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        $projet = $tache->getColonne()->getProjet();

        if ($projet->isArchive()) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        $corps = $this->corpsJson($request);

        if (null === $corps) {
            return $this->jsonErreur('Le corps de la requête doit être un JSON valide.', Response::HTTP_BAD_REQUEST);
        }

        // Mise à jour partielle : un champ absent du corps conserve sa
        // valeur courante, "null" l'efface, le reste est validé.
        $titre = $tache->getTitre();
        $description = $tache->getDescription();
        $priorite = $tache->getPriorite();
        $dateEcheance = $tache->getDateEcheance();
        $responsable = $tache->getResponsable();
        $sprint = $tache->getSprint();
        $colonne = $tache->getColonne();

        $erreurs = [];

        if (array_key_exists('titre', $corps) && null === ($titre = $this->texteOuNull($this->chaine($corps['titre'])))) {
            $erreurs['titre'][] = 'Saisissez le titre de la tâche.';
        }

        if (array_key_exists('description', $corps)) {
            $description = $this->texteOuNull($this->chaine($corps['description']));
        }

        $input = new TacheModifierInput();
        $input->titre = array_key_exists('titre', $corps) ? $this->chaine($corps['titre']) : null;
        $input->priorite = array_key_exists('priorite', $corps) ? $this->chaine($corps['priorite']) : null;
        $input->dateEcheance = array_key_exists('dateEcheance', $corps) ? $this->chaine($corps['dateEcheance']) : null;

        $erreurs = array_merge($erreurs, $this->erreursParChamp($validator->validate($input)));

        if (null !== $input->priorite) {
            $priorite = $input->priorite;
        }

        if (array_key_exists('dateEcheance', $corps)) {
            $dateEcheance = $this->dateOuNull($input->dateEcheance, 'dateEcheance', $erreurs);
        }

        if (array_key_exists('responsableId', $corps)) {
            $responsable = $this->responsableCorps($corps, $projet->getId(), $projetRepository, $utilisateurRepository, $erreurs);
        }

        if (array_key_exists('sprintId', $corps)) {
            $sprint = $this->sprintCorps($corps, $projet->getId(), $sprintRepository, $erreurs);
        }

        if (array_key_exists('colonneId', $corps)) {
            $colonne = $this->colonneCorps($corps, $projet->getId(), $colonneRepository, $erreurs, defaut: false);
        }

        if ([] !== $erreurs) {
            return $this->jsonValidation($erreurs);
        }

        // Un changement de colonne sans position : fin de colonne cible
        // (service partagé, même règle que le kanban).
        $tacheService->modifier(
            $tache,
            $titre,
            $description,
            $priorite,
            $dateEcheance,
            $responsable,
            $sprint,
            $colonne,
        );

        return $this->jsonOk($this->tacheJson($tache));
    }

    #[Route('/api/taches/{id}', name: 'api_tache_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function supprimer(int $id, TacheRepository $tacheRepository, TacheService $tacheService): Response
    {
        $user = $this->requireUtilisateur();
        $tache = $tacheRepository->find($id);

        if (null === $tache) {
            return $this->jsonErreur('Tâche introuvable.', Response::HTTP_NOT_FOUND);
        }

        // Suppression : chef_projet, admin global ou créateur de la tâche
        // (le responsable seul n'y a pas droit, règle G2).
        if (!$tacheService->peutSupprimer($tache, $user)) {
            return $this->jsonErreur('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($tache->getColonne()->getProjet()->isArchive()) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        $tacheService->supprimer($tache);

        return $this->jsonOk(['ok' => true]);
    }

    /**
     * responsableId du corps : utilisateur existant et membre du projet
     * (mêmes choix que le formulaire web, FK restrictive).
     *
     * @param array<string, mixed> $corps
     * @param array<string, list<string>> $erreurs
     */
    private function responsableCorps(
        array $corps,
        int $projetId,
        ProjetRepository $projetRepository,
        UtilisateurRepository $utilisateurRepository,
        array &$erreurs,
    ): ?Utilisateur {
        $id = $this->idCorps($corps, 'responsableId', "Saisissez l'identifiant du responsable.", $erreurs);

        if (null === $id) {
            return null;
        }

        $responsable = $utilisateurRepository->find($id);

        if (null === $responsable || null === $projetRepository->findRoleUtilisateur($responsable->getId(), $projetId)) {
            $erreurs['responsableId'][] = 'Le responsable doit être membre du projet.';

            return null;
        }

        return $responsable;
    }

    /**
     * sprintId du corps : sprint existant du projet (affectation comptée
     * dans la progression du sprint, 422 hors projet).
     *
     * @param array<string, mixed> $corps
     * @param array<string, list<string>> $erreurs
     */
    private function sprintCorps(array $corps, int $projetId, SprintRepository $sprintRepository, array &$erreurs): ?Sprint
    {
        $id = $this->idCorps($corps, 'sprintId', "Saisissez l'identifiant du sprint.", $erreurs);

        if (null === $id) {
            return null;
        }

        $sprint = $sprintRepository->find($id);

        if (null === $sprint || $sprint->getProjet()->getId() !== $projetId) {
            $erreurs['sprintId'][] = 'Le sprint doit appartenir au projet.';

            return null;
        }

        return $sprint;
    }

    /**
     * colonneId du corps : colonne existante du projet. Sans colonneId, la
     * première colonne du projet (défaut du board web) ; un projet sans
     * colonne refuse la création.
     *
     * @param array<string, mixed> $corps
     * @param array<string, list<string>> $erreurs
     */
    private function colonneCorps(
        array $corps,
        int $projetId,
        ColonneRepository $colonneRepository,
        array &$erreurs,
        bool $defaut = true,
    ): ?Colonne {
        $id = $this->idCorps($corps, 'colonneId', "Saisissez l'identifiant de la colonne.", $erreurs);

        if (null === $id) {
            if (!$defaut) {
                return null;
            }

            $colonnes = $colonneRepository->findProjet($projetId);

            if ([] === $colonnes) {
                $erreurs['colonneId'][] = 'Sélectionnez une colonne.';

                return null;
            }

            return $colonnes[0];
        }

        $colonne = $colonneRepository->find($id);

        if (null === $colonne || $colonne->getProjet()->getId() !== $projetId) {
            $erreurs['colonneId'][] = 'La colonne doit appartenir au projet.';

            return null;
        }

        return $colonne;
    }

    /**
     * Sérialisation JSON de la tâche, noms de champs de l'entité.
     *
     * @return array<string, mixed>
     */
    private function tacheJson(Tache $tache): array
    {
        $responsable = $tache->getResponsable();
        $colonne = $tache->getColonne();

        return [
            'id' => $tache->getId(),
            'titre' => $tache->getTitre(),
            'description' => $tache->getDescription(),
            'priorite' => $tache->getPriorite(),
            'dateEcheance' => null !== $tache->getDateEcheance() ? $tache->getDateEcheance()->format('Y-m-d H:i:s') : null,
            'ordre' => $tache->getOrdre(),
            'responsableId' => null !== $responsable ? $responsable->getId() : null,
            'colonneId' => $colonne->getId(),
            'sprintId' => null !== $tache->getSprint() ? $tache->getSprint()->getId() : null,
            'createurId' => $tache->getCreateur()->getId(),
            'projetId' => $colonne->getProjet()->getId(),
        ];
    }
}
