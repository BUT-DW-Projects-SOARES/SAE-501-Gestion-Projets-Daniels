<?php

namespace App\Controller\Trait;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Validation CSRF stateless tolérante au verrou de strategie de session:
 * le gestionnaire refuse une soumission qui n'a plus le mecanisme
 * double-submit utilise dans une requete anterieure, meme si l'origine est
 * validee. Les flux d'arrives par lien e-mail y sont exposes: on releve le
 * verrou et on revalide, l'origine ou le double-submit restent imposes.
 *
 * Le deverrouillage n'est tente que si l'origine est explicitement valide:
 * un refus cross-origin ne doit pas desarmer le mecanisme anti-retrogradation
 * de la session (on ne touche la session que pour une requete legitime de
 * l'app, jamais pour un probe d'un site tiers).
 */
trait CsrfSansVerrouTrait
{
    /** Cle de la strategie en session, meme nom que le cookie du gestionnaire (defaut). */
    private const CLE_STRATEGIE_CSRF = 'csrf-token';

    /**
     * Validation avec repli: a l'echec, si l'origine est valide, on leve le
     * verrou de session et on revalide (l'origine ou le double-submit
     * restent imposes).
     */
    private function estCsrfValide(Request $request, string $jeton, string $jetonId = 'submit'): bool
    {
        if ($this->isCsrfTokenValid($jetonId, $jeton)) {
            return true;
        }

        // Refus cross-origin (ou origine absente): ce n'est pas le verrou, on
        // ne deverrouille pas la session.
        if (false === $this->estOrigineValide($request)) {
            return false;
        }

        $session = $request->hasSession(true) ? $request->getSession() : null;

        if (null === $session || !$session->isStarted()) {
            return false;
        }

        $this->journaliseDeverrouillage($request);
        $session->remove(self::CLE_STRATEGIE_CSRF);

        return $this->isCsrfTokenValid($jetonId, $jeton);
    }

    /**
     * Miroir du controle d'origine du gestionnaire (SameOriginCsrfTokenManager):
     * true seulement si l'origine est explicitement same-origin, false si elle
     * est cross-origin ou absente.
     */
    private function estOrigineValide(Request $request): bool
    {
        if (null !== $header = $request->headers->get('Sec-Fetch-Site')) {
            return 'same-origin' === $header;
        }

        $target = $request->getSchemeAndHttpHost().'/';

        foreach (['Origin', 'Referer'] as $header) {
            if (!$request->headers->has($header)) {
                continue;
            }

            $source = $request->headers->get($header);

            if (str_starts_with($source.'/', $target)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Evenement de securite: le verrou de session a ete leve avant
     * revalidation (journalise pour le suivi en production).
     */
    private function journaliseDeverrouillage(Request $request): void
    {
        try {
            $logger = $this->container->get(LoggerInterface::class);
        } catch (\Throwable) {
            return;
        }

        $logger->info('CSRF: verrou de session double-submit leve avant revalidation.', ['url' => $request->getRequestUri()]);
    }
}
