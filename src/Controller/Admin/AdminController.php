<?php

namespace App\Controller\Admin;

use App\Entity\MembreProjet;
use App\Entity\Notification;
use App\Entity\Utilisateur;
use App\Repository\MembreProjetRepository;
use App\Repository\NotificationRepository;
use App\Repository\ProjetRepository;
use App\Repository\UtilisateurRepository;
use App\Service\Admin\AdminConfigService;
use App\Service\Admin\AdminDashboardService;
use App\Service\Admin\AdminProjectService;
use App\Service\Admin\AdminUserService;
use App\Service\Admin\Exception\AdminConfigException;
use App\Service\Admin\Exception\AdminUserActionException;
use App\Service\Projet\ProjetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

final class AdminController extends AbstractController
{
    /**
     * Messages d'erreur racine des jetons CSRF invalides : seul un match
     * sur ces messages déclenche le toast "Requête invalide.".
     */
    private const JETONS_INVALIDES = [
        'Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.',
        'The CSRF token is invalid. Please try to resubmit the form.',
    ];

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
    public function users(Request $request, UtilisateurRepository $userRepository, MembreProjetRepository $membreProjetRepository, AdminUserService $adminUserService): Response
    {
        $admin = $this->getUser();
        $utilisateurs = $userRepository->findAllTriee();
        $utilisateursParId = [];
        foreach ($utilisateurs as $utilisateur) {
            $utilisateursParId[$utilisateur->getId()] = $utilisateur;
        }

        // Rôles par projet (membre_projet) : le chef n'est pas un rôle global.
        $rolesParProjet = [];
        foreach ($utilisateurs as $utilisateur) {
            $rolesParProjet[$utilisateur->getId()] = [ProjetService::ROLE_CHEF_PROJET => [], 'membre' => []];
        }
        foreach ($membreProjetRepository->findAll() as $membre) {
            $id = $membre->getUtilisateur()->getId();
            if (isset($rolesParProjet[$id])) {
                $rolesParProjet[$id][$membre->getRole()][] = $membre->getProjet()->getNom();
            }
        }
        foreach ($rolesParProjet as $id => $parRole) {
            foreach (array_keys($parRole) as $role) {
                $noms = array_values($rolesParProjet[$id][$role]);
                sort($noms);
                $rolesParProjet[$id][$role] = $noms;
            }
        }

        $factory = $this->container->get('form.factory');
        $forms = [];

        foreach ($utilisateurs as $utilisateur) {
            $id = $utilisateur->getId();

            // allow_extra_fields : un champ "action" falsifié est ignoré,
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
            'rolesParProjet' => $rolesParProjet,
        ]);
    }

    /**
     * Gestion des projets : édition, membres par projet (ajout, rôle,
     * retrait), archivage, suppression en cascade; un POST périmé est ignoré.
     */
    #[Route('/admin/projects', name: 'app_admin_projects')]
    public function projects(
        Request $request,
        ProjetRepository $projetRepository,
        UtilisateurRepository $userRepository,
        MembreProjetRepository $membreProjetRepository,
        ProjetService $projetService,
        AdminDashboardService $dashboard,
        AdminProjectService $adminProjectService,
        EntityManagerInterface $entityManager,
    ): Response {
        $projets = $dashboard->buildProjets();

        // Liste des comptes chargée une seule fois : le sélecteur d'ajout
        // de membre de chaque ligne filtre cette liste.
        $utilisateursTriees = $userRepository->findAllTriee();

        $factory = $this->container->get('form.factory');
        $forms = [];
        $membresParProjet = [];

        foreach ($projets as $ligne) {
            $id = $ligne['id'];
            $projet = $projetRepository->find($id);

            // La ligne de buildProjets() n'a pas description/couleur :
            // l'entité complète pré-remplit le formulaire d'édition.
            $membres = $membreProjetRepository->findProjet($id);
            $membresParProjet[$id] = $membres;
            $idsMembres = array_map(static fn (MembreProjet $membre): int => $membre->getUtilisateur()->getId(), $membres);

            $forms[$id]['modifier'] = $factory
                ->createNamedBuilder('projet_' . $id . '_modifier', FormType::class, null, ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true])
                ->add('nom', TextType::class, ['data' => $projet->getNom()] + $this->optionsNom())
                ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false, 'data' => $projet->getDescription()])
                ->add('couleur', TextType::class, ['data' => $projet->getCouleur()] + $this->optionsCouleur())
                ->add('dateDebut', DateType::class, ['data' => $projet->getDateDebut()] + $this->optionsDate('Date de début'))
                ->add('dateFinPrevue', DateType::class, ['data' => $projet->getDateFinPrevue()] + $this->optionsDate('Date de fin prévue'))
                ->getForm();

            // allow_extra_fields : un champ "action" falsifié est ignoré,
            // l'action vient de l'identité du formulaire soumis.
            $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

            // Ajout de membre : les comptes déjà membres et anonymisés ne sont pas proposés.
            $choixUtilisateurs = [];
            foreach ($utilisateursTriees as $utilisateur) {
                if (in_array($utilisateur->getId(), $idsMembres, true) || str_ends_with($utilisateur->getEmail(), '@sae501.local')) {
                    continue;
                }

                $choixUtilisateurs[] = $utilisateur;
            }

            $forms[$id]['membre_ajouter'] = $factory
                ->createNamedBuilder('projet_' . $id . '_membre_ajouter', FormType::class, null, $options)
                ->add('utilisateur', ChoiceType::class, ['label' => 'Compte', 'choice_value' => 'id', 'choice_label' => static fn (Utilisateur $u): string => $u->getPrenom() . ' ' . $u->getNom(), 'choices' => $choixUtilisateurs, 'invalid_message' => 'Compte introuvable.'])
                ->add('role', ChoiceType::class, ['label' => 'Rôle', 'choices' => $this->choixRolesMembre(), 'data' => 'membre', 'invalid_message' => 'Rôle invalide.'])
                ->getForm();

            foreach ($membres as $membre) {
                $idUtilisateur = $membre->getUtilisateur()->getId();

                $forms[$id]['membre_' . $idUtilisateur . '_role'] = $factory
                    ->createNamedBuilder('projet_' . $id . '_membre_' . $idUtilisateur . '_role', FormType::class, null, $options)
                    ->add('role', ChoiceType::class, ['label' => 'Rôle', 'choices' => $this->choixRolesMembre(), 'data' => $membre->getRole(), 'invalid_message' => 'Rôle invalide.'])
                    ->getForm();

                // Retrait d'un membre : la confirmation est le clic dans la modale du template.
                $forms[$id]['membre_' . $idUtilisateur . '_retirer'] = $factory
                    ->createNamedBuilder('projet_' . $id . '_membre_' . $idUtilisateur . '_retirer', FormType::class, null, $options)
                    ->getForm();
            }

            // Archiver/déarchiver est déduit de l'état du projet.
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

        // Validation : les erreurs de garde sont ajoutées avant le premier
        // isValid() (résultat en cache); un POST périmé est ignoré sans rien.
        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                if (!$form->isSubmitted()) {
                    continue;
                }

                if (null === $projetRepository->find($id)) {
                    continue;
                }

                match ($type) {
                    'modifier' => $this->datesCoherentes($form),
                    'membre_ajouter' => $this->gardeAjoutMembre($form, $id, $this->valeurCompteSoumise($request, $id), $userRepository, $membreProjetRepository),
                    default => null,
                };

                if (!$form->isValid()) {
                    $this->flashErreurForm($form);
                }
            }
        }

        // Une seule action par requête : PRG + flash vert.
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

                if (str_starts_with($type, 'membre_')) {
                    if ('membre_ajouter' === $type) {
                        $utilisateur = $form->get('utilisateur')->getData();

                        if (!$utilisateur instanceof Utilisateur) {
                            continue;
                        }

                        $role = (string) $form->get('role')->getData();
                        $membreNouveau = new MembreProjet();
                        $membreNouveau->setUtilisateur($utilisateur);
                        $membreNouveau->setProjet($cible);
                        $membreNouveau->setRole($role);
                        $membreNouveau->setDateAjout(new \DateTimeImmutable());
                        $entityManager->persist($membreNouveau);
                        $entityManager->flush();

                        $this->addFlash('success', sprintf('%s a été ajouté au projet %s en tant que %s.', $utilisateur->getPrenom() . ' ' . $utilisateur->getNom(), $nomAvant, $this->libelleRole($role)));

                        return $this->redirectToRoute('app_admin_projects');
                    }

                    [$sousType, $idUtilisateur] = $this->identiteMembre($type);
                    $membre = $membreProjetRepository->findMembre($id, $idUtilisateur);

                    // POST périmé (membre retiré depuis le rendu) : ignoré silencieusement.
                    if (null === $membre) {
                        continue;
                    }

                    $nomMembre = $membre->getUtilisateur()->getPrenom() . ' ' . $membre->getUtilisateur()->getNom();

                    if ('retirer' === $sousType) {
                        $entityManager->remove($membre);
                        $entityManager->flush();

                        $this->addFlash('success', sprintf('%s a été retiré du projet %s.', $nomMembre, $nomAvant));
                    } else {
                        $role = (string) $form->get('role')->getData();
                        $membre->setRole($role);
                        $entityManager->flush();

                        $this->addFlash('success', sprintf('%s est maintenant %s de %s.', $nomMembre, $this->libelleRole($role), $nomAvant));
                    }

                    return $this->redirectToRoute('app_admin_projects');
                }

                $tachesSupprimees = 0;
                match ($type) {
                    'modifier' => $projetService->modifier(
                        $cible,
                        (string) $form->get('nom')->getData(),
                        $this->texteOuNull($form->get('description')->getData()),
                        $this->texteOuNull($form->get('couleur')->getData()),
                        $form->get('dateDebut')->getData(),
                        $form->get('dateFinPrevue')->getData(),
                    ),
                    'toggle' => $cible->isArchive()
                        ? $adminProjectService->dearchiver($cible)
                        : $adminProjectService->archiver($cible),
                    default => $tachesSupprimees = $adminProjectService->supprimer($cible),
                };

                $this->addFlash('success', match ($type) {
                    'modifier' => sprintf('Le projet %s a été modifié.', $cible->getNom()),
                    'toggle' => $cible->isArchive()
                        ? sprintf('Le projet %s a été archivé.', $nomAvant)
                        : sprintf('Le projet %s a été déarchivé.', $nomAvant),
                    default => match ($tachesSupprimees) {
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
            'membres' => $membresParProjet,
        ]);
    }

    /**
     * Surveillance des notifications (CAP-7), lecture seule : toutes les
     * notifications de la plateforme (tous utilisateurs), filtres GET par
     * type et statut lu, aucun POST, aucune action de modification.
     */
    #[Route('/admin/notifications', name: 'app_admin_notifications')]
    public function notifications(Request $request, NotificationRepository $notificationRepository): Response
    {
        $type = $this->filtreTypeNotification($request->query->get('type'));
        $lue = $this->filtreStatutNotification($request->query->get('statut'));

        return $this->render('admin/notifications.html.twig', [
            'notifications' => $notificationRepository->findToutes($type, $lue),
            'compteurs' => $notificationRepository->countParType(),
            'notification_types' => [
                'attribution' => Notification::TYPE_ATTRIBUTION,
                'echeance_proche' => Notification::TYPE_ECHEANCE_PROCHE,
                'echeance_retard' => Notification::TYPE_ECHEANCE_RETARD,
            ],
            'typeActif' => $type,
            'statutActif' => $lue,
        ]);
    }

    /**
     * Filtre GET par type : une valeur inconnue est ignorée (tous les types).
     */
    private function filtreTypeNotification(?string $type): ?string
    {
        return in_array($type, [Notification::TYPE_ATTRIBUTION, Notification::TYPE_ECHEANCE_PROCHE, Notification::TYPE_ECHEANCE_RETARD], true) ? $type : null;
    }

    /**
     * Filtre GET par statut : "lu" ou "non_lu", une valeur inconnue est ignorée.
     */
    private function filtreStatutNotification(?string $statut): ?bool
    {
        return match ($statut) {
            'lu' => true,
            'non_lu' => false,
            default => null,
        };
    }

    /**
     * Libellés du rôle par projet : le libellé est la clé, la valeur soumise
     * est le rôle stocké dans membre_projet.role.
     *
     * @return array<string, string>
     */
    private function choixRolesMembre(): array
    {
        return [
            'Chef de projet' => ProjetService::ROLE_CHEF_PROJET,
            'Membre' => 'membre',
        ];
    }

    /**
     * @return array{0: string, 1: int} le sous-type (role|retirer) et le compte visé
     */
    private function identiteMembre(string $type): array
    {
        $parties = explode('_', $type, 3);

        return [$parties[2], (int) $parties[1]];
    }

    private function libelleRole(string $role): string
    {
        return ProjetService::ROLE_CHEF_PROJET === $role ? 'chef de projet' : 'membre';
    }

    /**
     * Valeur brute du sélecteur "compte" du formulaire d'ajout de membre :
     * la donnée convertie du formulaire ne conserve pas l'id forgé ou absent.
     */
    private function valeurCompteSoumise(Request $request, int $projetId): string
    {
        // InputBag::get() lève une BadRequestException sur une valeur tableau : lecture via all().
        $donnees = $request->request->all()['projet_' . $projetId . '_membre_ajouter'] ?? [];

        return \is_array($donnees) ? (string) ($donnees['utilisateur'] ?? '') : '';
    }

    /**
     * Ajout de membre : erreur sur le champ compte (sélecteur vide, compte
     * inconnu ou déjà membre), avant le premier isValid() (résultat en cache).
     */
    private function gardeAjoutMembre(FormInterface $form, int $projetId, string $soumis, UtilisateurRepository $userRepository, MembreProjetRepository $membreProjetRepository): void
    {
        $champ = $form->get('utilisateur');
        $champ->clearErrors();

        if ('' === $soumis) {
            $champ->addError(new FormError('Choisissez un compte.'));

            return;
        }

        $idUtilisateur = (int) $soumis;
        $utilisateur = $userRepository->find($idUtilisateur);

        if (null === $utilisateur || str_ends_with($utilisateur->getEmail(), '@sae501.local')) {
            $champ->addError(new FormError('Compte introuvable.'));

            return;
        }

        if (null !== $membreProjetRepository->findMembre($projetId, $idUtilisateur)) {
            $champ->addError(new FormError(sprintf('%s est déjà membre du projet.', $utilisateur->getPrenom() . ' ' . $utilisateur->getNom())));
        }
    }

    /**
     * Toast rouge avec la première erreur du formulaire (profond) : le message
     * "Requête invalide." pour un jeton invalide, la raison réelle sinon.
     */
    private function flashErreurForm(FormInterface $form): void
    {
        foreach ($form->getErrors(true) as $erreur) {
            $message = $erreur->getMessage();
            $this->addFlash('danger', in_array($message, self::JETONS_INVALIDES, true) ? 'Requête invalide.' : $message);

            return;
        }

        $this->addFlash('danger', 'Requête invalide.');
    }

    /**
     * Vide (ou espaces) vers null : les colonnes texte de la BDD sont NULL,
     * jamais de chaîne vide.
     */
    private function texteOuNull(mixed $valeur): ?string
    {
        $valeur = trim((string) $valeur);

        return '' === $valeur ? null : $valeur;
    }

    /**
     * @return array<string, string>
     */
    private function optionsNom(): array
    {
        return [
            'label' => 'Nom',
            'constraints' => [
                new NotBlank(message: 'Saisissez le nom du projet.'),
                new Length(max: 150, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
            ],
        ];
    }

    /**
     * Les colonnes date_debut / date_fin_prevue sont DATE (date_immutable) :
     * le formulaire doit produire des DateTimeImmutable, pas des DateTime.
     *
     * @return array<string, string|bool>
     */
    private function optionsDate(string $label): array
    {
        return [
            'label' => $label,
            'required' => false,
            'input' => 'datetime_immutable',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function optionsCouleur(): array
    {
        return [
            'label' => 'Couleur (hexadécimal, ex. #123456)',
            'required' => false,
            'constraints' => [
                new Length(max: 7, maxMessage: 'La couleur doit être au format #rrggbb.'),
                new Regex(pattern: '/^#[0-9a-fA-F]{6}$/', match: true, message: 'La couleur doit être au format #rrggbb.'),
            ],
        ];
    }

    /**
     * Contrôle inter-champs (une contrainte ne voit qu'un seul champ) : début
     * postérieur à la fin prévue, erreur lisible re-rendue avec le formulaire.
     */
    private function datesCoherentes(FormInterface $form): bool
    {
        if (!$form->has('dateDebut') || !$form->has('dateFinPrevue')) {
            return true;
        }

        $debut = $form->get('dateDebut')->getData();
        $fin = $form->get('dateFinPrevue')->getData();

        if (null !== $debut && null !== $fin && $debut > $fin) {
            $form->addError(new FormError('La date de fin prévue doit être postérieure à la date de début.'));

            return false;
        }

        return true;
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
     * Les vues des formulaires de chaque ligne, pour le template.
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
