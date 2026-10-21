<?php

namespace App\Controller\Home;

use App\Entity\Colonne;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ColonneRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\SprintRepository;
use App\Repository\TacheRepository;
use App\Service\Board\BoardSoumission;
use App\Service\Tache\TacheService;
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
     * Les repositories de la recherche ne passent pas par le service locator
     * du contrôleur (restreint à une poignée de services).
     */
    public function __construct(
        private readonly TacheRepository $tacheRepository,
        private readonly MembreProjetRepository $membreProjetRepository,
        private readonly ColonneRepository $colonneRepository,
        private readonly SprintRepository $sprintRepository,
    ) {
    }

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
     * Libellés des statuts de tâche: le type de colonne est la source de
     * vérité (jamais le nom de la colonne), comme les compteurs.
     */
    protected const STATUTS = [
        Colonne::TYPE_A_FAIRE => 'À faire',
        Colonne::TYPE_EN_COURS => 'En cours',
        Colonne::TYPE_FIN => 'Terminée',
        Colonne::TYPE_LIBRE => 'Sans type',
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
     * Variables de la recherche de tâches (loupe kanban et sprints, lecture
     * seule): les choix du formulaire (membres, colonnes, sprints) sont
     * toujours chargés pour un projet, le paramètre "recherche" conditionne
     * l'ouverture, les critères, les tâches filtrées et les ids qui
     * surbrillent les cartes du board. La garde d'accès est celle du board
     * (403/404 avant d'ici).
     *
     * @return array<string, mixed>
     */
    protected function varsRecherche(Request $request, ?Projet $projet): array
    {
        $vues = [
            'active' => false,
            'taches' => [],
            'ids' => [],
            'membres' => [],
            'colonnes' => [],
            'sprints' => [],
            'priorites' => TacheService::PRIORITES,
            'statuts' => self::STATUTS,
            'filtres' => [
                'q' => '',
                'responsable' => '',
                'priorite' => '',
                'statut' => '',
                'colonne' => '',
                'sprint' => '',
                'echeanceDu' => null,
                'echeanceAu' => null,
                'enRetard' => false,
            ],
        ];

        if (null === $projet) {
            return $vues;
        }

        // Les choix sont chargés hors paramètre recherche: le formulaire est
        // utilisable au premier clic sur la loupe.
        $vues['membres'] = $this->membreProjetRepository->findProjet($projet->getId());
        $vues['colonnes'] = $this->colonneRepository->findProjet($projet->getId());

        // Même chargement que le dashboard: rows {sprint, compteurs} du board.
        $lignes = $this->sprintRepository->findProjet($projet->getId(), Colonne::TYPE_FIN, Colonne::TYPE_EN_COURS);
        $sprints = [];
        foreach ($lignes as $ligne) {
            $sprints[] = $ligne['sprint'];
        }
        $vues['sprints'] = $sprints;

        if (!$request->query->has('recherche')) {
            return $vues;
        }

        $vues['active'] = true;
        $vues['filtres'] = $this->filtresRecherche($request);
        $vues['taches'] = $this->tacheRepository->findFiltreesProjet($projet->getId(), $vues['filtres']);

        // Ids des correspondances: surbrillance visuelle des cartes du board.
        $ids = [];
        foreach ($vues['taches'] as $tacheFiltreee) {
            $ids[] = $tacheFiltreee->getId();
        }
        $vues['ids'] = $ids;

        return $vues;
    }

    /**
     * Critères du formulaire de recherche: une valeur absente ou vide
     * n'applique rien, une date invalide est ignorée, "sans" cherche NULL.
     */
    private function filtresRecherche(Request $request): array
    {
        $query = $request->query;

        return [
            'q' => $this->critereMotCle($query->get('q')),
            'responsable' => $this->critereEntierOuSans($query->get('responsable')),
            'priorite' => $this->critereListe($query->get('priorite'), array_values(TacheService::PRIORITES)),
            'statut' => $this->critereListe($query->get('statut'), array_keys(self::STATUTS)),
            'colonne' => $this->critereEntier($query->get('colonne')),
            'sprint' => $this->critereEntierOuSans($query->get('sprint')),
            'echeanceDu' => $this->critereDateJour($query->get('echeanceDu'), false),
            'echeanceAu' => $this->critereDateJour($query->get('echeanceAu'), true),
            'enRetard' => $this->critereCase($query->get('enRetard')),
        ];
    }

    private function critereMotCle(mixed $valeur): string
    {
        return is_string($valeur) ? trim($valeur) : '';
    }

    private function critereEntier(mixed $valeur): string
    {
        return is_string($valeur) && ctype_digit($valeur) ? $valeur : '';
    }

    private function critereEntierOuSans(mixed $valeur): string
    {
        if ('sans' === $valeur) {
            return 'sans';
        }

        return $this->critereEntier($valeur);
    }

    private function critereListe(mixed $valeur, array $liste): string
    {
        return is_string($valeur) && in_array($valeur, $liste, true) ? $valeur : '';
    }

    private function critereCase(mixed $valeur): bool
    {
        return is_string($valeur) && in_array($valeur, ['1', 'on', 'true'], true);
    }

    /**
     * Date du champ (format Y-m-d strict, precedent du "du" de la roadmap):
     * "du" au début du jour, "au" à la fin (bornes incluses), valeur
     * invalide ignorée (critère non appliqué).
     */
    private function critereDateJour(mixed $valeur, bool $finDeJour): ?\DateTimeImmutable
    {
        if (!is_string($valeur) || '' === trim($valeur)) {
            return null;
        }

        $jour = trim($valeur);
        $candidat = \DateTimeImmutable::createFromFormat('!Y-m-d', $jour);
        $erreurs = \DateTimeImmutable::getLastErrors();

        if (false === $candidat || (false !== $erreurs && (0 !== $erreurs['warning_count'] || 0 !== $erreurs['error_count'])) || $candidat->format('Y-m-d') !== $jour) {
            return null;
        }

        return $finDeJour ? $candidat->setTime(23, 59, 59) : $candidat;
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
