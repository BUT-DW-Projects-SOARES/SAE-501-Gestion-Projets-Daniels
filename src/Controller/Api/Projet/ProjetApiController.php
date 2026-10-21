<?php

namespace App\Controller\Api\Projet;

use App\Api\ProjetInput;
use App\Controller\Api\ApiBaseController;
use App\Entity\Colonne;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Service\Projet\ProjetService;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * API JSON des projets (/api/projets) : mêmes services et gardes que la
 * page web, réponses JSON (200, 201, 403, 404, 422 par champ).
 */
final class ProjetApiController extends ApiBaseController
{
    #[Route('/api/projets', name: 'api_projets', methods: ['GET'])]
    public function liste(ProjetRepository $projetRepository): Response
    {
        $user = $this->requireUtilisateur();

        // Visibilité totale de l'admin, sinon ses projets (créateur ou membre),
        // actifs et archives (le champ "archive" les distingue, mêmes filtres que la liste web).
        $projets = $this->estAdmin($user)
            ? $projetRepository->findBy([], ['dateCreation' => 'DESC', 'id' => 'DESC'])
            : array_merge(
                $projetRepository->findUtilisateur($user->getId(), false),
                $projetRepository->findUtilisateur($user->getId(), true),
            );

        return $this->jsonOk(array_map(
            fn (Projet $projet): array => $this->projetJson($projet, false),
            $projets,
        ));
    }

    #[Route('/api/projets', name: 'api_projet_create', methods: ['POST'])]
    public function creer(
        Request $request,
        ProjetService $projetService,
        MembreProjetRepository $membreProjetRepository,
        ColonneRepository $colonneRepository,
        ValidatorInterface $validator,
    ): Response {
        $user = $this->requireUtilisateur();
        $corps = $this->corpsJson($request);

        if (null === $corps) {
            return $this->jsonErreur('Le corps de la requête doit être un JSON valide.', Response::HTTP_BAD_REQUEST);
        }

        $input = new ProjetInput();
        $input->nom = $this->chaine($corps['nom'] ?? null);
        $input->description = $this->chaine($corps['description'] ?? null);
        $input->couleur = $this->chaine($corps['couleur'] ?? null);
        $input->dateDebut = $this->chaine($corps['dateDebut'] ?? null);
        $input->dateFinPrevue = $this->chaine($corps['dateFinPrevue'] ?? null);

        $erreurs = $this->erreursParChamp($validator->validate($input));
        $dateDebut = $this->dateOuNull($input->dateDebut, 'dateDebut', $erreurs);
        $dateFinPrevue = $this->dateOuNull($input->dateFinPrevue, 'dateFinPrevue', $erreurs);

        // Contrôle inter-champs (une contrainte ne voit qu'un seul champ).
        if (null !== $dateDebut && null !== $dateFinPrevue && $dateDebut > $dateFinPrevue) {
            $erreurs['dateFinPrevue'][] = 'La date de fin prévue doit être postérieure à la date de début.';
        }

        if ([] !== $erreurs) {
            return $this->jsonValidation($erreurs);
        }

        // Le créateur devient chef_projet (service partagé avec le web: projet + ligne membre + 3 colonnes par défaut, 1 flush).
        $projet = $projetService->creer(
            $user,
            $this->texteOuNull($input->nom),
            $this->texteOuNull($input->description),
            $this->texteOuNull($input->couleur),
            $dateDebut,
            $dateFinPrevue,
        );

        return $this->jsonOk(
            $this->projetJson($projet, true, $membreProjetRepository, $colonneRepository),
            Response::HTTP_CREATED,
        );
    }

    #[Route('/api/projets/{id}', name: 'api_projet_detail', methods: ['GET'], requirements: ['id' => '\d+'])]
    public function detail(
        int $id,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        MembreProjetRepository $membreProjetRepository,
        ColonneRepository $colonneRepository,
    ): Response {
        $projet = $this->gardeProjet($projetRepository->find($id), $projetService, $this->requireUtilisateur());

        if ($projet instanceof Response) {
            return $projet;
        }

        return $this->jsonOk($this->projetJson($projet, true, $membreProjetRepository, $colonneRepository));
    }

    #[Route('/api/projets/{id}', name: 'api_projet_update', methods: ['PUT'], requirements: ['id' => '\d+'])]
    public function modifier(
        Request $request,
        int $id,
        ProjetRepository $projetRepository,
        ProjetService $projetService,
        MembreProjetRepository $membreProjetRepository,
        ColonneRepository $colonneRepository,
        ValidatorInterface $validator,
    ): Response {
        $projet = $this->gardeEcriture($id, $projetRepository, $projetService);

        if ($projet instanceof Response) {
            return $projet;
        }

        $corps = $this->corpsJson($request);

        if (null === $corps) {
            return $this->jsonErreur('Le corps de la requête doit être un JSON valide.', Response::HTTP_BAD_REQUEST);
        }

        $input = new ProjetInput();
        $input->nom = $this->chaine($corps['nom'] ?? null);
        $input->description = $this->chaine($corps['description'] ?? null);
        $input->couleur = $this->chaine($corps['couleur'] ?? null);
        $input->dateDebut = $this->chaine($corps['dateDebut'] ?? null);
        $input->dateFinPrevue = $this->chaine($corps['dateFinPrevue'] ?? null);

        $erreurs = $this->erreursParChamp($validator->validate($input));
        $dateDebut = $this->dateOuNull($input->dateDebut, 'dateDebut', $erreurs);
        $dateFinPrevue = $this->dateOuNull($input->dateFinPrevue, 'dateFinPrevue', $erreurs);

        if (null !== $dateDebut && null !== $dateFinPrevue && $dateDebut > $dateFinPrevue) {
            $erreurs['dateFinPrevue'][] = 'La date de fin prévue doit être postérieure à la date de début.';
        }

        if ([] !== $erreurs) {
            return $this->jsonValidation($erreurs);
        }

        $projetService->modifier(
            $projet,
            $this->texteOuNull($input->nom),
            $this->texteOuNull($input->description),
            $this->texteOuNull($input->couleur),
            $dateDebut,
            $dateFinPrevue,
        );

        return $this->jsonOk($this->projetJson($projet, true, $membreProjetRepository, $colonneRepository));
    }

    #[Route('/api/projets/{id}', name: 'api_projet_delete', methods: ['DELETE'], requirements: ['id' => '\d+'])]
    public function supprimer(int $id, ProjetRepository $projetRepository, ProjetService $projetService): Response
    {
        $projet = $this->gardeEcriture($id, $projetRepository, $projetService);

        if ($projet instanceof Response) {
            return $projet;
        }

        // Cascades identiques au web (service AdminProjectService partagé).
        $tachesSupprimees = $projetService->supprimer($projet);

        return $this->jsonOk(['supprimees' => ['taches' => $tachesSupprimees]]);
    }

    /**
     * Garde d'écriture projet (PUT/DELETE) : chef_projet ou admin global,
     * refus (404 inconnu, 403 non-chef) avant toute validation du corps.
     */
    private function gardeEcriture(int $id, ProjetRepository $projetRepository, ProjetService $projetService): Projet|Response
    {
        $projet = $projetRepository->find($id);

        if (null === $projet) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        if (!$projetService->peutGerer($projet, $this->requireUtilisateur())) {
            return $this->jsonErreur('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        return $projet;
    }

    /**
     * Sérialisation JSON du projet, noms de champs des entités. En mode
     * détail : membres (rôles inclus) et colonnes ordonnées du kanban.
     *
     * @return array<string, mixed>
     */
    private function projetJson(
        Projet $projet,
        bool $detail,
        ?MembreProjetRepository $membreProjetRepository = null,
        ?ColonneRepository $colonneRepository = null,
    ): array {
        $createur = $projet->getCreateur();

        $json = [
            'id' => $projet->getId(),
            'nom' => $projet->getNom(),
            'description' => $projet->getDescription(),
            'couleur' => $projet->getCouleur(),
            'dateDebut' => null !== $projet->getDateDebut() ? $projet->getDateDebut()->format('Y-m-d') : null,
            'dateFinPrevue' => null !== $projet->getDateFinPrevue() ? $projet->getDateFinPrevue()->format('Y-m-d') : null,
            'archive' => $projet->isArchive(),
            'createur' => [
                'id' => $createur->getId(),
                'prenom' => $createur->getPrenom(),
                'nom' => $createur->getNom(),
            ],
        ];

        if (!$detail) {
            return $json;
        }

        $membres = [];
        foreach ($membreProjetRepository?->findProjet($projet->getId()) ?? [] as $membre) {
            $membres[] = [
                'id' => $membre->getUtilisateur()->getId(),
                'prenom' => $membre->getUtilisateur()->getPrenom(),
                'nom' => $membre->getUtilisateur()->getNom(),
                'role' => $membre->getRole(),
            ];
        }

        $colonnes = [];
        foreach ($colonneRepository?->findProjet($projet->getId()) ?? [] as $colonne) {
            $colonnes[] = [
                'id' => $colonne->getId(),
                'nom' => $colonne->getNom(),
                'type' => $colonne->getType(),
                'ordre' => $colonne->getOrdre(),
                'couleur' => $colonne->getCouleur(),
                'icone' => $colonne->getIcone(),
            ];
        }

        $json['membres'] = $membres;
        $json['colonnes'] = $colonnes;

        return $json;
    }
}
