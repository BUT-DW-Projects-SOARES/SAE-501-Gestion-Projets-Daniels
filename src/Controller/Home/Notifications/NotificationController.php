<?php

namespace App\Controller\Home\Notifications;

use App\Entity\Notification;
use App\Entity\PreferenceNotification;
use App\Entity\Utilisateur;
use App\Repository\NotificationRepository;
use App\Repository\PreferenceNotificationRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Form;
use Symfony\Component\Form\FormView;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Validator\Constraints\Range;

/**
 * Page de consultation des notifications (/home/notifications): liste
 * antéchronologique du seul compte connecté, marquage lu, préférences par
 * événement et override de la fenêtre d'alerte.
 */
final class NotificationController extends AbstractController
{
    #[Route('/home/notifications', name: 'app_notifications')]
    public function index(
        Request $request,
        NotificationRepository $notificationRepository,
        PreferenceNotificationRepository $preferenceRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            throw $this->createAccessDeniedException();
        }

        $notifications = $notificationRepository->findUtilisateur($user->getId());
        $factory = $this->container->get('form.factory');

        // allow_extra_fields : un champ "action" falsifié est ignoré, l'action
        // vient de l'identité du formulaire soumis.
        $options = ['csrf_field_name' => '_csrf_token', 'allow_extra_fields' => true];

        // Un formulaire par ligne non lue (identité = notification_lue_{id}).
        $formsLue = [];

        foreach ($notifications as $notification) {
            if ($notification->isLue()) {
                continue;
            }

            $formsLue[$notification->getId()] = $factory
                ->createNamedBuilder('notification_lue_'.$notification->getId(), FormType::class, null, $options)
                ->getForm();
        }

        $forms = [
            'toutLu' => $factory
                ->createNamedBuilder('notifications_tout_lu', FormType::class, null, $options)
                ->getForm(),
            'purge' => $factory
                ->createNamedBuilder('notifications_purge', FormType::class, null, $options)
                ->getForm(),
            'preferences' => $this->formPreferences($factory, $user, $preferenceRepository, $options),
        ];

        foreach (array_merge($formsLue, $forms) as $form) {
            $form->handleRequest($request);
        }

        // Une action par requête : PRG + flash vert.
        foreach ($formsLue as $id => $form) {
            if ($form->isSubmitted()) {
                if ($form->isValid()) {
                    $notificationRepository->marquerLue($id, $user->getId());
                    $this->addFlash('success', 'La notification a été marquée comme lue.');

                    return $this->redirectToRoute('app_notifications');
                }

                return $this->reRenduErreurs($notifications, $this->vues($formsLue, $forms));
            }
        }

        if ($forms['toutLu']->isSubmitted()) {
            if ($forms['toutLu']->isValid()) {
                $marquees = $notificationRepository->marquerLuesUtilisateur($user->getId());
                $this->addFlash('success', sprintf('%d notification(s) marquée(s) comme lue(s).', $marquees));

                return $this->redirectToRoute('app_notifications');
            }

            return $this->reRenduErreurs($notifications, $this->vues($formsLue, $forms));
        }

        if ($forms['purge']->isSubmitted()) {
            if ($forms['purge']->isValid()) {
                $supprimees = $notificationRepository->supprimerHistoriqueUtilisateur($user->getId());
                $this->addFlash('success', sprintf('%d notification(s) supprimée(s).', $supprimees));

                return $this->redirectToRoute('app_notifications');
            }

            return $this->reRenduErreurs($notifications, $this->vues($formsLue, $forms));
        }

        if ($forms['preferences']->isSubmitted()) {
            if (!$forms['preferences']->isValid()) {
                return $this->reRenduErreurs($notifications, $this->vues($formsLue, $forms));
            }

            $this->enregistrerPreferences($forms['preferences'], $user, $preferenceRepository, $entityManager);
            $this->addFlash('success', 'Vos préférences de notification ont été enregistrées.');

            return $this->redirectToRoute('app_notifications');
        }

        return $this->render('notifications/index.html.twig', [
            'notifications' => $notifications,
            'forms' => $this->vues($formsLue, $forms),
        ]);
    }

    /**
     * Formulaire préférences : canal par événement (les_deux / in_app / email /
     * off) + override de la fenêtre d'alerte (vide = suivre le projet, 1-720 h).
     */
    private function formPreferences(
        \Symfony\Component\Form\FormFactoryInterface $factory,
        Utilisateur $user,
        PreferenceNotificationRepository $preferenceRepository,
        array $options,
    ): Form {
        $canalAttribution = $preferenceRepository->findOneUtilisateurType($user->getId(), PreferenceNotification::EVENEMENT_ATTRIBUTION);
        $canalEcheance = $preferenceRepository->findOneUtilisateurType($user->getId(), PreferenceNotification::EVENEMENT_ECHEANCE);

        return $factory
            ->createNamedBuilder('notifications_preferences', FormType::class, null, $options)
            ->add('canalAttribution', ChoiceType::class, [
                'label' => 'Quand une tâche m\'est attribuée',
                'choices' => $this->choixCanaux(),
                'data' => $this->canalSoumis($canalAttribution),
                'invalid_message' => 'Canal invalide.',
            ])
            ->add('canalEcheance', ChoiceType::class, [
                'label' => 'En cas d\'échéance de ma tâche',
                'choices' => $this->choixCanaux(),
                'data' => $this->canalSoumis($canalEcheance),
                'invalid_message' => 'Canal invalide.',
            ])
            ->add('fenetre', IntegerType::class, [
                'label' => 'Fenêtre d\'alerte personnelle (heures)',
                'required' => false,
                'data' => $user->getNotificationFenetreHeures(),
                'constraints' => [
                    new Range(min: 1, max: 720, notInRangeMessage: 'La fenêtre doit être comprise entre 1 et 720 heures.'),
                ],
            ])
            ->getForm();
    }

    /**
     * Libellés des canaux : off est stocké actif = 0 (le canal n'a alors plus
     * d'importance, les_deux est conservé en base).
     *
     * @return array<string, string>
     */
    private function choixCanaux(): array
    {
        return [
            'Les deux (in-app + e-mail)' => PreferenceNotification::CANAL_DES_DEUX,
            'Uniquement in-app' => PreferenceNotification::CANAL_IN_APP,
            'Uniquement e-mail' => PreferenceNotification::CANAL_EMAIL,
            'Off' => 'off',
        ];
    }

    /**
     * Valeur soumise du canal : off si la préférence est coupée, sinon le canal
     * stocké ; sans ligne (défaut) les_deux.
     */
    private function canalSoumis(?PreferenceNotification $ligne): string
    {
        if (null === $ligne) {
            return PreferenceNotification::CANAL_DES_DEUX;
        }

        return $ligne->isActif() ? $ligne->getCanal() : 'off';
    }

    /**
     * Upsert des deux lignes de préférence + override de la fenêtre du compte
     * (vide = NULL = suivre le projet).
     */
    private function enregistrerPreferences(
        Form $form,
        Utilisateur $user,
        PreferenceNotificationRepository $preferenceRepository,
        EntityManagerInterface $entityManager,
    ): void {
        $evenements = [
            PreferenceNotification::EVENEMENT_ATTRIBUTION => 'canalAttribution',
            PreferenceNotification::EVENEMENT_ECHEANCE => 'canalEcheance',
        ];

        foreach ($evenements as $evenement => $champ) {
            $valeur = (string) $form->get($champ)->getData();
            $actif = 'off' !== $valeur;
            $ligne = $preferenceRepository->findOneUtilisateurType($user->getId(), $evenement);

            if (null === $ligne) {
                $ligne = new PreferenceNotification();
                $ligne->setUtilisateur($user);
                $ligne->setTypeEvenement($evenement);
                $entityManager->persist($ligne);
            }

            $ligne->setActif($actif);
            $ligne->setCanal($actif ? $valeur : PreferenceNotification::CANAL_DES_DEUX);
        }

        $user->setNotificationFenetreHeures($form->get('fenetre')->getData());
        $entityManager->flush();
    }

    /**
     * Soumission invalide (canal ou hors bornes) : re-rendu des erreurs en 422,
     * rien n'est écrit, Turbo ignore le corps d'une réponse 200 sans redirection.
     *
     * @param list<Notification> $notifications
     */
    private function reRenduErreurs(array $notifications, array $vues): Response
    {
        $reponse = $this->render('notifications/index.html.twig', [
            'notifications' => $notifications,
            'forms' => $vues,
        ]);
        $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

        return $reponse;
    }

    /**
     * @param array<int, Form> $formsLue
     * @param array<string, Form> $forms
     *
     * @return array{toutLu: FormView, purge: FormView, preferences: FormView, lue: array<int, FormView>}
     */
    private function vues(array $formsLue, array $forms): array
    {
        $vues = ['lue' => []];

        foreach ($formsLue as $id => $form) {
            $vues['lue'][$id] = $form->createView();
        }

        $vues['toutLu'] = $forms['toutLu']->createView();
        $vues['purge'] = $forms['purge']->createView();
        $vues['preferences'] = $forms['preferences']->createView();

        return $vues;
    }
}
