<?php

namespace App\Controller\Api;

use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Service\ProjetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Validator\ConstraintViolationListInterface;

/**
 * Aides communes des controllers API : lecture du corps JSON, formes des
 * réponses d'erreur (400, 403, 404, 422 par champ) et garde d'accès projet.
 * Aucune règle métier ici : les gardes passent par les services G1/G2.
 */
abstract class ApiBaseController extends AbstractController
{
    protected function requireUtilisateur(): Utilisateur
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            // Jamais atteint en pratique : access_control exige une session.
            throw new AccessDeniedException('Utilisateur absent.');
        }

        return $user;
    }

    protected function estAdmin(Utilisateur $user): bool
    {
        return in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true);
    }

    /**
     * Corps JSON d'objet de la requête, ou null si absent, illisible, ou pas
     * un objet (le caller répond 400).
     *
     * @return array<string, mixed>|null
     */
    protected function corpsJson(Request $request): ?array
    {
        $contenu = trim((string) $request->getContent());

        if ('' === $contenu) {
            return null;
        }

        $corps = json_decode($contenu, true);

        // json_decode renvoie des scalaires pour "123" / "chaine" ; un corps
        // tableau JSON (qui commence par "[") est refusé, un objet vide "{}"
        // est attendu et passe vers la 422 par champ (pas un 400).
        if (!is_array($corps) || str_starts_with($contenu, '[')) {
            return null;
        }

        return $corps;
    }

    protected function jsonOk(mixed $donnees, int $statut = Response::HTTP_OK): JsonResponse
    {
        return (new JsonResponse($donnees, $statut))->setEncodingOptions(JSON_UNESCAPED_UNICODE);
    }

    protected function jsonErreur(string $erreur, int $statut): JsonResponse
    {
        return $this->jsonOk(['erreur' => $erreur], $statut);
    }

    /**
     * @param array<string, list<string>> $erreurs
     */
    protected function jsonValidation(array $erreurs): JsonResponse
    {
        return $this->jsonOk(['erreurs' => $erreurs], Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /**
     * Violations du Validator indexées par champ (le détail par champ du 422).
     *
     * @return array<string, list<string>>
     */
    protected function erreursParChamp(ConstraintViolationListInterface $violations): array
    {
        $erreurs = [];
        foreach ($violations as $violation) {
            $champ = $violation->getPropertyPath();
            $erreurs['' === $champ ? 'corps' : $champ][] = $violation->getMessage();
        }

        return $erreurs;
    }

    /**
     * Valeur du corps en chaîne (null si absente) ; une valeur non scalaire
     * devient une chaîne vide, refusée par les contraintes du champ.
     */
    protected function chaine(mixed $valeur): ?string
    {
        if (null === $valeur) {
            return null;
        }

        return is_scalar($valeur) ? (string) $valeur : '';
    }

    /**
     * Vide (ou espaces) vers null : les colonnes texte de la BDD sont NULL,
     * jamais de chaîne vide.
     */
    protected function texteOuNull(?string $valeur): ?string
    {
        if (null === $valeur) {
            return null;
        }

        $texte = trim($valeur);

        return '' === $texte ? null : $texte;
    }

    /**
     * Identifiant positif dans le corps, ou null si absent ; une valeur
     * invalide ajoute un message sur le champ.
     *
     * @param array<string, mixed> $corps
     * @param array<string, list<string>> $erreurs
     */
    protected function idCorps(array $corps, string $champ, string $message, array &$erreurs): ?int
    {
        $valeur = $corps[$champ] ?? null;

        if (null === $valeur) {
            return null;
        }

        // is_bool d'abord : true passe is_scalar + ctype_digit("1") et
        // serait écrit comme l'identifiant 1.
        if (is_bool($valeur) || !is_scalar($valeur) || !ctype_digit((string) $valeur) || (int) $valeur < 1) {
            $erreurs[$champ][] = $message;

            return null;
        }

        return (int) $valeur;
    }

    /**
     * Paramètre de requête projetId numérique, ou null si absent ou invalide.
     */
    protected function projetIdRequete(Request $request): ?int
    {
        $valeur = $request->query->get('projetId');

        if (null === $valeur || !ctype_digit((string) $valeur) || (int) $valeur < 1) {
            return null;
        }

        return (int) $valeur;
    }

    /**
     * "AAAA-MM-JJ" ou "AAAA-MM-JJ HH:MM[:SS]" en DateTimeImmutable, ou null ;
     * une valeur incohérente ajoute un message sur le champ (le format lui
     * même est déjà contrôlé par les contraintes du DTO).
     *
     * @param array<string, list<string>> $erreurs
     */
    protected function dateOuNull(?string $valeur, string $champ, array &$erreurs): ?\DateTimeImmutable
    {
        if (null === $valeur) {
            return null;
        }

        $normale = str_replace('T', ' ', trim($valeur));
        $format = 10 === strlen($normale)
            ? 'Y-m-d'
            : (16 === strlen($normale) ? 'Y-m-d H:i' : 'Y-m-d H:i:s');

        $date = \DateTimeImmutable::createFromFormat($format, $normale);

        // Aller-retour : createFromFormat déborde au lieu d'erreur pour
        // "2026-02-30" (28/29 jours), le format renvoyé révèle la fraude ;
        // l'année < 1000 est hors borne DATE de MariaDB (min 1000-01-01).
        if (false === $date || $date->format($format) !== $normale || (int) $date->format('Y') < 1000) {
            $erreurs[$champ][] = 'Date invalide.';

            return null;
        }

        return $date;
    }

    /**
     * Garde d'accès commune d'une requête par projet : projet inconnu (404),
     * non-membre non-admin (403), projet archivé (404), sinon le projet.
     */
    protected function gardeProjet(?Projet $projet, ProjetService $projetService, Utilisateur $user): Projet|Response
    {
        if (null === $projet) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        if (!$projetService->peutVoir($projet, $user)) {
            return $this->jsonErreur('Action non autorisée.', Response::HTTP_FORBIDDEN);
        }

        if ($projet->isArchive()) {
            return $this->jsonErreur('Projet introuvable.', Response::HTTP_NOT_FOUND);
        }

        return $projet;
    }
}
