<?php

namespace Omnibridge\Laravel\Mail;

use Base\Demo\DemoSafeguards;
use Illuminate\Contracts\Container\Container;
use Illuminate\Mail\Events\MessageSending;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * No e-mail leaves a demonstration (bound in the `demo` environment only, BaseServiceProvider), hooked where Laravel
 * hands an e-mail over as omnibridge/symfony's DemoSubscriber hooks Symfony's mailer; the rule is omnibase's
 * Base\Demo\DemoSafeguards::refusesMail(), whatever transport config/mail.php names:
 *
 *  - Laravel's mailer (Mail::send(), a Mailable, a notification's mail): its MessageSending event answered false,
 *    which cancels the message;
 *  - what this bridge hands a Symfony transport itself (Contract\TransportMailer, Mail\LaravelMailer, the Notifier's
 *    transport): the transport wrapped by transport(), which sends nothing.
 *
 * What would have gone is logged (recipients and subject, not the body).
 */
final class DemoMail
{
    public function __construct(
        private readonly DemoSafeguards $safeguards,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /** Laravel's MessageSending: false cancels a refused message, null lets the others listening decide. */
    public function handle(MessageSending $event): ?bool
    {
        return $this->refuses($event->message) ? false : null;
    }

    /** Whether a message is refused, said in the log when it is. */
    public function refuses(RawMessage $message, ?Envelope $envelope = null): bool
    {
        if (!$this->safeguards->refusesMail()) {
            return false;
        }

        $recipients = null !== $envelope ? $envelope->getRecipients() : ($message instanceof Email ? [...$message->getTo(), ...$message->getCc(), ...$message->getBcc()] : []);
        $this->logger?->info('Demonstration: e-mail not sent.', [
            'to' => array_map(static fn ($address): string => $address->getAddress(), $recipients),
            'subject' => $message instanceof Email ? $message->getSubject() : null,
        ]);

        return true;
    }

    /** A Symfony transport this bridge sends through itself: the same transport outside a demonstration, one that refuses in it. */
    public static function transport(Container $app, TransportInterface $transport): TransportInterface
    {
        if (!$app->bound(self::class)) {
            return $transport;
        }
        return new class($transport, $app->make(self::class)) implements TransportInterface {
            public function __construct(private readonly TransportInterface $inner, private readonly DemoMail $mail)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
            {
                return $this->mail->refuses($message, $envelope) ? null : $this->inner->send($message, $envelope);
            }

            public function __toString(): string
            {
                return (string) $this->inner;
            }
        };
    }
}
