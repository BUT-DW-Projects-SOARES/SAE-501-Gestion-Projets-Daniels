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

    /**
     * Gestion des projets : table de tous les projets (archivés inclus) +
     * 2 actions POST par ligne (archiver/déarchiver, supprimer = cascade
     * complète du projet et de ses tâches, option B).
     *
     * La liste du dashboard (AdminDashboardService::buildProjets — source
     * unique) alimente à la fois les lignes rendues et les 2 formulaires
     * nommés par ligne — pas de second findAll.
     *
     * Chaque action est un formulaire POST distinct (token CSRF « submit »,
     * stateless) ; une seule ligne du tableau peut être soumise à la fois.
     * L'action exécutée est déduite de l'identité du formulaire soumis
     * (toggle / supprimer), jamais d'un champ caché falsifiable : un champ
     * « action » forgé par le client est ignoré.
     * Succès : PRG + flash. Un POST périmé (ligne supprimée entre le rendu
     * et la soumission) ne correspond à aucun formulaire de la page rendue
     * : il est ignoré silencieusement — pas d'action, pas de redirection,
     * pas d'erreur. La confirmation de la suppression est le clic
     * « Supprimer » dans la modale du template (pas de champ de
     * confirmation).
     */
    #[Route('/admin/projects', name: 'app_admin_projects')]
    public function projects(Request $request, ProjetRepository $projetRepository, AdminDashboardService $dashboard, AdminProjectService $adminProjectService): Response
    {
        $projets = $dashboard->buildProjets();

        $factory = $this->container->get('form.factory');
        $forms = [];

        foreach ($projets as $projet) {
            $id = $projet['id'];

            // Les 2 formulaires tolèrent les champs supplémentaires (option
            // « allow_extra_fields ») : un champ « action » falsifié ou tout
            // autre champ inconnu est ignoré sans invalider le formulaire —
            // l'action exécutée est déduite de l'identité du formulaire
            // soumis, jamais de ses champs.
            $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

            // Un seul formulaire d'archivage par ligne : l'action
            // (archiver pour un projet actif, déarchiver pour un projet
            // archivé) est déduite de l'identité du formulaire soumis et de
            // l'état du projet, le bouton s'adapte au statut.
            $forms[$id]['toggle'] = $factory
                ->createNamedBuilder('projet_' . $id . '_toggle', FormType::class, null, $options)
                ->getForm();

            // La suppression exige une confirmation explicite : le
            // formulaire vit dans la modale Bootstrap « Supprimer ? » du
            // template, dont le bouton « Supprimer » soumet le POST
            // (cascade complète — option B, décision groupe 25/09).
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

                // L'action est déduite de l'identité du formulaire soumis
                // (clé de la ligne : toggle / supprimer), jamais d'un champ
                // contrôlé par le client : un champ « action » forgé est
                // ignoré et ne peut pas déclencher une autre action que
                // celle du formulaire effectivement soumis. La cible est
                // résolue à l'action par la clé $id du formulaire.
                $cible = $projetRepository->find($id);

                // POST périmé (projet supprimé entre le rendu et la
                // soumission) : rien à exécuter — ignoré silencieusement
                // (pas d'action, pas de redirection, pas d'erreur).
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
     * Configuration de l'application : 4 sections persistées dans la table
     * clé/valeur « parametre » (spec-admin-config) — E-mails (un seul
     * formulaire : expéditeur + connexion SMTP serveur/port/utilisateur/
     * mot de passe + texte d'accueil et signature ; e-mail de test en
     * action à part ; transport affiché masqué en lecture seule), Sécurité
     * (longueur minimale du mot de passe + rôle par défaut des
     * inscriptions), Général (nom de la plateforme) et Thème (mode
     * clair/sombre de l'app, couleur principale, logo).
     *
     * Même pattern que /admin/users : 5 formulaires POST nommés
     * (config_mail, config_mail_test, config_security, config_general,
     * config_appearance), token CSRF « submit » stateless, une seule
     * soumission à la fois. L'action exécutée est déduite de l'identité du
     * formulaire soumis, jamais d'un champ caché falsifiable : un champ
     * supplémentaire forgé est ignoré sans invalider le formulaire.
     * Succès : PRG + flash. Garde du service (adresse invalide, longueur
     * hors bornes, rôle refusé, nom vide, serveur/port invalides, thème
     * hors liste, couleur non hexa, échec du mailer) : erreur de
     * formulaire affichée sur la page, sans action.
     *
     * Les réglages n'affectent que les inscriptions/réinitialisations
     * futures et la config e-mail : aucun compte existant n'est modifié, et
     * l'e-mail de test part uniquement vers le compte de l'admin connecté
     * (pas de destination libre — pas de vecteur open-relay). Le mot de
     * passe SMTP est un secret write-only : jamais pré-rempli ni ré-affiché.
     */
    #[Route('/admin/config', name: 'app_admin_config')]
    public function config(Request $request, AdminConfigService $config): Response
    {
        $factory = $this->container->get('form.factory');

        // Les formulaires tolèrent les champs supplémentaires (option
        // « allow_extra_fields ») : un champ inconnu ou falsifié est ignoré
        // sans invalider le formulaire — l'action exécutée est déduite de
        // l'identité du formulaire soumis, jamais de ses champs. Les champs
        // sont pré-remplis avec la valeur effective du réglage (la
        // validation des valeurs vit dans AdminConfigService).
        $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

        $forms = [
            // E-mail unifié : expéditeur + connexion SMTP + texte d'accueil
            // et signature, un seul enregistrement (les 6 réglages sont
            // validés avant la moindre écriture — un champ refusé ne laisse
            // rien en base). Connexion SMTP : le mot de passe est un secret
            // write-only — le champ est toujours vide (jamais pré-rempli),
            // laissé vide à la ressaisie il conserve le secret enregistré.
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

            // Thème : mode clair/sombre de l'app (appliqué globalement au
            // layout, à tous les utilisateurs) + couleur principale + logo.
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

            // L'action est déduite de l'identité du formulaire soumis
            // (config_mail / config_mail_test / config_security /
            // config_general / config_appearance), jamais d'un champ
            // contrôlé par le client.
            try {
                match ($nom) {
                    'config_mail' => $config->setValues($this->valeursConnexionSmtp($form)),
                    'config_mail_test' => $config->sendTestEmail((string) $this->getUser()->getUserIdentifier()),
                    'config_security' => $config->setValues([
                        // Le bloc est validé avant la moindre écriture :
                        // une valeur refusée ne laisse rien en base.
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
                        // Le thème (mode clair/sombre) est persisté avec la
                        // couleur et le logo : les 3 valeurs sont validées
                        // avant la moindre écriture (une valeur refusée ne
                        // laisse rien en base).
                        AdminConfigService::CLE_THEME => (string) $form->get('theme')->getData(),
                        AdminConfigService::CLE_COULEUR => (string) $form->get('mail_couleur')->getData(),
                        AdminConfigService::CLE_LOGO => (string) $form->get('mail_logo')->getData(),
                    ]),
                };
            } catch (AdminConfigException $exception) {
                // Garde du service (valeur refusée, échec du mailer) :
                // l'erreur s'affiche sur le formulaire, sans action.
                $form->addError(new FormError($exception->getMessage()));
                break;
            }

            $this->addFlash('success', match ($nom) {
                'config_mail' => "L'expédition des e-mails a été enregistrée : adresse, connexion SMTP, accueil et signature.",
                'config_mail_test' => sprintf("L'e-mail de test a été envoyé à %s.", $this->getUser()->getUserIdentifier()),
                'config_security' => 'Les réglages de sécurité ont été enregistrés : ils s\'appliquent aux prochaines inscriptions et réinitialisations.',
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
     * Les réglages e-mail du formulaire unifié à persister, déduits du
     * formulaire — le mot de passe (secret write-only, champ jamais
     * pré-rempli) n'est écrasé que s'il est ressaisi : une modification de
     * l'expéditeur/serveur/port/utilisateur/accueil/signature conserve le
     * secret enregistré.
     *
     * @return array<string, string>
     */
    private function valeursConnexionSmtp(FormInterface $form): array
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
