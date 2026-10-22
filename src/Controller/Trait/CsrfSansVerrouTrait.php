<?php

namespace App\Controller\Trait;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Validation CSRF stateless : le verrou double-submit de la session est levé
 * et la re-validation faite si l'origine est validée; un refus cross-origin ne le lève jamais (anti-retrogradation).
 */
trait CsrfSansVerrouTrait
{
    /** Cle de la strategie en session, meme nom que le cookie du gestionnaire (defaut). */
    private const CLE_STRATEGIE_CSRF = 'csrf-token';

    /**
     * Validation avec repli : à l'échec, si l'origine est validée, on lève le
     * verrou de session et on re-valide.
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
     * Miroir du contrôle d'origine du gestionnaire (SameOriginCsrfTokenManager) :
     * true seulement si l'origine est explicitement same-origin, false sinon.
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
