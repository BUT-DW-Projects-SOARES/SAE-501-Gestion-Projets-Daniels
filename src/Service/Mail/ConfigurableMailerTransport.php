<?php

namespace App\Service\Mail;

use App\Service\Admin\AdminConfigService;
use Psr\Container\ContainerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Reste dans la chaîne du mailer (décorant, jamais un Transport::fromDsn() nu) pour que
 * MailerAssertions et les listeners observent chaque envoi; connexion résolue à chaque e-mail.
 */
final class ConfigurableMailerTransport implements TransportInterface
{
    /**
     * DSN en cache : le transport SMTP est réutilisé tant que la configuration ne change pas.
     */
    private ?string $dsnConstruit = null;

    private ?TransportInterface $transportConstruit = null;

    /**
     * @param TransportInterface $transportParDefaut transport décoré (".inner") : env MAILER_DSN
     * @param ContainerInterface $localisateur      localisateur paresseux { config: AdminConfigService }; AdminConfigService dépend lui-même du mailer, le localisateur coupe le cycle
     * @param Transport          $usines            usines du mailer ("mailer.transport_factory"), événements compris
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
