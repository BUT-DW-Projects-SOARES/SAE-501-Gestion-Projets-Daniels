<?php

namespace App\Controller;

use App\Entity\Utilisateur;
use App\Repository\ParametreRepository;
use App\Repository\UtilisateurRepository;
use App\Service\AdminConfigService;
use App\Service\AdminUserService;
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
 * Connexion / inscription / déconnexion (parcours utilisateur n°1 du CDC).
 *
 * L'authentification est portée par le firewall « main » de
 * config/packages/security.yaml (form_login + provider entité) :
 * le POST de /connexion est traité par Symfony, cette action ne fait
 * qu'afficher le formulaire (GET) et centraliser l'erreur éventuelle.
 *
 * L'inscription crée un compte NON validé (spec-validation-compte) : un
 * e-mail de validation (lien /valider/{token}, usage unique) est envoyé et
 * le compte reste confiné sur la page d'attente jusqu'à validation
 * (« App\Security\ConfinementListener »), un renvoi étant possible avec un
 * cooldown anti-spam.
 */
final class SecurityController extends AbstractController
{
    /**
     * Clés des réglages de validation (table « parametre »), lues ici avec
     * leurs défauts — leur paramétrage sur /admin/config est un suivi
     * séparé (spec-validation-compte).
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
     * Inscription : création d'un compte NON validé, envoi de l'e-mail de
     * validation (lien /valider/{token}, usage unique) puis confinement sur
     * la page d'attente jusqu'à la validation du compte. La connexion est
     * ouverte dès l'inscription (token post-authentification mis en session)
     * : le compte non validé reste confiné sur la page d'attente
     * (« App\Security\ConfinementListener ») — jamais l'app.
     *
     * Le délai de validation (« validation_delai_jours » dans la table
     * « parametre », 14 j par défaut) est fixé à l'inscription et jamais
     * prolongé par un renvoi ; passé ce délai, le compte non validé est
     * supprimé (purge planifiée + contrôle à l'accès).
     *
     * Tout compte créé reçoit le rôle par défaut des inscriptions
     * (AdminConfigService::effectiveDefaultRegisterRole — configurable sur
     * /admin/config : membre ou chef de projet, jamais admin) et un mot de
     * passe d'au moins la longueur minimale configurée (8 par défaut) :
     * un utilisateur ne doit pas pouvoir s'auto-attribuer un rôle
     * supérieur (top 10 OWASP, « Broken Access Control »).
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
                // « EmailType » ne fait que rendre <input type="email"> —
                // la contrainte de format est explicite (le formulaire est
                // « novalidate », le contrôle navigateur ne suffit pas).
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
                // « required » seul n'ajoute pas de contrainte NotBlank et
                // Length tolère la valeur vide : sans ce contrôle explicite,
                // un mot de passe vide passe la validation et casse en 500
                // dans le hacheur (le formulaire doit l'afficher, jamais
                // une page d'erreur).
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
                // Le RepeatedType « plainPassword » rend la valeur unique
                // (les deux champs sont vérifiés identiques par son transformeur).
                $plainPassword = $form->get('plainPassword')->getData();

                $maintenant = new \DateTimeImmutable();

                $user
                    ->setMotDePasse($passwordHasher->hashPassword($user, $plainPassword))
                    ->setRoles([$config->effectiveDefaultRegisterRole()])
                    ->setDateInscription($maintenant)
                    // Compte créé NON validé : la validation se fait par le
                    // lien de l'e-mail (usage unique) — ni validation
                    // manuelle, ni bypass.
                    ->setValide(false)
                    ->setTokenValidation(bin2hex(random_bytes(32)))
                    // Délai fixé à l'inscription et jamais prolongé par un
                    // renvoi (décision de spec : le compte vit au plus ce
                    // délai après l'inscription, renvois ou non).
                    ->setDateValidationExpiration($maintenant->modify(sprintf('+%d days', $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_DELAI_JOURS, self::VALIDATION_DELAI_DEFAUT))));

                $entityManager->persist($user);
                $entityManager->flush();

                // Connexion immédiate du nouveau compte : le token est
                // enregistré dans le TokenStorage et conservé en session
                // par le ContextListener du firewall « main » (à la
                // réponse). L'appel à getUser() en haut d'action garantit
                // que le firewall s'exécute sur cette requête. Le compte
                // non validé reste confiné sur la page d'attente.
                $token = new UsernamePasswordToken($user, 'main', $user->getRoles());
                $this->container->get('security.token_storage')->setToken($token);

                if ($this->envoyerEmailValidation($user, (string) $user->getTokenValidation(), $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_DELAI_JOURS, self::VALIDATION_DELAI_DEFAUT), $mailer, $urlGenerator, $config)) {
                    $this->addFlash('success', sprintf("Un e-mail de validation vient d'être envoyé à %s. Cliquez sur le lien qu'il contient pour activer votre compte.", $user->getEmail()));
                } else {
                    // Échec du mailer : le compte reste non validé et le
                    // renvoi de la page d'attente permet de réessayer.
                    $this->addFlash('warning', "Le compte a bien été créé mais l'e-mail de validation n'a pas pu être envoyé. Utilisez « Renvoyer » pour réessayer.");
                }

                return $this->redirectToRoute('app_security_waiting_validation');
            }
        }

        if ($form->isSubmitted()) {
            // Soumission refusée (validation des champs, ou e-mail déjà
            // utilisé — les erreurs sont portées par le formulaire) : la page
            // est remontée avec le code 422. Turbo (Hotwire) jette la réponse
            // 200 d'une soumission non GET sans redirection — seuls les
            // redirigements et les 4xx/5xx sont rendus à l'écran — l'erreur
            // ne serait jamais visible ; un navigateur sans Turbo affiche la
            // page quel que soit le code de statut.
            $reponse = $this->render('security/register.html.twig', ['form' => $form->createView()]);
            $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $reponse;
        }

        return $this->render('security/register.html.twig', ['form' => $form->createView()]);
    }

    /**
     * Page d'attente de validation du compte : « e-mail envoyé, veuillez le
     * valider » + bouton « Renvoyer ». C'est la seule page d'un compte non
     * validé (confinement — « App\Security\ConfinementListener »). Hors
     * session, un simple rappel est affiché (retour des liens de validation
     * invalides, avec renvoi possible après connexion).
     */
    #[Route('/attente-validation', name: 'app_security_waiting_validation')]
    public function waitingValidation(): Response
    {
        $user = $this->getUser();

        if ($user instanceof Utilisateur && $user->isValide()) {
            return $this->redirectToRoute('app_home');
        }

        return $this->render('security/waiting_validation.html.twig', [
            'user' => $user instanceof Utilisateur ? $user : null,
        ]);
    }

    /**
     * Lien de validation de l'e-mail (/valider/{token}) : valide le compte
     * (usage unique — la colonne du token est vidée) puis ouvre l'accès à
     * l'app (connexion immédiate, idem inscription).
     *
     * Token invalide ou ancien : erreur + retour sur la page d'attente
     * (renvoi possible). Compte non validé dont le délai est expiré : purge
     * du compte (« se réinscrire ») — jamais de validation hors délai.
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
            // Token inconnu, ancien (invalidé par un renvoi) ou déjà
            // consommé : message dédié, retour page d'attente.
            $this->addFlash('danger', 'Ce lien de validation est invalide, expiré ou déjà utilisé.');

            return $this->redirectToRoute($connecte instanceof Utilisateur && $connecte->isValide() ? 'app_home' : 'app_security_waiting_validation');
        }

        // Délai de validation expiré : purge du compte (contrôle à
        // l'accès, secours de la purge planifiée) — il faut se réinscrire.
        if (null !== $user->getDateValidationExpiration() && $user->getDateValidationExpiration() < new \DateTimeImmutable()) {
            $entityManager->remove($user);
            $entityManager->flush();

            $this->addFlash('warning', 'Le délai de validation a expiré : le compte a été supprimé. Inscrivez-vous à nouveau.');

            return $this->redirectToRoute($connecte instanceof Utilisateur && $connecte->isValide() ? 'app_home' : 'app_security_register');
        }

        $user
            ->setValide(true)
            ->setDateValidation(new \DateTimeImmutable())
            // Usage unique : le lien ne valide pas deux fois.
            ->setTokenValidation(null);

        $entityManager->flush();

        // Accès à l'app : connexion immédiate du compte validé (idem
        // inscription — token post-authentification mis en session).
        $this->container->get('security.token_storage')->setToken(new UsernamePasswordToken($user, 'main', $user->getRoles()));

        $this->addFlash('success', 'Votre compte est validé — bienvenue !');

        return $this->redirectToRoute('app_home');
    }

    /**
     * « Renvoyer » (page d'attente) : invalide l'ancien token (nouveau
     * token = ancien lien mort) et renvoie l'e-mail de validation. Le délai
     * de validation n'est JAMAIS prolongé par un renvoi (fixé à
     * l'inscription). Anti-spam : refusé si le cooldown
     * (« validation_renvoi_cooldown » dans la table « parametre », 60 s par
     * défaut) ne s'est pas écoulé depuis le dernier renvoi.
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
            return $this->redirectToRoute('app_home');
        }

        // CSRF stateless (token id « submit » — cf. config/packages/csrf.yaml).
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $cooldown = $this->parametreEntier($parametreRepository, self::CLE_VALIDATION_RENVOI_COOLDOWN, self::VALIDATION_RENVOI_COOLDOWN_DEFAUT);
        $dernierRenvoi = $user->getDateDernierRenvoi();

        if (null !== $dernierRenvoi) {
            // DateInterval::format('%s') ne rend que la composante
            // secondes : l'écoulement se calcule sur les timestamps.
            $ecoule = (new \DateTimeImmutable())->getTimestamp() - $dernierRenvoi->getTimestamp();

            if ($ecoule < $cooldown) {
                // Refusé (« patientez ») : aucun e-mail, token inchangé.
                $this->addFlash('warning', sprintf("Patientez encore %d secondes avant de renvoyer l'e-mail de validation.", $cooldown - $ecoule));

                return $this->redirectToRoute('app_security_waiting_validation');
            }
        }

        // Nouveau token : l'ancien lien est invalidé ; le délai de
        // validation (date_validation_expiration) reste inchangé. Le token
        // et le cooldown ne sont posés qu'à l'envoi réussi : un échec du
        // mailer laisse l'ancien lien valide et le renvoi aussitôt possible.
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
     * « Mot de passe oublié » : l'utilisateur saisit son e-mail et reçoit
     * (si le compte existe et est actif) un e-mail de réinitialisation
     * portant un token à durée limitée (1 h, usage unique).
     *
     * La réponse est TOUJOURS générique — même message si le compte est
     * inconnu ou bloqué, aucun e-mail envoyé dans ces cas : la page ne
     * révèle jamais l'existence d'un compte (top 10 OWASP).
     */
    #[Route('/mot-de-passe-oublie', name: 'app_security_forgot_password')]
    public function forgotPassword(Request $request, AdminUserService $adminUserService): Response
    {
        // Déjà connecté : pas besoin de réinitialiser son mot de passe.
        if ($this->getUser()) {
            return $this->redirectToRoute('app_home');
        }

        // Formulaire racine sans nom (name « ») : le champ est soumis sans
        // préfixe (email), comme sur la page d'inscription. Le champ CSRF
        // reprend la convention de l'application (champ « _csrf_token »,
        // token id « submit » — cf. config/packages/csrf.yaml).
        $form = $this->container->get('form.factory')
            ->createNamedBuilder('', FormType::class, null, ['csrf_field_name' => '_csrf_token'])
            ->add('email', EmailType::class, [
                'label' => 'Adresse e-mail',
                // Les erreurs restent sur le champ (affichage inline),
                // sans remonter dans l'alerte globale du formulaire.
                // « EmailType » ne fait que rendre <input type="email"> —
                // la contrainte de format est explicite (le formulaire est
                // « novalidate », le contrôle navigateur ne suffit pas).
                // Le format est contrôlé sans révéler l'existence d'un
                // compte : seul le contenu du message reste générique.
                'error_bubbling' => false,
                'constraints' => [
                    new NotBlank(message: 'Saisissez votre adresse e-mail.'),
                    new Email(message: "L'adresse e-mail n'est pas valide."),
                ],
            ])
            ->getForm();

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            // Le résultat (e-mail envoyé ou non) est ignoré : la réponse
            // est identique quel que soit le compte.
            $adminUserService->demanderReinitialisation((string) $form->get('email')->getData());

            $this->addFlash('success', 'Si un compte existe pour cette adresse, un e-mail de réinitialisation lui a été envoyé.');

            return $this->redirectToRoute('app_security_forgot_password');
        }

        if ($form->isSubmitted()) {
            // Soumission refusée (e-mail vide ou mal formé) : remontée avec
            // le code 422 — Turbo jette les réponses 200 des soumissions non
            // GET sans redirection, l'erreur serait invisible (cf.
            // inscription). Un navigateur sans Turbo affiche la page
            // quel que soit le code de statut.
            $reponse = $this->render('security/forgot_password.html.twig', ['form' => $form->createView()]);
            $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $reponse;
        }

        return $this->render('security/forgot_password.html.twig', ['form' => $form->createView()]);
    }

    /**
     * Page « nouveau mot de passe » du lien de réinitialisation :
     * l'utilisateur pose lui-même son nouveau mot de passe (au moins la
     * longueur minimale configurée — AdminConfigService, 8 par défaut). Le
     * token est re-vérifié au POST (il peut avoir expiré ou le compte être
     * passé en bloqué entre le GET et le POST) ; après usage, les colonnes
     * du token sont vidées (usage unique).
     */
    #[Route('/reset-mot-de-passe/{token}', name: 'app_security_reset_password')]
    public function resetPassword(string $token, Request $request, AdminUserService $adminUserService, AdminConfigService $config): Response
    {
        if (null === $adminUserService->validerToken($token)) {
            // Token inconnu, expiré, déjà utilisé ou compte bloqué :
            // message dédié, sans formulaire. Sur un POST (soumission d'un
            // lien devenu invalide entre le GET et le POST) : 422 — Turbo
            // ne rend pas un 200 de soumission.
            $reponse = $this->render('security/reset_password.html.twig', [
                'token' => $token,
                'tokenInvalide' => true,
            ]);

            if ($request->isMethod('POST')) {
                $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);
            }

            return $reponse;
        }

        // Formulaire racine sans nom : les champs sont soumis sans préfixe
        // (plainPassword[first] / [second]), comme sur l'inscription.
        $form = $this->container->get('form.factory')
            ->createNamedBuilder('', FormType::class, null, ['csrf_field_name' => '_csrf_token'])
            ->add('plainPassword', RepeatedType::class, [
                'type' => PasswordType::class,
                'mapped' => false,
                'invalid_message' => 'Les deux mots de passe doivent être identiques.',
                'required' => true,
                // Idem inscription : « required » seul ne suffit pas (pas de
                // NotBlank automatique, Length tolère le vide) — sans ça, un
                // mot de passe vide serait accepté puis haché tel quel.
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
            // Re-validation du token : il peut avoir expiré ou le compte
            // être passé en bloqué entre le GET et le POST.
            $user = $adminUserService->validerToken($token);

            if (null === $user) {
                // Rejet de la soumission : le token a expiré ou le compte a
                // été bloqué entre le GET et le POST — remontée en 422 de la
                // page « lien invalide » (Turbo ne rend pas un 200 de
                // soumission, cf. branche ci-dessous).
                $reponse = $this->render('security/reset_password.html.twig', [
                    'token' => $token,
                    'tokenInvalide' => true,
                ]);
                $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

                return $reponse;
            }

            // Le RepeatedType « plainPassword » rend la valeur unique
            // (les deux champs sont vérifiés identiques par son transformeur).
            $adminUserService->definirNouveauMotDePasse($user, (string) $form->get('plainPassword')->getData());

            $this->addFlash('success', 'Votre mot de passe a été réinitialisé. Vous pouvez vous connecter.');

            return $this->redirectToRoute('app_security_login');
        }

        if ($form->isSubmitted()) {
            // Soumission refusée (mot de passe vide, trop court ou champs
            // non identiques — les erreurs sont portées par le formulaire) :
            // remontée avec le code 422. Turbo (Hotwire) jette la réponse
            // 200 d'une soumission non GET sans redirection, l'erreur serait
            // invisible ; un navigateur sans Turbo affiche la page quel que
            // soit le code de statut.
            $reponse = $this->render('security/reset_password.html.twig', [
                'token' => $token,
                'form' => $form->createView(),
                'tokenInvalide' => false,
            ]);
            $reponse->setStatusCode(Response::HTTP_UNPROCESSABLE_ENTITY);

            return $reponse;
        }

        return $this->render('security/reset_password.html.twig', [
            'token' => $token,
            'form' => $form->createView(),
            'tokenInvalide' => false,
        ]);
    }

    #[Route('/deconnexion', name: 'app_security_logout')]
    public function logout(): void
    {
        // Intercepté par le firewall (logout: path app_security_logout) :
        // ce code n'est jamais exécuté.
        throw new \LogicException('La déconnexion est gérée par le firewall Symfony.');
    }

    /**
     * Valeur entière positive d'un réglage de la table « parametre »
     * (ParametreRepository::findByCle), repliée sur son défaut quand la clé
     * est absente ou la valeur invalide — « given absents de parametre, then
     * les défauts sont retournés » (spec-validation-compte).
     */
    private function parametreEntier(ParametreRepository $parametreRepository, string $cle, int $defaut): int
    {
        $valeur = trim($parametreRepository->findByCle($cle)?->getValeur() ?? '');

        return '' !== $valeur && ctype_digit($valeur) && (int) $valeur > 0 ? (int) $valeur : $defaut;
    }

    /**
     * Envoie l'e-mail de validation (texte + HTML) portant le lien absolu
     * /valider/{token} (usage unique) et le délai de validation. false si le
     * mailer échoue (renvoi possible ensuite) — jamais de 500 à l'inscription.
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
                    ->subject('Validation de votre compte — SAE501')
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
