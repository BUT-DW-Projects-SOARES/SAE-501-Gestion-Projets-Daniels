<?php

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Repository\UtilisateurRepository;
use App\Service\AdminConfigException;
use App\Service\AdminConfigService;
use App\Service\AdminDashboardService;
use App\Service\AdminProjectService;
use App\Service\AdminUserActionException;
use App\Service\AdminUserService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class AdminController extends AbstractController
{
    /**
     * Dashboard admin : /admin n'existe plus (404), la racine de la section
     * est directement /admin/dashboard.
     */
    #[Route('/admin/dashboard', name: 'app_admin_dashboard')]
    public function dashboard(AdminDashboardService $dashboard): Response
    {
        return $this->render('admin/index.html.twig', [
            'donnees' => $dashboard->getDashboardData(),
        ]);
    }

    /**
     * Gestion des comptes, suppression = anonymisation RGPD : l'action est
     * déduite de l'identité du formulaire POST, jamais d'un champ client.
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

            // allow_extra_fields : un champ " action " falsifié est ignoré,
            // l'action vient de l'identité du formulaire soumis.
            $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

            // Un seul formulaire par compte : bloquer/débloquer est déduit de l'état du compte.
            $forms[$id]['toggle'] = $factory
                ->createNamedBuilder('utilisateur_' . $id . '_toggle', FormType::class, null, $options)
                ->getForm();

            // Anonymisation irréversible : la confirmation est le clic dans la modale du template.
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
                    // Garde du service (action sur soi, dernier admin) : erreur sur le formulaire.
                    $form->addError(new FormError($exception->getMessage()));
                    break 2;
                }

                $this->addFlash('success', match ($action) {
                    'bloquer' => sprintf('Le compte %s a été bloqué: les connexions de ce compte sont refusées.', $emailAvant),
                    'debloquer' => sprintf('Le compte %s a été débloqué.', $emailAvant),
                    'supprimer' => sprintf('Le compte %s a été supprimé (anonymisation): plus aucune connexion possible.', $emailAvant),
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

    /**
     * Gestion des projets (suppression = cascade complète, option B), même
     * pattern que /admin/users; un POST périmé est ignoré silencieusement.
     */
    #[Route('/admin/projects', name: 'app_admin_projects')]
    public function projects(Request $request, ProjetRepository $projetRepository, AdminDashboardService $dashboard, AdminProjectService $adminProjectService): Response
    {
        $projets = $dashboard->buildProjets();

        $factory = $this->container->get('form.factory');
        $forms = [];

        foreach ($projets as $projet) {
            $id = $projet['id'];

            // allow_extra_fields : un champ " action " falsifié est ignoré,
            // l'action vient de l'identité du formulaire soumis.
            $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

            // Un seul formulaire par ligne : archiver/déarchiver est déduit de l'état du projet.
            $forms[$id]['toggle'] = $factory
                ->createNamedBuilder('projet_' . $id . '_toggle', FormType::class, null, $options)
                ->getForm();

            // Suppression en cascade : la confirmation est le clic dans la modale du template.
            $forms[$id]['supprimer'] = $factory
                ->createNamedBuilder('projet_' . $id . '_supprimer', FormType::class, null, $options)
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

                $cible = $projetRepository->find($id);

                // POST périmé (projet supprimé depuis le rendu) : ignoré sans action ni erreur.
                if (null === $cible) {
                    continue;
                }

                $nomAvant = $cible->getNom();
                $action = match ($type) {
                    'toggle' => $cible->isArchive() ? 'dearchiver' : 'archiver',
                    'supprimer' => 'supprimer',
                };

                $tachesSupprimees = 0;
                match ($action) {
                    'archiver' => $adminProjectService->archiver($cible),
                    'dearchiver' => $adminProjectService->dearchiver($cible),
                    'supprimer' => $tachesSupprimees = $adminProjectService->supprimer($cible),
                };

                $this->addFlash('success', match ($action) {
                    'archiver' => sprintf('Le projet %s a été archivé.', $nomAvant),
                    'dearchiver' => sprintf('Le projet %s a été déarchivé.', $nomAvant),
                    'supprimer' => match ($tachesSupprimees) {
                        0 => sprintf('Le projet %s a été supprimé.', $nomAvant),
                        1 => sprintf('Le projet %s a été supprimé, ainsi que sa tâche.', $nomAvant),
                        default => sprintf('Le projet %s a été supprimé, ainsi que ses %d tâches.', $nomAvant, $tachesSupprimees),
                    },
                });

                return $this->redirectToRoute('app_admin_projects');
            }
        }

        return $this->render('admin/projects.html.twig', [
            'projets' => $projets,
            'forms' => $this->formViews($forms),
        ]);
    }

    /**
     * Configuration (table clé/valeur "parametre"), même pattern que /admin/users :
     * e-mail de test cantonné à l'admin connecté, mot de passe SMTP write-only.
     */
    #[Route('/admin/config', name: 'app_admin_config')]
    public function config(Request $request, AdminConfigService $config): Response
    {
        $factory = $this->container->get('form.factory');

        // allow_extra_fields : un champ falsifié est ignoré; la validation
        // des valeurs vit dans AdminConfigService.
        $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

        $forms = [
            // E-mail unifié : les 6 réglages validés avant toute écriture.
            // Mot de passe SMTP write-only, jamais pré-rempli.
            'config_mail' => $factory
                ->createNamedBuilder('config_mail', FormType::class, null, $options)
                ->add('mail_from', TextType::class, ['data' => $config->effectiveMailFrom()])
                ->add('mail_host', TextType::class, ['data' => $config->effectiveMailHost()])
                ->add('mail_port', TextType::class, ['data' => (string) $config->effectiveMailPort()])
                ->add('mail_user', TextType::class, ['data' => $config->effectiveMailUser()])
                ->add('mail_password', TextType::class, ['data' => ''])
                ->add('mail_accueil', TextType::class, ['data' => $config->effectiveAccueil()])
                ->add('mail_signature', TextType::class, ['data' => $config->effectiveSignature()])
                ->getForm(),

            'config_mail_test' => $factory
                ->createNamedBuilder('config_mail_test', FormType::class, null, $options)
                ->getForm(),

            'config_security' => $factory
                ->createNamedBuilder('config_security', FormType::class, null, $options)
                ->add('password_min_length', TextType::class, ['data' => (string) $config->effectivePasswordMinLength()])
                ->add('default_register_role', TextType::class, ['data' => $config->effectiveDefaultRegisterRole()])
                ->add('validation_delai_jours', TextType::class, ['data' => (string) $config->effectiveValidationDelaiJours()])
                ->add('validation_renvoi_cooldown', TextType::class, ['data' => (string) $config->effectiveValidationRenvoiCooldown()])
                ->getForm(),

            'config_general' => $factory
                ->createNamedBuilder('config_general', FormType::class, null, $options)
                ->add('platform_name', TextType::class, ['data' => $config->effectivePlatformName()])
                ->getForm(),

            // Thème global (appliqué à tous les utilisateurs), couleur et logo des e-mails.
            'config_appearance' => $factory
                ->createNamedBuilder('config_appearance', FormType::class, null, $options)
                ->add('theme', TextType::class, ['data' => $config->effectiveTheme()])
                ->add('mail_couleur', TextType::class, ['data' => $config->effectiveCouleur()])
                ->add('mail_logo', TextType::class, ['data' => $config->effectiveLogo()])
                ->getForm(),
        ];

        foreach ($forms as $form) {
            $form->handleRequest($request);
        }

        foreach ($forms as $nom => $form) {
            if (!$form->isSubmitted() || !$form->isValid()) {
                continue;
            }

            try {
                match ($nom) {
                    'config_mail' => $config->setValues($this->valeursMail($form)),
                    'config_mail_test' => $config->sendTestEmail((string) $this->getUser()->getUserIdentifier()),
                    'config_security' => $config->setValues([
                        // Bloc validé avant toute écriture : une valeur refusée ne laisse rien en base.
                        AdminConfigService::CLE_LONGUEUR_MOT_DE_PASSE => (string) $form->get('password_min_length')->getData(),
                        AdminConfigService::CLE_ROLE_DEFAUT => (string) $form->get('default_register_role')->getData(),
                        AdminConfigService::CLE_VALIDATION_DELAI => (string) $form->get('validation_delai_jours')->getData(),
                        AdminConfigService::CLE_VALIDATION_COOLDOWN => (string) $form->get('validation_renvoi_cooldown')->getData(),
                    ]),
                    'config_general' => $config->setValue(
                        AdminConfigService::CLE_NOM_PLATEFORME,
                        (string) $form->get('platform_name')->getData(),
                    ),
                    'config_appearance' => $config->setValues([
                        AdminConfigService::CLE_THEME => (string) $form->get('theme')->getData(),
                        AdminConfigService::CLE_COULEUR => (string) $form->get('mail_couleur')->getData(),
                        AdminConfigService::CLE_LOGO => (string) $form->get('mail_logo')->getData(),
                    ]),
                };
            } catch (AdminConfigException $exception) {
                // Garde du service : l'erreur s'affiche sur le formulaire, sans action.
                $form->addError(new FormError($exception->getMessage()));
                break;
            }

            $this->addFlash('success', match ($nom) {
                'config_mail' => "L'expédition des e-mails a été enregistrée: adresse, connexion SMTP, accueil et signature.",
                'config_mail_test' => sprintf("L'e-mail de test a été envoyé à %s.", $this->getUser()->getUserIdentifier()),
                'config_security' => 'Les réglages de sécurité ont été enregistrés: ils s\'appliquent aux prochaines inscriptions et réinitialisations.',
                'config_general' => 'Le nom de la plateforme a été enregistré.',
                'config_appearance' => "Le thème de la plateforme a été enregistré.",
            });

            return $this->redirectToRoute('app_admin_config');
        }

        return $this->render('admin/config.html.twig', [
            'forms' => array_map(static fn ($form) => $form->createView(), $forms),
            'transport' => $config->maskedMailerDsn(),
            'mdpMasque' => $config->maskedMailPassword(),
            'emailAdmin' => (string) $this->getUser()->getUserIdentifier(),
        ]);
    }

    /**
     * Réglages e-mail à persister; le mot de passe write-only n'est
     * écrasé que s'il est ressaisi.
     *
     * @return array<string, string>
     */
    private function valeursMail(FormInterface $form): array
    {
        $valeurs = [
            AdminConfigService::CLE_MAIL_FROM => (string) $form->get('mail_from')->getData(),
            AdminConfigService::CLE_MAIL_HOST => (string) $form->get('mail_host')->getData(),
            AdminConfigService::CLE_MAIL_PORT => (string) $form->get('mail_port')->getData(),
            AdminConfigService::CLE_MAIL_USER => (string) $form->get('mail_user')->getData(),
            AdminConfigService::CLE_ACCUEIL => (string) $form->get('mail_accueil')->getData(),
            AdminConfigService::CLE_SIGNATURE => (string) $form->get('mail_signature')->getData(),
        ];

        $motDePasse = (string) $form->get('mail_password')->getData();
        if ('' !== $motDePasse) {
            $valeurs[AdminConfigService::CLE_MAIL_MOT_DE_PASSE] = $motDePasse;
        }

        return $valeurs;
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
}
