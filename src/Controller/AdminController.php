<?php

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use App\Service\AdminUserActionException;
use App\Service\AdminDashboardService;
use App\Service\AdminUserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AdminController extends AbstractController
{
    #[Route('/admin', name: 'app_admin_index')]
    public function index(AdminDashboardService $dashboard): Response
    {
        return $this->render('admin/index.html.twig', [
            'donnees' => $dashboard->getDashboardData(),
        ]);
    }

    /**
     * Gestion des comptes : table de tous les comptes + 3 actions POST par
     * ligne (bloquer/débloquer, supprimer = anonymisation RGPD,
     * réinitialiser = envoi de l'e-mail de réinitialisation).
     *
     * Chaque action est un formulaire POST distinct (token CSRF « submit »,
     * stateless) ; une seule ligne du tableau peut être soumise à la fois.
     * L'action exécutée est déduite de l'identité du formulaire soumis
     * (toggle / supprimer / reinitialiser), jamais d'un champ caché
     * falsifiable : un champ « action » forgé par le client est ignoré.
     * Succès : PRG + flash. Garde du service (action sur soi, dernier
     * admin, compte bloqué, compte déjà anonymisé) : erreur de formulaire
     * affichée sur la page, sans action. La confirmation de la suppression
     * est le clic « Supprimer » dans la modale du template (pas de champ
     * de confirmation).
     */
    #[Route('/admin/users', name: 'app_admin_users')]
    public function users(Request $request, UtilisateurRepository $userRepository, AdminUserService $adminUserService): Response
    {
        $admin = $this->getUser();
        $utilisateurs = $userRepository->findAllTriee();
        $utilisateursParId = [];
        foreach ($utilisateurs as $utilisateur) {
            $utilisateursParId[$utilisateur->getId()] = $utilisateur;
        }

        $factory = $this->container->get('form.factory');
        $forms = [];

        foreach ($utilisateurs as $utilisateur) {
            $id = $utilisateur->getId();

            // Les 3 formulaires tolèrent les champs supplémentaires (option
            // « allow_extra_fields ») : un champ « action » falsifié ou tout
            // autre champ inconnu est ignoré sans invalider le formulaire —
            // l'action exécutée est déduite de l'identité du formulaire
            // soumis, jamais de ses champs.
            $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

            // Un seul formulaire de blocage par compte : l'action (bloquer
            // pour un compte actif, débloquer pour un compte bloqué) est
            // déduite de l'identité du formulaire soumis et de l'état du
            // compte, le bouton s'adapte au statut.
            $forms[$id]['toggle'] = $factory
                ->createNamedBuilder('utilisateur_' . $id . '_toggle', FormType::class, null, $options)
                ->getForm();

            // La suppression exige une confirmation explicite : le formulaire
            // vit dans la modale Bootstrap « Supprimer ? » du template, dont
            // le bouton « Supprimer » soumet le POST (anonymisation
            // irréversible côté application — la confirmation est le clic
            // dans la pop, décision groupe 24/09).
            $forms[$id]['supprimer'] = $factory
                ->createNamedBuilder('utilisateur_' . $id . '_supprimer', FormType::class, null, $options)
                ->getForm();

            $forms[$id]['reinitialiser'] = $factory
                ->createNamedBuilder('utilisateur_' . $id . '_reinitialiser', FormType::class, null, $options)
                ->getForm();
        }

        foreach ($forms as $formsLigne) {
            foreach ($formsLigne as $form) {
                $form->handleRequest($request);
            }
        }

        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                if (!$form->isSubmitted() || !$form->isValid()) {
                    continue;
                }

                // L'action est déduite de l'identité du formulaire soumis
                // (clé de la ligne : toggle / supprimer / reinitialiser),
                // jamais d'un champ contrôlé par le client : un champ
                // « action » forgé est ignoré et ne peut pas déclencher
                // une autre action que celle du formulaire effectivement
                // soumis. La cible est résolue par la clé $id du formulaire.
                $cible = $utilisateursParId[$id];
                $emailAvant = $cible->getEmail();
                $action = match ($type) {
                    'toggle' => $cible->isBloque() ? 'debloquer' : 'bloquer',
                    'supprimer' => 'supprimer',
                    'reinitialiser' => 'reinitialiser',
                };

                try {
                    match ($action) {
                        'bloquer' => $adminUserService->bloquer($admin, $cible),
                        'debloquer' => $adminUserService->debloquer($admin, $cible),
                        'supprimer' => $adminUserService->anonymiser($admin, $cible),
                        'reinitialiser' => $adminUserService->envoyerReinitialisation($admin, $cible),
                    };
                } catch (AdminUserActionException $exception) {
                    // Garde (action sur soi, dernier admin, compte bloqué…) :
                    // l'erreur s'affiche sur le formulaire, sans action.
                    $form->addError(new FormError($exception->getMessage()));
                    break 2;
                }

                $this->addFlash('success', match ($action) {
                    'bloquer' => sprintf('Le compte %s a été bloqué : les connexions de ce compte sont refusées.', $emailAvant),
                    'debloquer' => sprintf('Le compte %s a été débloqué.', $emailAvant),
                    'supprimer' => sprintf('Le compte %s a été supprimé (anonymisation) : plus aucune connexion possible.', $emailAvant),
                    'reinitialiser' => sprintf("L'e-mail de réinitialisation a été envoyé à %s.", $emailAvant),
                });

                return $this->redirectToRoute('app_admin_users');
            }
        }

        return $this->render('admin/users.html.twig', [
            'utilisateurs' => $utilisateurs,
            'forms' => $this->formViews($forms),
        ]);
    }

    #[Route('/admin/projects', name: 'app_admin_projects')]
    public function projects(): Response
    {
        return $this->render('admin/projects.html.twig');
    }

    /**
     * Les vues des 3 formulaires de chaque ligne, pour le template.
     *
     * @param array<int, array<string, \Symfony\Component\Form\Form>> $forms
     *
     * @return array<int, array<string, FormView>>
     */
    private function formViews(array $forms): array
    {
        $vues = [];
        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues[$id][$type] = $form->createView();
            }
        }

        return $vues;
    }

    #[Route('/admin/config', name: 'app_admin_config')]
    public function config(): Response
    {
        return $this->render('admin/config.html.twig');
    }
}
