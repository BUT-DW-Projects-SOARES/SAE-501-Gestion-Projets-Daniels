<?php

namespace App\Service;

use Psr\Container\ContainerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Transport e-mail dynamique (spec-admin-config) : construit le transport
 * SMTP depuis AdminConfigService (réglages en base, sinon l'env
 * MAILER_DSN) et reste dans la chaîne du mailer Symfony — décorant de
 * « mailer.transports », jamais un Transport::fromDsn() nu : les envois
 * passent par les transports des usines du mailer, qui dispatchent le
 * MessageEvent, donc MailerAssertions (message_logger_listener) et les
 * listeners (enveloppe, rendu Twig…) observent chaque e-mail.
 *
 * Chaque envoi résout la connexion effective : un changement enregistré
 * sur /admin/config s'applique dès l'e-mail suivant. Sans réglage en
 * base, le transport décoré (env MAILER_DSN) envoie comme avant ; avec
 * un réglage, un transport SMTP est construit par les usines du mailer
 * (« mailer.transport_factory ») avec les identifiants de la base et
 * réutilisé tant que la connexion ne change pas.
 */
final class ConfigurableMailerTransport implements TransportInterface
{
    /**
     * DSN du transport construit depuis la base (mise en cache : la
     * connexion SMTP est réutilisée tant que la configuration ne change
     * pas).
     */
    private ?string $dsnConstruit = null;

    private ?TransportInterface $transportConstruit = null;

    /**
     * @param TransportInterface $transportParDefaut transport décoré (« .inner ») : env MAILER_DSN
     * @param ContainerInterface $localisateur      localisateur paresseux { config: AdminConfigService } — AdminConfigService dépend lui-même du mailer, le localisateur coupe le cycle
     * @param Transport          $usines            usines du mailer (« mailer.transport_factory »), événements compris
     */
    public function __construct(
        private readonly TransportInterface $transportParDefaut,
        private readonly ContainerInterface $localisateur,
        private readonly Transport $usines,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        return $this->transportEffectif()->send($message, $envelope);
    }

    /**
     * Le transport qui enverra réellement le prochain e-mail : connexion
     * SMTP de la base si elle existe (construite par les usines du
     * mailer), sinon le transport par défaut (env MAILER_DSN).
     */
    public function transportEffectif(): TransportInterface
    {
        $config = $this->config();

        if (!$config->connexionSmtpEnregistree()) {
            return $this->transportParDefaut;
        }

        $dsn = $config->effectiveMailerDsn();
        if ($this->dsnConstruit !== $dsn) {
            $this->transportConstruit = $this->usines->fromString($dsn);
            $this->dsnConstruit = $dsn;
        }

        return $this->transportConstruit;
    }

    public function __toString(): string
    {
        return 'config://'.$this->config()->maskedMailerDsn();
    }

    private function config(): AdminConfigService
    {
        return $this->localisateur->get('config');
    }
}
