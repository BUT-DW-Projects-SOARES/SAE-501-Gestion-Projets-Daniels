<?php

namespace App\Controller;

use App\Entity\Projet;
use App\Entity\Utilisateur;
use App\Repository\ProjetRepository;
use App\Service\ProjetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\DateType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormError;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\Constraints\Regex;

/**
 * CRUD des projets (/home/gestion-projets) : création ouverte (créateur =
 * chef), les autres actions gardées par chef_projet ou admin, déduites du
 * formulaire soumis.
 */
final class ProjetsController extends AbstractController
{
    #[Route('/home/gestion-projets', name: 'app_gestion_projets')]
    public function index(Request $request, ProjetRepository $projetRepository, ProjetService $projetService): Response
    {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        // Autorisation avant toute validation : un POST sur un projet non géré
        // est refusé (403), même si le projet est invisible dans la liste.
        if ('POST' === $request->getMethod()) {
            foreach (array_keys($request->request->all()) as $nom) {
                if (preg_match('/^projet_(\d+)_(modifier|archive|supprimer)$/', (string) $nom, $matches) && is_numeric($matches[1])) {
                    $projet = $projetRepository->find((int) $matches[1]);

                    if (null !== $projet && !$projetService->peutGerer($projet, $user)) {
                        throw $this->createAccessDeniedException();
                    }
                }
            }
        }

        $estAdmin = in_array(Utilisateur::ROLE_ADMIN, $user->getRoles(), true);

        // Role par projet (membre_projet) pour les badges : jamais pour l'admin.
        $rolesProjet = $estAdmin ? [] : $projetRepository->findRolesUtilisateur($user->getId());
        $tri = ['dateCreation' => 'DESC', 'id' => 'DESC'];

        // Visibilité totale de l'admin, sinon ses projets (créateur ou membre).
        $actifs = $estAdmin
            ? $projetRepository->findBy(['archive' => false], $tri)
            : $projetRepository->findUtilisateur($user->getId(), false);
        $archives = $estAdmin
            ? $projetRepository->findBy(['archive' => true], $tri)
            : $projetRepository->findUtilisateur($user->getId(), true);

        $factory = $this->container->get('form.factory');

        // allow_extra_fields : un champ " action " falsifié est ignoré,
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

        // Formulaires de toutes les lignes visibles : un POST forgé par un
        // non-gestionnaire doit pouvoir être refusé (403), pas ignoré.
        $forms = [];
        $projetParId = [];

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
                ->getForm();

            // Archiver/déarchiver est déduit de l'état du projet.
            $forms[$id]['archive'] = $factory
                ->createNamedBuilder('projet_' . $id . '_archive', FormType::class, null, $options)
                ->getForm();

            // Suppression en cascade : la confirmation est le clic dans la modale du template.
            $forms[$id]['supprimer'] = $factory
                ->createNamedBuilder('projet_' . $id . '_supprimer', FormType::class, null, $options)
                ->getForm();
        }

        $creer->handleRequest($request);
        foreach ($forms as $formsLigne) {
            foreach ($formsLigne as $form) {
                $form->handleRequest($request);
            }
        }

        if ($creer->isSubmitted()) {
            if (!$creer->isValid() || !$this->datesCoherentes($creer)) {
                return $this->reRenduErreurs($this->vues($creer, $forms), $actifs, $archives, $user, $projetService, $rolesProjet);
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

        foreach ($forms as $id => $formsLigne) {
            foreach ($formsLigne as $type => $form) {
                if (!$form->isSubmitted()) {
                    continue;
                }

                // Formes construites sur la liste du dessus : un POST périmé
                // (projet supprimé depuis le rendu) n'a pas de formulaire ici.
                $cible = $projetParId[$id];

                // Autorisation avant toute validation : un membre non chef est
                // refusé (403), quel que soit le jeton soumis.
                if (!$projetService->peutGerer($cible, $user)) {
                    throw $this->createAccessDeniedException();
                }

                if (!$form->isValid() || !$this->datesCoherentes($form)) {
                    return $this->reRenduErreurs($this->vues($creer, $forms), $actifs, $archives, $user, $projetService, $rolesProjet);
                }

                $nomAvant = $cible->getNom();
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
        ]);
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
     */
    private function reRenduErreurs(array $vues, array $actifs, array $archives, Utilisateur $user, ProjetService $projetService, array $rolesProjet): Response
    {
        $reponse = $this->render('projets/index.html.twig', [
            'actifs' => $actifs,
            'archives' => $archives,
            'forms' => $vues,
            'gerables' => $this->idsGerables($actifs, $archives, $user, $projetService),
            'rolesProjet' => $rolesProjet,
        ]);
        $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

        return $reponse;
    }
}
