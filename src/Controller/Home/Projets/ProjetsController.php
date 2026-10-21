<?php

namespace App\Controller\Home\Projets;

use App\Entity\Colonne;
use App\Entity\InvitationProjet;
use App\Entity\MembreProjet;
use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\InvitationProjetRepository;
use App\Repository\MembreProjetRepository;
use App\Repository\ProjetRepository;
use App\Repository\UtilisateurRepository;
use App\Service\Invitation\InvitationActionException;
use App\Service\Invitation\InvitationService;
use App\Service\Projet\ProjetService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Range;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * CRUD des projets (/home/gestion-projets): création ouverte (créateur = chef), les autres actions
 * gardées par chef ou admin, déduites du formulaire soumis, modale membres et invitation par e-mail.
 */
final class ProjetsController extends AbstractController
{
    #[Route('/home/gestion-projets', name: 'app_gestion_projets')]
    public function index(
        Request $request,
        ProjetRepository $projetRepository,
        UtilisateurRepository $userRepository,
        MembreProjetRepository $membreProjetRepository,
        InvitationProjetRepository $invitationRepository,
        ProjetService $projetService,
        InvitationService $invitationService,
        EntityManagerInterface $entityManager,
    ): Response {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        // Autorisation avant toute validation : un POST sur un projet non géré
        // est refusé (403); la garde refuse un POST forgé (formulaires non rendus).
        if ('POST' === $request->getMethod()) {
            foreach (array_keys($request->request->all()) as $nom) {
                if (preg_match('/^projet_(\d+)_(?:modifier|archive|supprimer|membre_ajouter|membre_\d+_(?:role|retirer)|inviter)$/', (string) $nom, $matches) && is_numeric($matches[1])) {
                    $projet = $projetRepository->find((int) $matches[1]);

                    if (null !== $projet && !$projetService->peutGerer($projet, $user)) {
                        throw $this->createAccessDeniedException();
                    }
                }
            }
        }

        $estAdmin = in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true);

        // Rôle par projet (membre_projet) pour les badges : jamais pour l'admin.
        $rolesProjet = $estAdmin ? [] : $projetRepository->findRolesUtilisateur($user->getId());
        $tri = ['dateCreation' => 'DESC', 'id' => 'DESC'];

        // Visibilité totale de l'admin, sinon ses projets (créateur ou membre).
        $actifs = $estAdmin
            ? $projetRepository->findBy(['archive' => false], $tri)
            : $projetRepository->findUtilisateur($user->getId(), false);
        $archives = $estAdmin
            ? $projetRepository->findBy(['archive' => true], $tri)
            : $projetRepository->findUtilisateur($user->getId(), true);

        // Agrégats des colonnes du tableau (même source que la page admin).
        $stats = [];
        foreach ($projetRepository->findWithProgression(Colonne::TYPE_FIN) as $ligne) {
            $total = (int) $ligne['DC_totalTaches'];
            $terminee = (int) $ligne['DC_tachesTerminees'];
            $stats[(int) $ligne['id']] = [
                'createur' => $ligne['createurPrenom'].' '.$ligne['createurNom'],
                'nbMembres' => (int) $ligne['DC_nbMembres'],
                'totalTaches' => $total,
                'tachesTerminees' => $terminee,
                'progression' => 0 === $total ? 0 : intdiv($terminee * 100, $total),
            ];
        }

        $factory = $this->container->get('form.factory');

        // allow_extra_fields : un champ "action" falsifié est ignoré,
        // l'action vient de l'identité du formulaire soumis.
        $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

        $creer = $factory
            ->createNamedBuilder('projet_creer', FormType::class, null, $options)
            ->add('nom', TextType::class, $this->optionsNom())
            ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false])
            ->add('couleur', TextType::class, $this->optionsCouleur())
            ->add('dateDebut', DateType::class, $this->optionsDate('Date de début'))
            ->add('dateFinPrevue', DateType::class, $this->optionsDate('Date de fin prévue'))
            ->getForm();

        // Liste des comptes chargée une seule fois, et seulement si au moins
        // une ligne est gérable : le sélecteur d'ajout de membre l'utilise.
        $utilisateursTriees = null;

        // Formulaires de toutes les lignes visibles : un POST forgé par un
        // non-gestionnaire doit pouvoir être refusé (403), pas ignoré.
        $forms = [];
        $projetParId = [];
        $membresParProjet = [];
        $invitationsParProjet = [];

        foreach (array_merge($actifs, $archives) as $projet) {
            $id = $projet->getId();
            $projetParId[$id] = $projet;

            $forms[$id]['modifier'] = $factory
                ->createNamedBuilder('projet_' . $id . '_modifier', FormType::class, null, $options)
                ->add('nom', TextType::class, ['data' => $projet->getNom()] + $this->optionsNom())
                ->add('description', TextareaType::class, ['label' => 'Description', 'required' => false, 'data' => $projet->getDescription()])
                ->add('couleur', TextType::class, ['data' => $projet->getCouleur()] + $this->optionsCouleur())
                ->add('dateDebut', DateType::class, ['data' => $projet->getDateDebut()] + $this->optionsDate('Date de début'))
                ->add('dateFinPrevue', DateType::class, ['data' => $projet->getDateFinPrevue()] + $this->optionsDate('Date de fin prévue'))
                ->add('fenetre', IntegerType::class, $this->optionsFenetre($projet->getNotificationFenetreHeures()))
                ->getForm();

            // Archiver/déarchiver est déduit de l'état du projet.
            $forms[$id]['archive'] = $factory
                ->createNamedBuilder('projet_' . $id . '_archive', FormType::class, null, $options)
                ->getForm();

            // Suppression en cascade : la confirmation est le clic dans la modale du template.
            $forms[$id]['supprimer'] = $factory
                ->createNamedBuilder('projet_' . $id . '_supprimer', FormType::class, null, $options)
                ->getForm();

            // Membres et invitation réservés au gestionnaire du projet.
            if (!$projetService->peutGerer($projet, $user)) {
                continue;
            }

            $utilisateursTriees ??= $userRepository->findAllTriee();
            $membres = $membreProjetRepository->findProjet($id);
            $membresParProjet[$id] = $membres;
            $idsMembres = array_map(static fn (MembreProjet $membre): int => $membre->getUtilisateur()->getId(), $membres);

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

            // Invitation par e-mail : adresse + rôle invité.
            $forms[$id]['inviter'] = $factory
                ->createNamedBuilder('projet_' . $id . '_inviter', FormType::class, null, $options)
                ->add('email', EmailType::class, [
                    'label' => 'Adresse e-mail',
                    'error_bubbling' => false,
                    'constraints' => [
                        new NotBlank(message: 'Saisissez l\'adresse e-mail de l\'invité.'),
                        new Email(message: "L'adresse e-mail n'est pas valide."),
                        new Length(max: 180, maxMessage: "L'adresse e-mail ne peut pas dépasser {{ limit }} caractères."),
                    ],
                ])
                ->add('role', ChoiceType::class, ['label' => 'Rôle', 'choices' => $this->choixRolesMembre(), 'data' => 'membre', 'invalid_message' => 'Rôle invalide.'])
                ->getForm();

            $invitationsParProjet[$id] = $invitationRepository->findEnAttenteProjet($id);
        }

        $creer->handleRequest($request);
        foreach ($forms as $formsLigne) {
            foreach ($formsLigne as $form) {
                $form->handleRequest($request);
            }
        }

        if ($creer->isSubmitted()) {
            if (!$creer->isValid() || !$this->datesCoherentes($creer)) {
                return $this->reRenduErreurs($this->vues($creer, $forms), null, $actifs, $archives, $user, $projetService, $rolesProjet, $stats, $membresParProjet, $invitationsParProjet);
            }

            $projet = $projetService->creer(
                $user,
                (string) $creer->get('nom')->getData(),
                $this->texteOuNull($creer->get('description')->getData()),
                $this->texteOuNull($creer->get('couleur')->getData()),
                $creer->get('dateDebut')->getData(),
                $creer->get('dateFinPrevue')->getData(),
            );

            $this->addFlash('success', sprintf('Le projet %s a été créé: vous en êtes le chef de projet.', $projet->getNom()));

            return $this->redirectToRoute('app_gestion_projets');
        }

        // Ajout de membre : les erreurs de garde sont ajoutées avant le premier
        // isValid() (le résultat est en cache).
        foreach ($forms as $id => $formsLigne) {
            if (isset($formsLigne['membre_ajouter']) && $formsLigne['membre_ajouter']->isSubmitted()) {
                $this->gardeAjoutMembre($formsLigne['membre_ajouter'], $id, $this->valeurCompteSoumise($request, $id), $userRepository, $membreProjetRepository);
            }
        }

        // Une seule action par requête : PRG + flash vert.
        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                if (!$form->isSubmitted()) {
                    continue;
                }

                // Formulaires construits sur la liste du dessus : un POST
                // périmé (projet supprimé) n'a pas de formulaire ici.
                $cible = $projetParId[$id];

                // Autorisation avant toute validation : un membre non chef est
                // refusé (403), quel que soit le jeton soumis.
                if (!$projetService->peutGerer($cible, $user)) {
                    throw $this->createAccessDeniedException();
                }

                if (!$form->isValid() || !$this->datesCoherentes($form)) {
                    return $this->reRenduErreurs($this->vues($creer, $forms), $this->modaleDuType($type, $id), $actifs, $archives, $user, $projetService, $rolesProjet, $stats, $membresParProjet, $invitationsParProjet);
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

                        $this->addFlash('success', sprintf('%s a été ajouté au projet %s en tant que %s.', $utilisateur->getPrenom().' '.$utilisateur->getNom(), $nomAvant, $this->libelleRole($role)));

                        return $this->redirectToRoute('app_gestion_projets');
                    }

                    [$sousType, $idUtilisateur] = $this->identiteMembre($type);
                    $membre = $membreProjetRepository->findMembre($id, $idUtilisateur);

                    // POST périmé (membre retiré depuis le rendu) : ignoré silencieusement.
                    if (null === $membre) {
                        continue;
                    }

                    $nomMembre = $membre->getUtilisateur()->getPrenom().' '.$membre->getUtilisateur()->getNom();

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

                    return $this->redirectToRoute('app_gestion_projets');
                }

                if ('inviter' === $type) {
                    $email = trim((string) $form->get('email')->getData());
                    $role = (string) $form->get('role')->getData();

                    try {
                        $invitationService->inviter($cible, $user, $email, $role);
                    } catch (InvitationActionException $exception) {
                        if ($exception->estEchecEnvoi()) {
                            // Échec du mailer : pas de ligne, envoi renvoyable.
                            $this->addFlash('warning', $exception->getMessage());

                            return $this->redirectToRoute('app_gestion_projets');
                        }

                        // Garde du service (déjà invitée, déjà membre) : erreur
                        // sur le formulaire, re-rendu en 422 sans action.
                        $form->addError(new FormError($exception->getMessage()));

                        return $this->reRenduErreurs($this->vues($creer, $forms), $this->modaleDuType($type, $id), $actifs, $archives, $user, $projetService, $rolesProjet, $stats, $membresParProjet, $invitationsParProjet);
                    }

                    $this->addFlash('success', sprintf("L'invitation a été envoyée à %s (rôle: %s).", $email, $this->libelleRole($role)));

                    return $this->redirectToRoute('app_gestion_projets');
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
                        $form->get('fenetre')->getData(),
                    ),
                    'archive' => $cible->isArchive()
                        ? $projetService->dearchiver($cible)
                        : $projetService->archiver($cible),
                    'supprimer' => $tachesSupprimees = $projetService->supprimer($cible),
                };

                $this->addFlash('success', match ($type) {
                    'modifier' => sprintf('Le projet %s a été modifié.', $nomAvant),
                    'archive' => $cible->isArchive()
                        ? sprintf('Le projet %s a été archivé.', $nomAvant)
                        : sprintf('Le projet %s a été déarchivé.', $nomAvant),
                    default => match ($tachesSupprimees) {
                        0 => sprintf('Le projet %s a été supprimé.', $nomAvant),
                        1 => sprintf('Le projet %s a été supprimé, ainsi que sa tâche.', $nomAvant),
                        default => sprintf('Le projet %s a été supprimé, ainsi que ses %d tâches.', $nomAvant, $tachesSupprimees),
                    },
                });

                return $this->redirectToRoute('app_gestion_projets');
            }
        }

        return $this->render('projets/index.html.twig', [
            'actifs' => $actifs,
            'archives' => $archives,
            'forms' => $this->vues($creer, $forms),
            'gerables' => $this->idsGerables($actifs, $archives, $user, $projetService),
            'rolesProjet' => $rolesProjet,
            'stats' => $stats,
            'membres' => $membresParProjet,
            'invitations' => $invitationsParProjet,
        ]);
    }

    /**
     * Modale à rouvrir lors du re-rendu 422 (layout), null si le formulaire
     * est hors modale.
     */
    private function modaleDuType(string $type, int $projetId): ?string
    {
        return match (true) {
            'modifier' === $type => 'modifier-'.$projetId,
            'supprimer' === $type => 'supprimer-'.$projetId,
            'inviter' === $type || str_starts_with($type, 'membre_') => 'membres-'.$projetId,
            default => null,
        };
    }

    /**
     * Libellés du rôle par projet : le libellé est la clé, la valeur soumise
     * est le rôle stocké dans membre_projet.role / invitation_projet.role.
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
        $valeur = \is_array($donnees) ? ($donnees['utilisateur'] ?? '') : '';

        // Valeur forgée en tableau : traitée comme vide (pas de cast Array-to-string).
        return \is_scalar($valeur) ? (string) $valeur : '';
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
            $champ->addError(new FormError(sprintf('%s est déjà membre du projet.', $utilisateur->getPrenom().' '.$utilisateur->getNom())));
        }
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
     * Fenêtre d'alerte échéance du projet (heures, 1-720) : le champ est
     * obligatoire, la borne est vérifiée ici (le service n'en redécline pas).
     *
     * @return array<string, mixed>
     */
    private function optionsFenetre(int $defaut): array
    {
        return [
            'label' => "Fenêtre d'alerte échéance (heures)",
            'data' => $defaut,
            'help' => 'Heures avant l\'échéance auxquelles le responsable est alerté (1 à 720).',
            'constraints' => [
                new Range(min: 1, max: 720, notInRangeMessage: 'La fenêtre doit être comprise entre 1 et 720 heures.'),
            ],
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
     * postérieur à la fin prévue, erreur lisible re-rendue en 422.
     */
    private function datesCoherentes(Form $form): bool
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
     * Ids des projets que le compte gère (boutons affichés dans le template).
     *
     * @return list<int>
     */
    private function idsGerables(array $actifs, array $archives, Utilisateur $user, ProjetService $projetService): array
    {
        $ids = [];
        foreach (array_merge($actifs, $archives) as $projet) {
            if ($projetService->peutGerer($projet, $user)) {
                $ids[] = $projet->getId();
            }
        }

        return $ids;
    }

    /**
     * @param array<int, array<string, Form>> $forms
     *
     * @return array<int|string, array<string, FormView>>
     */
    private function vues(Form $creer, array $forms): array
    {
        $vues = ['creer' => $creer->createView()];
        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                $vues[$id][$type] = $form->createView();
            }
        }

        return $vues;
    }

    /**
     * Soumission invalide (champs ou jeton CSRF) : re-rendu des erreurs en 422,
     * Turbo ignore le corps d'une réponse 200 sans redirection.
     *
     * @param array<int|string, array<string, FormView>> $vues
     * @param list<Projet> $actifs
     * @param list<Projet> $archives
     * @param array<int, array<string, mixed>> $stats
     * @param array<int, list<MembreProjet>> $membres
     * @param array<int, list<InvitationProjet>> $invitations
     */
    private function reRenduErreurs(array $vues, ?string $modaleOuverte, array $actifs, array $archives, Utilisateur $user, ProjetService $projetService, array $rolesProjet, array $stats, array $membres, array $invitations): Response
    {
        $reponse = $this->render('projets/index.html.twig', [
            'actifs' => $actifs,
            'archives' => $archives,
            'forms' => $vues,
            'gerables' => $this->idsGerables($actifs, $archives, $user, $projetService),
            'rolesProjet' => $rolesProjet,
            'stats' => $stats,
            'membres' => $membres,
            'invitations' => $invitations,
            'modalOuverte' => $modaleOuverte,
        ]);
        $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

        return $reponse;
    }
}
