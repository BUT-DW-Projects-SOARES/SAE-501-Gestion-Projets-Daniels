<?php

namespace App\Controller\Security;

use App\Controller\Trait\CsrfSansVerrouTrait;
use App\Entity\Utilisateur;
use App\Repository\ParametreRepository;
use App\Repository\UtilisateurRepository;
use App\Service\Admin\AdminConfigService;
use App\Service\Admin\AdminUserService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Form\Extension\Core\Type\EmailType;
use Symfony\Component\Form\Extension\Core\Type\FormType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\RepeatedType;
use Symfony\Component\Form\FormError;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;
use Symfony\Component\Validator\Constraints\Email;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Constraints\NotBlank;

/**
 * Connexion, inscription et déconnexion; le POST /connexion est géré par
 * le firewall, les comptes non validés restent confinés sur leur page d'attente.
 */
final class SecurityController extends AbstractController
{
    use CsrfSansVerrouTrait;

    /**
     * Clés des réglages de validation (table "parametre"), lues ici avec leurs défauts.
     */
    private const CLE_VALIDATION_DELAI_JOURS = 'validation_delai_jours';
    private const CLE_VALIDATION_RENVOI_COOLDOWN = 'validation_renvoi_cooldown';

    /** Délai de validation par défaut : 14 jours à partir de l'inscription. */
    private const VALIDATION_DELAI_DEFAUT = 14;

    /** Cooldown anti-spam entre deux renvois par défaut : 60 secondes. */
    private const VALIDATION_RENVOI_COOLDOWN_DEFAUT = 60;
    #[Route('/connexion', name: 'app_security_login')]
    public function login(AuthenticationUtils $authenticationUtils): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('security/login.html.twig', [
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'last_username' => $authenticationUtils->getLastUsername(),
        ]);
    }

    /**
     * Inscription en compte non validé, validation par lien unique.
     * Le rôle par défaut empêche l'auto-promotion (top 10 OWASP).
     */
    #[Route('/inscription', name: 'app_security_register')]
    public function register(
        Request $request,
        UserPasswordHasherInterface $passwordHasher,
        EntityManagerInterface $entityManager,
        UtilisateurRepository $userRepository,
        AdminConfigService $config,
        ParametreRepository $parametreRepository,
        MailerInterface $mailer,
        UrlGeneratorInterface $urlGenerator,
    ): Response {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        $user = new Utilisateur();

        // Formulaire racine sans nom : les champs partent sans préfixe,
        // comme dans le HTML; token CSRF "submit" (cf. csrf.yaml).
        $form = $this->container->get('form.factory')
            ->createNamedBuilder('', FormType::class, $user, ['csrf_field_name' => '_csrf_token'])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                // Format contrôlé explicitement (formulaire "novalidate"),
                // erreurs affichées en inline sur le champ.
                'error_bubbling' => false,
                'constraints' => [
                    new NotBlank(message: 'Saisissez votre adresse e-mail.'),
                    new Email(message: "L'adresse e-mail n'est pas valide."),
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
                // NotBlank explicite : "required" seul ne suffit pas
                // (Length tolère le vide), un mot de passe vide casse en 500.
                'constraints' => [new NotBlank(message: 'Saisissez votre mot de passe.')],
                'first_options' => [
                    'label' => 'Mot de passe',
                    'error_bubbling' => false,
                    'constraints' => [new Length(min: $config->effectivePasswordMinLength(), minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')],
                ],
                'second_options' => [
                    'label' => 'Répéter le mot de passe',
                    'error_bubbling' => false,
                    'constraints' => [new Length(min: $config->effectivePasswordMinLength(), minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')],
                ],
            ])
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            if (null !== $userRepository->findOneByEmail($user->getEmail())) {
                $form->addError(new FormError('Cette adresse e-mail est déjà utilisée.'));
            } else {
                $plainPassword = $form->get('plainPassword')->getData();

                $maintenant = new \DateTimeImmutable();

                $user
                    ->setMotDePasse($passwordHasher->hashPassword($user, $plainPassword))
                    ->setRoles([$config->effectiveDefaultRegisterRole()])
                    ->setDateInscription($maintenant)
                    // Compte non validé : validation par le lien e-mail, usage unique.
                    ->setValide(false)
                    ->setTokenValidation(bin2hex(random_bytes(32)))
                    // Délai fixé à l'inscription, jamais prolongé par un renvoi.
                    ->setDateValidationExpiration($maintenant->modify(sprintf('+%d days', $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_DELAI_JOURS, self::VALIDATION_DELAI_DEFAUT))));

                $entityManager->persist($user);
                $entityManager->flush();

                // Connexion immédiate : token mis en session par le firewall
                // "main"; le compte non validé reste confiné sur sa page.
                $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
                $this->container->get('security.token_storage')->setToken($token);

                if ($this->envoyerEmailValidation($user, (string) $user->getTokenValidation(), $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_DELAI_JOURS, self::VALIDATION_DELAI_DEFAUT), $mailer, $urlGenerator, $config)) {
                    $this->addFlash('success', sprintf("Un e-mail de validation vient d'être envoyé à %s. Cliquez sur le lien qu'il contient pour activer votre compte.", $user->getEmail()));
                } else {
                    // Échec du mailer : le compte reste non validé, réessayer via "Renvoyer".
                    $this->addFlash('warning', "Le compte a bien été créé mais l'e-mail de validation n'a pas pu être envoyé. Utilisez \"Renvoyer\" pour réessayer.");
                }

                return $this->redirectToRoute('app_security_waiting_validation');
            }
        }

        if ($form->isSubmitted()) {
            // Remontée en 422 : Turbo jette la réponse 200 d'une soumission
            // non GET sans redirection, l'erreur serait invisible.
            $reponse = $this->render('security/register.html.twig', ['form' => $form->createView()]);
            $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $reponse;
        }

        return $this->render('security/register.html.twig', ['form' => $form->createView()]);
    }

    /**
     * Page d'attente, seule page accessible à un compte non validé
     * (confinement); hors session, simple rappel.
     */
    #[Route('/attente-validation', name: 'app_security_waiting_validation')]
    public function waitingValidation(): Response
    {
        $user = $this->getUser();

        if ($user instanceof Utilisateur && $user->isValide()) {
            return $this->redirectToRoute('app_dashboard');
        }

        return $this->render('security/waiting_validation.html.twig', [
            'user' => $user instanceof Utilisateur ? $user : null,
        ]);
    }

    /**
     * Lien /valider/{token} : valide le compte (usage unique, connexion
     * immédiate); hors délai, purge du compte sans validation.
     */
    #[Route('/valider/{token}', name: 'app_security_validate', methods: ['GET'])]
    public function validate(
        string $token,
        UtilisateurRepository $userRepository,
        EntityManagerInterface $entityManager,
    ): Response {
        $user = $userRepository->findOneBy(['tokenValidation' => $token]);
        $connecte = $this->getUser();

        if (null === $user) {
            $this->addFlash('danger', 'Ce lien de validation est invalide, expiré ou déjà utilisé.');

            return $this->redirectToRoute($connecte instanceof Utilisateur && $connecte->isValide() ? 'app_dashboard' : 'app_security_waiting_validation');
        }

        // Délai expiré : purge à l'accès, secours de la purge planifiée.
        if (null !== $user->getDateValidationExpiration() && $user->getDateValidationExpiration() < new \DateTimeImmutable()) {
            $entityManager->remove($user);
            $entityManager->flush();

            $this->addFlash('warning', 'Le délai de validation a expiré: le compte a été supprimé. Inscrivez-vous à nouveau.');

            return $this->redirectToRoute($connecte instanceof Utilisateur && $connecte->isValide() ? 'app_dashboard' : 'app_security_register');
        }

        $user
            ->setValide(true)
            ->setDateValidation(new \DateTimeImmutable())
            ->setTokenValidation(null);

        $entityManager->flush();

        // Connexion immédiate du compte validé, idem inscription.
        $this->container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $this->addFlash('success', 'Votre compte est validé, bienvenue !');

        return $this->redirectToRoute('app_dashboard');
    }

    /**
     * "Renvoyer" : nouveau token (l'ancien lien est mort), délai jamais
     * prolongé, refus si le cooldown anti-spam n'est pas écoulé.
     */
    #[Route('/renvoyer-validation', name: 'app_security_resend_validation', methods: ['POST'])]
    public function resendValidation(
        Request $request,
        EntityManagerInterface $entityManager,
        AdminConfigService $config,
        ParametreRepository $parametreRepository,
        MailerInterface $mailer,
        UrlGeneratorInterface $urlGenerator,
    ): Response {
        $user = $this->getUser();

        if (!$user instanceof Utilisateur) {
            return $this->redirectToRoute('app_security_login');
        }

        if ($user->isValide()) {
            return $this->redirectToRoute('app_dashboard');
        }

        // CSRF stateless (token id "submit", cf. config/packages/csrf.yaml),
        // sans le verrou de session (flux par lien e-mail).
        if (!$this->estCsrfValide($request, (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $cooldown = $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_RENVOI_COOLDOWN, self::VALIDATION_RENVOI_COOLDOWN_DEFAUT);
        $dernierRenvoi = $user->getDateDernierRenvoi();

        if (null !== $dernierRenvoi) {
            // DateInterval::format('%s') ne rend que la composante
            // secondes : l'écoulement se calcule sur les timestamps.
            $ecoule = (new \DateTimeImmutable())->getTimestamp() - $dernierRenvoi->getTimestamp();

            if ($ecoule < $cooldown) {
                // Refusé ("patientez") : aucun e-mail, token inchangé.
                $this->addFlash('warning', sprintf("Patientez encore %d secondes avant de renvoyer l'e-mail de validation.", $cooldown - $ecoule));

                return $this->redirectToRoute('app_security_waiting_validation');
            }
        }

        // Token et cooldown posés uniquement à l'envoi réussi : un échec
        // du mailer laisse l'ancien lien valide et le renvoi possible.
        $nouveauToken = bin2hex(random_bytes(32));

        if ($this->envoyerEmailValidation($user, $nouveauToken, $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_DELAI_JOURS, self::VALIDATION_DELAI_DEFAUT), $mailer, $urlGenerator, $config)) {
            $user
                ->setTokenValidation($nouveauToken)
                ->setDateDernierRenvoi(new \DateTimeImmutable());

            $entityManager->flush();

            $this->addFlash('success', "Un nouvel e-mail de validation vient d'être envoyé. L'ancien lien n'est plus valide.");
        } else {
            $this->addFlash('warning', "L'e-mail de validation n'a pas pu être envoyé. Réessayez plus tard.");
        }

        return $this->redirectToRoute('app_security_waiting_validation');
    }

    /**
     * "Mot de passe oublié" : réponse TOUJOURS générique, aucun e-mail si
     * le compte est inconnu ou bloqué (ne jamais révéler un compte, OWASP).
     */
    #[Route('/mot-de-passe-oublie', name: 'app_security_forgot_password')]
    public function forgotPassword(Request $request, AdminUserService $adminUserService): Response
    {
        if ($this->getUser()) {
            return $this->redirectToRoute('app_dashboard');
        }

        // Formulaire racine sans nom (champs sans préfixe), comme sur
        // l'inscription; token CSRF "submit" (cf. csrf.yaml).
        $form = $this->container->get('form.factory')
            ->createNamedBuilder('', FormType::class, null, ['csrf_field_name' => '_csrf_token'])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                // Format contrôlé sans révéler l'existence d'un compte :
                // contrainte explicite (novalidate), erreurs inline.
                'error_bubbling' => false,
                'constraints' => [
                    new NotBlank(message: 'Saisissez votre adresse e-mail.'),
                    new Email(message: "L'adresse e-mail n'est pas valide."),
                ],
            ])
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $adminUserService->demanderReinitialisation((string) $form->get('email')->getData());

            $this->addFlash('success', 'Si un compte existe pour cette adresse, un e-mail de réinitialisation lui a été envoyé.');

            return $this->redirectToRoute('app_security_forgot_password');
        }

        if ($form->isSubmitted()) {
            // Remontée en 422 : Turbo jette la réponse 200 d'une soumission
            // non GET sans redirection, l'erreur serait invisible.
            $reponse = $this->render('security/forgot_password.html.twig', ['form' => $form->createView()]);
            $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $reponse;
        }

        return $this->render('security/forgot_password.html.twig', ['form' => $form->createView()]);
    }

    /**
     * "Nouveau mot de passe" : le token est re-vérifié au POST (expiré ou
     * compte bloqué entre GET et POST), usage unique.
     */
    #[Route('/reset-mot-de-passe/{token}', name: 'app_security_reset_password')]
    public function resetPassword(string $token, Request $request, AdminUserService $adminUserService, AdminConfigService $config): Response
    {
        if (null === $adminUserService->validerToken($token)) {
            // Token inconnu, expiré, consommé ou compte bloqué : message
            // dédié; sur un POST, 422 car Turbo ne rend pas un 200.
            $reponse = $this->render('security/reset_password.html.twig', [
                'token' => $token,
                'tokenInvalide' => true,
            ]);

            if ($request->isMethod('POST')) {
                $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $reponse;
        }

        // Formulaire racine sans nom : champs sans préfixe (id. inscription).
        $form = $this->container->get('form.factory')
            ->createNamedBuilder('', FormType::class, null, ['csrf_field_name' => '_csrf_token'])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'mapped' => false,
                'invalid_message' => 'Les deux mots de passe doivent être identiques.',
                'required' => true,
                // NotBlank explicite (idem inscription) : "required" seul
                // ne suffit pas, un mot de passe vide casse en 500.
                'constraints' => [new NotBlank(message: 'Saisissez votre nouveau mot de passe.')],
                'first_options' => [
                    'label' => 'Nouveau mot de passe',
                    'error_bubbling' => false,
                    'constraints' => [new Length(min: $config->effectivePasswordMinLength(), minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')],
                ],
                'second_options' => [
                    'label' => 'Répéter le nouveau mot de passe',
                    'error_bubbling' => false,
                    'constraints' => [new Length(min: $config->effectivePasswordMinLength(), minMessage: 'Le mot de passe doit contenir au moins {{ limit }} caractères.')],
                ],
            ])
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $user = $adminUserService->validerToken($token);

            if (null === $user) {
                // Rejet : 422, Turbo ne rend pas un 200 de soumission.
                $reponse = $this->render('security/reset_password.html.twig', [
                    'token' => $token,
                    'tokenInvalide' => true,
                ]);
                $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

                return $reponse;
            }

            $adminUserService->definirNouveauMotDePasse($user, (string) $form->get('plainPassword')->getData());

            $this->addFlash('success', 'Votre mot de passe a été réinitialisé. Vous pouvez vous connecter.');

            return $this->redirectToRoute('app_security_login');
        }

        if ($form->isSubmitted()) {
            // Remontée en 422 : Turbo jette la réponse 200 d'une soumission
            // non GET sans redirection, l'erreur serait invisible.
            $reponse = $this->render('security/reset_password.html.twig', [
                'token' => $token,
                'form' => $form->createView(),
                'tokenInvalide' => false,
                'minLength' => $config->effectivePasswordMinLength(),
            ]);
            $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $reponse;
        }

        return $this->render('security/reset_password.html.twig', [
            'token' => $token,
            'form' => $form->createView(),
            'tokenInvalide' => false,
            'minLength' => $config->effectivePasswordMinLength(),
        ]);
    }

    #[Route('/deconnexion', name: 'app_security_logout')]
    public function logout(): void
    {
        // Intercepté par le firewall : ce code n'est jamais exécuté.
        throw new \LogicException('La déconnexion est gérée par le firewall Symfony.');
    }

    /**
     * Valeur entière positive d'un réglage "parametre", repliée sur son
     * défaut si la clé est absente ou la valeur invalide.
     */
    private function parametreEntier(ParametreRepository $parametreRepository, string $cle, int $defaut): int
    {
        $valeur = trim($parametreRepository->findByCle($cle)?->getValeur() ?? '');

        return '' !== $valeur && ctype_digit($valeur) && (int) $valeur > 0 ? (int) $valeur : $defaut;
    }

    /**
     * Envoie l'e-mail de validation (lien /valider/{token}, usage unique).
     * False si le mailer échoue, jamais de 500.
     */
    private function envoyerEmailValidation(
        Utilisateur $user,
        string $token,
        int $delaiJours,
        MailerInterface $mailer,
        UrlGeneratorInterface $urlGenerator,
        AdminConfigService $config,
    ): bool {
        try {
            $mailer->send(
                (new TemplatedEmail())
                    ->subject('Validation de votre compte (SAE501)')
                    ->from($config->effectiveMailFrom())
                    ->to($user->getEmail())
                    ->textTemplate('emails/validation_compte.txt.twig')
                    ->htmlTemplate('emails/validation_compte.html.twig')
                    ->context([
                        'lien' => $urlGenerator->generate('app_security_validate', ['token' => $token], UrlGeneratorInterface::ABSOLUTE_URL),
                        'delai_jours' => $delaiJours,
                    ]),
            );
        } catch (\Throwable) {
            return false;
        }

        return true;
    }
}
