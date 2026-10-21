<?php

namespace App\Controller\Home\Invitation;

use App\Controller\Trait\CsrfSansVerrouTrait;
use App\Entity\InvitationProjet;
use App\Entity\Utilisateur;
use App\Repository\InvitationProjetRepository;
use App\Service\Invitation\InvitationActionException;
use App\Service\Invitation\InvitationService;
use App\Service\Projet\ProjetService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Acceptation d'une invitation par e-mail (/invitation/{token}) : route
 * publique comme /valider/{token}, le jeton est re-vérifié au POST.
 */
final class InvitationController extends AbstractController
{
    use CsrfSansVerrouTrait;

    #[Route('/invitation/{token}', name: 'app_invitation_accept')]
    public function accept(
        string $token,
        Request $request,
        InvitationProjetRepository $invitationRepository,
        InvitationService $invitationService,
    ): Response {
        $invitation = $invitationRepository->findOneByToken($token);
        $user = $this->getUser();
        $user = $user instanceof Utilisateur ? $user : null;

        if ('POST' === $request->getMethod()) {
            // CSRF stateless (token id "submit", cf. config/packages/csrf.yaml),
            // sans le verrou de session (flux par lien e-mail).
            if (!$this->estCsrfValide($request, (string) $request->request->get('_csrf_token'))) {
                return $this->refus422('Le jeton CSRF est invalide. Veuillez renvoyer le formulaire.');
            }

            // Refus re-vérifié au POST : rien n'est écrit, re-rendu en 422.
            if (null !== $invitation && InvitationProjet::STATUT_EN_ATTENTE !== $invitation->getStatut()) {
                return $this->refus422('Cette invitation a déjà été utilisée.');
            }

            if (null !== $invitation && $invitation->getDateExpiration() < new \DateTimeImmutable()) {
                return $this->refus422("L'invitation est expirée.");
            }

            if (null === $invitation) {
                return $this->refus422('Cette invitation est invalide, expirée ou déjà utilisée.');
            }

            if (null === $user) {
                return $this->refus422("Connectez-vous pour accepter l'invitation.");
            }

            if (0 !== strcasecmp($user->getEmail(), $invitation->getEmailInvite())) {
                return $this->refus422('Cette invitation a été envoyée à une autre adresse e-mail.');
            }

            try {
                $invitationService->accepter($invitation, $user);
            } catch (InvitationActionException $exception) {
                return $this->refus422($exception->getMessage());
            }

            $this->addFlash('success', sprintf('Vous avez rejoint le projet %s en tant que %s.', $invitation->getProjet()->getNom(), $this->libelleRole($invitation->getRole())));

            return $this->redirectToRoute('app_dashboard_projet', ['id' => $invitation->getProjet()->getId()]);
        }

        if (null === $invitation) {
            return $this->render('invitation/accept.html.twig', [
                'mode' => 'refus',
                'message' => 'Cette invitation est invalide, expirée ou déjà utilisée.',
            ]);
        }

        if (InvitationProjet::STATUT_EN_ATTENTE !== $invitation->getStatut()) {
            return $this->render('invitation/accept.html.twig', [
                'mode' => 'refus',
                'message' => 'Cette invitation a déjà été utilisée.',
            ]);
        }

        if ($invitation->getDateExpiration() < new \DateTimeImmutable()) {
            // Jeton expiré : refusé à l'accès, sans purge de la ligne.
            return $this->render('invitation/accept.html.twig', [
                'mode' => 'refus',
                'message' => "L'invitation est expirée.",
            ]);
        }

        if (null === $user) {
            return $this->render('invitation/accept.html.twig', [
                'mode' => 'non_connecte',
                'emailInvite' => $invitation->getEmailInvite(),
                'projetNom' => $invitation->getProjet()->getNom(),
                'roleLibelle' => $this->libelleRole($invitation->getRole()),
            ]);
        }

        // Un compte sous une autre adresse ne peut pas accepter.
        if (0 !== strcasecmp($user->getEmail(), $invitation->getEmailInvite())) {
            throw $this->createAccessDeniedException('Cette invitation a été envoyée à une autre adresse e-mail.');
        }

        return $this->render('invitation/accept.html.twig', [
            'mode' => 'accepter',
            'token' => $token,
            'emailInvite' => $invitation->getEmailInvite(),
            'projetNom' => $invitation->getProjet()->getNom(),
            'roleLibelle' => $this->libelleRole($invitation->getRole()),
        ]);
    }

    private function refus422(string $message): Response
    {
        $reponse = $this->render('invitation/accept.html.twig', [
            'mode' => 'refus',
            'message' => $message,
        ]);
        $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

        return $reponse;
    }

    private function libelleRole(string $role): string
    {
        return ProjetService::ROLE_CHEF_PROJET === $role ? 'chef de projet' : 'membre';
    }
}
