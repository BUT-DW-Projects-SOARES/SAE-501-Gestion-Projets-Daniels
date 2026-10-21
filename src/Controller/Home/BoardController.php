<?php

namespace App\Controller\Home;

use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Service\Board\BoardSoumission;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Form;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Base commune des contrôleurs de board (kanban, sprints, roadmap) :
 * helpers partagés du déplacement DnD, de la détection du jeton invalide,
 * du re-rendu d'erreur (422/403) et de la réponse de soumission.
 */
abstract class BoardController extends AbstractController
{
    /**
     * Messages d'erreur racine du jeton invalide (listener CSRF de Symfony):
     * fr (locale de l'app) et en (message défaut si le catalogue manque).
     * Fragile: un changement de message Symfony ou un ajout de locale
     * impose de mettre à jour cette constante.
     */
    protected const JETONS_INVALIDES = [
        'Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.',
        'The CSRF token is invalid. Please try to resubmit the form.',
    ];

    /**
     * Réponse du déplacement: JSON sur le fetch (message non échappé pour le toast),
     * PRG + flash danger sur formulaire classique (jamais de refus silencieux).
     */
    protected function jsonDeplacement(string $message, int $statut, ?Request $request = null, ?string $route = null, array $paramsRoute = []): Response
    {
        if (null !== $request && null !== $route && $this->estModeFormulaire($request)) {
            $this->addFlash('danger', $message);

            return $this->redirectToRoute($route, $paramsRoute);
        }

        return (new JsonResponse(['message' => $message], $statut))
            ->setEncodingOptions(JSON_UNESCAPED_UNICODE);
    }

    /**
     * Vrai si l'erreur racine vient du jeton (falsifié ou périmé) : le
     * toast affiche "Requête invalide." plutôt qu'un détail de champ.
     */
    protected function estJetonInvalide(Form $form): bool
    {
        foreach ($form->getErrors(false) as $erreur) {
            if (in_array($erreur->getMessage(), self::JETONS_INVALIDES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Toast d'erreur si l'échec vient du jeton : match sur le message
     * d'erreur racine, les autres erreurs racine ne déclenchent pas le toast.
     */
    protected function flashJetonInvalide(Form $form): void
    {
        if ($this->estJetonInvalide($form)) {
            $this->addFlash('danger', 'Requête invalide.');
        }
    }

    /**
     * Le drag-and-drop passe par fetch (Sec-Fetch-Mode: cors); un formulaire
     * classique (Sec-Fetch-Mode: navigate) est répondu en PRG + flash.
     */
    protected function estModeFormulaire(Request $request): bool
    {
        return 'navigate' === $request->headers->get('Sec-Fetch-Mode');
    }

    /**
     * Re-rendu de la page board courante (erreurs en 422, refus en 403) :
     * le flash porte le message, la modale ouverte est conservée en 422.
     *
     * @param array<string, mixed> $vars
     */
    protected function reRenduTemplate(string $template, array $vars, int $statut, ?string $modaleOuverte): Response
    {
        $vars['modalOuverte'] = $modaleOuverte;
        $reponse = $this->render($template, $vars);
        $reponse->setStatusCode($statut);

        return $reponse;
    }

    /**
     * Réponse d'une soumission de board (le service renvoie le résultat,
     * le contrôleur porte la réponse) : flashes, toast si jeton falsifié,
     * PRG (succès/ancien), re-rendu 403 (refus), re-rendu 422 (erreurs),
     * rendu final.
     *
     * @param array<string, mixed> $vars
     * @param array<string, mixed> $paramsRoute
     */
    protected function reponseSoumission(BoardSoumission $soumission, string $template, array $vars, string $route, array $paramsRoute): Response
    {
        foreach ($soumission->flashes as [$type, $message]) {
            $this->addFlash($type, $message);
        }

        // Re-rendu des erreurs: le toast "Requête invalide." n'apparaît que
        // si l'échec vient du jeton falsifié.
        if ($soumission->jetonControle) {
            $this->flashJetonInvalide($soumission->formErreur);
        }

        return match ($soumission->type) {
            BoardSoumission::ANCIEN, BoardSoumission::SUCCES => $this->redirectToRoute($route, $paramsRoute),
            BoardSoumission::REFUS => $this->reRenduTemplate($template, $vars, Response::HTTP_FORBIDDEN, null),
            BoardSoumission::ERREURS => $this->reRenduTemplate($template, $vars, Response::HTTP_UNPROCESSABLE_ENTITY, $soumission->modaleOuverte),
            BoardSoumission::AUCUNE => $this->render($template, $vars),
        };
    }

    /**
     * Premier projet actif du compte (admin : id minimal) : la même règle
     * que le dashboard par défaut.
     */
    protected function premierProjetActif(ProjetRepository $projetRepository, Utilisateur $user): ?Projet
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

    protected function requireUtilisateur(): Utilisateur
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
