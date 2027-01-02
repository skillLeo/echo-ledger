<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Services\MailSettings;
use Illuminate\Mail\MailManager;
use LogicException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * The transport of every mail of the site, whoever sends it and however: at once, through the queue, as a notification. It is
 * the framework's own, and tells MailWatch how each mail ended.
 *
 * An error goes on without the words of the mail server: they name the mailbox of the site or the person who was written to,
 * and the error ends up in the log and in `failed_jobs`. What is left is its class, the number of the answer and at which word
 * it came. "Send a test email" (MailSettings::TEST_MAILER) keeps the plain transport: whoever tries something on that page
 * reads the answer there, and its values may be others than the ones of the site.
 */
final class WatchedSmtpTransport extends EsmtpTransport
{
    /** @param  string  $mailbox  which one it signs in to (MailSettings::mailbox()) */
    public function __construct(EsmtpTransport $made, private readonly MailWatch $watch, private readonly string $mailbox)
    {
        $stream = $made->getStream();
        if (! $stream instanceof SocketStream) {
            throw new LogicException('The mail server is not reached over a socket.');
        }
        parent::__construct($stream->getHost(), $stream->getPort(), $stream->isTLS(), stream: $stream);
        $this->setUsername($made->getUsername())->setPassword($made->getPassword())
            ->setAutoTls($made->isAutoTls())->setRequireTls($made->isTlsRequired());
        $this->setLocalDomain($made->getLocalDomain());
    }

    /** From now on [$manager] sends over this transport wherever it would send over SMTP. */
    public static function useIn(MailManager $manager): void
    {
        $plain = new MailManager($manager->getApplication());
        $manager->extend('smtp', static function (array $config) use ($plain): EsmtpTransport {
            $made = $plain->createSymfonyTransport($config);
            if (! $made instanceof EsmtpTransport) {
                throw new LogicException('The framework made no SMTP transport.');
            }

            return ($config['name'] ?? null) === MailSettings::TEST_MAILER ? $made : new self($made, app(MailWatch::class), MailSettings::mailbox($config));
        });
    }

    protected function doSend(SentMessage $message): void
    {
        try {
            parent::doSend($message);
        } catch (TransportExceptionInterface $e) {
            $this->watch->failed($e, $this->mailbox);

            throw self::withoutItsWords($e);
        }
        $this->watch->went($this->mailbox);
    }

    /** The same kind of error, which the transport needs to know whether it can go on with this connection. */
    private static function withoutItsWords(TransportExceptionInterface $e): TransportException
    {
        $number = (int) $e->getCode();
        $asked = MailWatch::lastWord($e);
        $says = 'A mail was not sent: '.class_basename($e).($number > 0 ? ' '.$number : '').($asked !== '' ? ' at '.$asked : '').'.';

        return $e instanceof UnexpectedResponseException ? new UnexpectedResponseException($says, $number) : new TransportException($says, $number);
    }
}
