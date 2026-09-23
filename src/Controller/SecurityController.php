<?php

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Repository\UtilisateurRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Connexion / inscription / déconnexion (parcours utilisateur n°1 du CDC).
 *
 * L'authentification est portée par le firewall « main » de
 * config/packages/security.yaml (form_login + provider entité) :
 * le POST de /connexion est traité par Symfony, cette action ne fait
 * qu'afficher le formulaire (GET) et centraliser l'erreur éventuelle.
 */
final class SecurityController extends AbstractController
{
    #[Route('/connexion', name: 'app_security_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        // Déjà connecté : pas de raison de redonner le formulaire.
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/login.html.twig', [
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'last_username' => $authenticationUtils->getLastUsername(),
        ]);
    }

    /**
     * Inscription : création du compte, puis connexion immédiate du
     * nouvel utilisateur (token post-authentification mis en session).
     *
     * Tout compte créé reçoit le rôle membre : « chef de projet » et
     * « admin » s'acquièrent ensuite dans l'application — un utilisateur
     * ne doit pas pouvoir s'auto-attribuer un rôle supérieur (top 10
     * OWASP, « Broken Access Control »).
     */
    #[Route('/inscription', name: 'app_security_register')]
    public function register(
        Request $request,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $entityManager,
        UtilisateurRepository $userRepository,
    ): Response {
        // Déjà connecté : pas besoin d'ouvrir un autre compte.
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        $user = new Utilisateur();

        // Formulaire racine sans nom (name « ») : les champs sont soumis
        // sans préfixe (email, prenom, …), ce qui correspond au HTML de la
        // page d'inscription. Le champ CSRF reprend la convention de
        // l'application (champ « _csrf_token », token id « submit » —
        // cf. config/packages/csrf.yaml).
        $form = $this->container->get('form.factory')
            ->createNamedBuilder('', FormType::class, $user, ['csrf_field_name' => '_csrf_token'])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                // Les erreurs restent sur le champ (affichage inline),
                // sans remonter dans l'alerte globale du formulaire.
                'error_bubbling' => false,
                'constraints' => [
                    new NotBlank(message: 'Saisissez votre adresse e-mail.'),
                ],
            ])
            ->add('prenom', null, [
                'label' => 'Prénom',
                'error_bubbling' => false,
                'constraints' => [
                    new NotBlank(message: 'Saisissez votre prénom.'),
                    new Length(max: 100, maxMessage: 'Le prénom ne peut pas dépasser {{ limit }} caractères.'),
                ],
            ])
            ->add('nom', null, [
                'label' => 'Nom',
                'error_bubbling' => false,
                'constraints' => [
                    new NotBlank(message: 'Saisissez votre nom.'),
                    new Length(max: 100, maxMessage: 'Le nom ne peut pas dépasser {{ limit }} caractères.'),
                ],
            ])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'mapped' => false,
                'invalid_message' => 'Les deux mots de passe doivent être identiques.',
                'required' => true,
                'first_options' => [
                    'label' => 'Mot de passe',
                    'error_bubbling' => false,
                    'constraints' => [new Length(min: 8, minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')],
                ],
                'second_options' => [
                    'label' => 'Répéter le mot de passe',
                    'error_bubbling' => false,
                    'constraints' => [new Length(min: 8, minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')],
                ],
            ])
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $userRepository->findOneByEmail($user->getEmail())) {
                $form->addError(new FormError('Cette adresse e-mail est déjà utilisée.'));
            } else {
                // Le RepeatedType « plainPassword » rend la valeur unique
                // (les deux champs sont vérifiés identiques par son transformeur).
                $plainPassword = $form->get('plainPassword')->getData();

                $user
                    ->setMotDePasse($passwordHasher->hashPassword($user, $plainPassword))
                    ->setRoles([Utilisateur::ROLE_MEMBRE])
                    ->setDateInscription(new \DateTimeImmutable());

                $entityManager->persist($user);
                $entityManager->flush();

                // Connexion immédiate du nouveau compte : le token est
                // enregistré dans le TokenStorage et conservé en session
                // par le ContextListener du firewall « main » (à la
                // réponse). L'appel à getUser() en haut d'action garantit
                // que le firewall s'exécute sur cette requête.
                $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
                $this->container->get('security.token_storage')->setToken($token);

                return $this->redirectToRoute('app_home');
            }
        }

        return $this->render('security/register.html.twig', ['form' => $form->createView()]);
    }

    #[Route('/deconnexion', name: 'app_security_logout')]
    public function logout(): void
    {
        // Intercepté par le firewall (logout: path app_security_logout) :
        // ce code n'est jamais exécuté.
        throw new \LogicException('La déconnexion est gérée par le firewall Symfony.');
    }
}
