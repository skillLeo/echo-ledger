<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Services\ActivityFeed;
use App\Services\MailSettings;
use App\Support\Brand;
use Closure;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Throwable;

/**
 * Whether the site can send mail. When it cannot, no mail can say so. So it is said where no mail is needed: a red line on
 * every page of Admin (filament.admin.mail-problem) and one item in the bell of each super admin. It is one problem, however
 * many mails fail. Any mail that fails for a reason of the site opens it (WatchedSmtpTransport), and so does a look at the
 * mail server every few minutes (echoledger:mail-check), which signs in and hangs up, before anybody needs a mail.
 *
 * Only a reason of the site counts: no connection, no answer, no encryption, a refused sign-in, a refused sender. That one
 * recipient is refused, or what one mail says, is about that mail.
 *
 * It is over with a mail that went out, and with a good sign-in. But when the server let us in and refused our sender, a good
 * sign-in says nothing: then it is over with a mail that went out, or with a good sign-in after the settings were saved.
 *
 * It is kept with the alarms (ReservedFileStore), so a deploy does not forget it. It sends no mail and calls no alarm. What
 * the senders of mail and the pages call never throws: a mail that fails is never made worse by this.
 *
 * @phpstan-type Known array{since: int|null, let_in: bool, refused: int, looked: int, asked: bool, told: bool}
 */
final class MailWatch
{
    /** A look at the mail server every so many minutes … */
    public const EVERY = 5;

    /** … and after so many refused sign-ins in a row … */
    public const REFUSED = 3;

    /** … only every so many: a wrong password tried all day long could make the provider lock the mailbox. */
    public const SELDOM = 30;

    /** How long a look waits for each answer of the mail server. */
    public const SECONDS = 10;

    /** Held while somebody looks: never two at the same time. */
    public const LOOKING = 'alarms:mail-looking';

    private const STATE = 'alarms:mail';

    private const LOCK = 'alarms:mail-lock';

    /**
     * since: when it began, null while mail goes. let_in: the server took the sign-in and refused the mail. refused: how many
     * looks in a row were refused. looked: when the last look was. asked: look with the next minute. told: the bell says it.
     *
     * @var Known
     */
    private const NOTHING = ['since' => null, 'let_in' => false, 'refused' => 0, 'looked' => 0, 'asked' => false, 'told' => false];

    public function __construct(private readonly MailSettings $mail, private readonly ActivityFeed $feed) {}

    /** Since when the site cannot send mail. Null while it can, and while no mail is set up at all: Admin has a note for that. */
    public function since(): ?Carbon
    {
        return self::safely(function (): ?Carbon {
            $since = $this->known()['since'];

            return $since !== null && $this->mail->delivers() ? Carbon::createFromTimestamp($since) : null;
        });
    }

    /** False while the mail server does not let the site in: a mail sent now is only one more refused sign-in. */
    public function letsIn(): bool
    {
        return self::safely(function (): bool {
            $known = $this->known();

            return $known['since'] === null || $known['let_in'];
        }) ?? true;
    }

    /** The mail server did not take a mail of the site. */
    public function failed(TransportExceptionInterface $e): void
    {
        self::safely(fn () => self::isOurs($e) ? $this->began($e) : null);
    }

    /** A mail of the site went out. */
    public function went(): void
    {
        self::safely(fn () => $this->known()['since'] !== null ? $this->ended() : null);
    }

    /** The mail settings were saved: looked at with the next minute. What was refused before says nothing about them. */
    public function settingsSaved(): void
    {
        self::safely(fn () => $this->change(static fn (array $known): array => [...$known, 'asked' => true, 'let_in' => false, 'refused' => 0]));
    }

    /** Whether this minute has something to do: a look, or something to say in the bell. */
    public function due(): bool
    {
        return self::safely(function (): bool {
            $known = $this->known();
            $minutes = intdiv(now()->getTimestamp(), 60) - intdiv($known['looked'], 60);

            return $known['asked'] || $known['told'] !== ($known['since'] !== null)
                || $minutes >= ($known['refused'] >= self::REFUSED ? self::SELDOM : self::EVERY);
        }) ?? false;
    }

    /**
     * Signs in at the mail server and hangs up, and says in the bell what has changed. For the schedule's command only: a page
     * never waits for a mail server. Returns whether it let the site in, or null when nobody could look.
     */
    public function look(int $seconds = self::SECONDS): ?bool
    {
        $lock = $this->locks()->lock(self::LOOKING, 300);
        if (! $lock->get()) {
            return null;
        }
        try {
            // Kept before it begins: if nothing can be kept, nobody would know of this look, and there would be one each minute.
            if (! $this->change(static fn (array $known): array => [...$known, 'looked' => now()->getTimestamp(), 'asked' => false])) {
                return null;
            }
            try {
                $in = $this->mail->signIn($seconds);
                if ($in !== null) {
                    $this->ended(bySignIn: $in);
                }
            } catch (TransportExceptionInterface $e) {
                $in = false;
                $this->began($e, looking: true);
            }
            $this->tell();

            return $in;
        } finally {
            $lock->release();
        }
    }

    /**
     * The last thing that the mail server was asked before [$e]: MAIL, RCPT, DATA, "." (the end of the mail) … Empty when it
     * was asked nothing. Only ever one of these words: what the site says to sign in stands in the same lines.
     */
    public static function lastWord(TransportExceptionInterface $e): string
    {
        return preg_match_all('/^\[[^\]]*\] > (EHLO|HELO|STARTTLS|AUTH|MAIL|RCPT|DATA|\.)(?=\s|$)/m', $e->getDebug(), $asked) > 0 ? (string) end($asked[1]) : '';
    }

    /** Whether [$e] is a reason of the site, and not only of this one mail. */
    private static function isOurs(TransportExceptionInterface $e): bool
    {
        if (! $e instanceof UnexpectedResponseException || ! self::wasLetIn($e) || self::lastWord($e) === 'MAIL') {
            return true;
        }
        // Once the recipient was named, a no is about this mail. But many servers say only then that they do not take our
        // sender, or that they want a sign-in. The addresses go first: one of them may be called "sender".
        $said = (string) preg_replace('/\S+@\S+/', '', $e->getMessage());

        return in_array($e->getCode(), [530, 535, 538], true)
            || (preg_match('/\bsender\b/i', $said) === 1 && preg_match('/\brecipient\b/i', $said) !== 1);
    }

    /** Whether the server had let us in and said no to the mail itself. */
    private static function wasLetIn(TransportExceptionInterface $e): bool
    {
        return $e instanceof UnexpectedResponseException && in_array(self::lastWord($e), ['MAIL', 'RCPT', 'DATA', '.'], true);
    }

    /** The site cannot send mail, for [$e]: now, or still. */
    private function began(TransportExceptionInterface $e, bool $looking = false): void
    {
        $new = false;
        $this->change(function (array $known) use ($e, $looking, &$new): array {
            $new = $known['since'] === null;
            // No connection at all is no refusal: it locks no mailbox.
            $refused = $looking && $e->getCode() > 0 && ! $e instanceof UnexpectedResponseException;

            return [...$known, 'since' => $known['since'] ?? now()->getTimestamp(), 'let_in' => self::wasLetIn($e), 'refused' => $known['refused'] + ($refused ? 1 : 0)];
        });
        if ($new) {
            Log::error('The site cannot send mail.', ['error' => class_basename($e), 'answer' => $e->getCode()]);
        }
    }

    /** Mail goes again, or [$bySignIn] the server only let us in. */
    private function ended(bool $bySignIn = false): void
    {
        $over = false;
        $this->change(function (array $known) use ($bySignIn, &$over): array {
            if ($bySignIn && $known['let_in']) {
                return [...$known, 'refused' => 0];
            }
            $over = $known['since'] !== null;

            return [...$known, 'since' => null, 'let_in' => false, 'refused' => 0];
        });
        if ($over) {
            // A warning, because the live server writes nothing below that.
            Log::warning('The site can send mail again.');
        }
    }

    /** Says in the bell of the super admins what is known: that it is there, or that it is over. */
    private function tell(): void
    {
        $there = $this->since() !== null;
        $told = $this->known()['told'];
        $app = ['app' => Brand::name()];
        if ($there) {
            $this->feed->serverProblem(ActivityFeed::line(':app cannot send mail', $app),
                ActivityFeed::line('Sign-up and password mails do not arrive. Open Admin, Settings, Email.'), ActivityFeed::MAIL_PROBLEM_KEY);
        } elseif ($told) {
            $this->feed->serverProblemResolved(ActivityFeed::line('Fixed: :app can send mail again', $app),
                ActivityFeed::line('New mails go out again. Those that failed before are not sent again by themselves.'), ActivityFeed::MAIL_PROBLEM_KEY);
        }
        if ($told !== $there) {
            $this->change(static fn (array $known): array => [...$known, 'told' => $there]);
        }
    }

    /** @return Known */
    private function known(): array
    {
        $kept = $this->store()->get(self::STATE);

        return is_array($kept) ? [...self::NOTHING, ...$kept] : self::NOTHING;
    }

    /**
     * Changes what is known, one at a time. False when it could not be kept.
     *
     * @param  Closure(Known): Known  $change
     */
    private function change(Closure $change): bool
    {
        return (bool) $this->locks()->lock(self::LOCK, 10)->block(3, fn (): bool => $this->store()->forever(self::STATE, $change($this->known())));
    }

    private function locks(): LockProvider
    {
        $store = $this->store()->getStore();

        return $store instanceof LockProvider ? $store : throw new RuntimeException('The store of the alarms has no locks.');
    }

    private function store(): Repository
    {
        return Cache::store((string) config('echoledger.alerts.cache_store', 'alerts'));
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $do
     * @return T|null
     */
    private static function safely(Closure $do): mixed
    {
        try {
            return $do();
        } catch (Throwable) {
            return null;
        }
    }
}
