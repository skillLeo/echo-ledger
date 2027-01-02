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
 * recipient is refused, or what one mail says, is about that mail; but when PEOPLE different ones in a row are refused within a
 * day and nobody gets a mail between them, it is our mailbox: over its limit, or blocked. Wrong addresses never count.
 *
 * It is over with a mail that went out, and with a good sign-in. But once the server let us in and refused our mail, a good
 * sign-in says nothing. Then only two things end it: a mail that went out, or a good sign-in to an account or with a sender
 * that is really another one (MailSettings::account()).
 *
 * What is known is about one mailbox. The alarms of the server have a second one, of the .env file: ways() says which of the
 * two an alarm can use.
 *
 * It is kept with the alarms (ReservedFileStore), so a deploy does not forget it. It sends no mail and calls no alarm. What
 * the senders of mail and the pages call never throws: a mail that fails is never made worse by this.
 *
 * @phpstan-type Held array{account: string, why: string}
 * @phpstan-type Known array{since: int|null, why: string, mailbox: string, held: Held|null, people: array<string, int>, refused: int, looked: int, asked: bool, told: bool, shut: array<string, int>}
 */
final class MailWatch
{
    /** A look at the mail server every so many minutes … */
    public const EVERY = 5;

    /** … and after so many refused sign-ins in a row … */
    public const REFUSED = 3;

    /** … only every so many: a wrong password tried all day long could make the provider lock the mailbox. */
    public const SELDOM = 30;

    /** A mailbox that refused our sign-in counts as shut for so long: a look comes before, and the alarms' own is tried again then. */
    private const SHUT_SECONDS = (self::SELDOM + self::EVERY) * 60;

    /** How long a look waits for each answer of the mail server. */
    public const SECONDS = 10;

    /** Why no mail goes, as the settings page says it: the sign-in is refused, … */
    public const SIGN_IN = 'sign_in';

    /** … nobody answers there, … */
    public const AWAY = 'away';

    /** … the server and the settings do not agree on the encryption, … */
    public const ENCRYPTION = 'encryption';

    /** … the From address is refused, … */
    public const SENDER = 'sender';

    /** … or everybody we write to. */
    public const EVERYBODY = 'everybody';

    /** So many different people refused in a row are no wrong addresses any more. */
    private const PEOPLE = 3;

    /** … and each of them is forgotten after a day. */
    private const PEOPLE_SECONDS = 86400;

    /** Held while somebody looks: never two at the same time. */
    public const LOOKING = 'alarms:mail-looking';

    private const STATE = 'alarms:mail';

    private const LOCK = 'alarms:mail-lock';

    /**
     * since: when it began, null while mail goes. why: SIGN_IN and so on. mailbox: which one it is about (MailSettings::mailbox()).
     * held: the account that let us in and refused our mail, and why. people: who was refused in a row (keyed hashes), and when. refused:
     * how many looks in a row were refused. looked: when the last look was. asked: look with the next minute. told: the bell says
     * it. shut: the mailboxes that refused our sign-in, and when last.
     *
     * @var Known
     */
    private const NOTHING = ['since' => null, 'why' => self::AWAY, 'mailbox' => '', 'held' => null, 'people' => [], 'refused' => 0, 'looked' => 0, 'asked' => false, 'told' => false, 'shut' => []];

    public function __construct(private readonly MailSettings $mail, private readonly ActivityFeed $feed) {}

    /** Since when the site cannot send mail. Null while it can, and while no mail is set up at all: Admin has a note for that. */
    public function since(): ?Carbon
    {
        return self::safely(function (): ?Carbon {
            $since = $this->known()['since'];

            return $since !== null && $this->mail->delivers() ? Carbon::createFromTimestamp($since) : null;
        });
    }

    /**
     * Why the site cannot send mail: SIGN_IN, AWAY, ENCRYPTION, SENDER or EVERYBODY. Null while it can, and while settings that
     * were just saved wait for the look: what was wrong before says nothing about them, unless it is known to be the same.
     */
    public function why(): ?string
    {
        return $this->since() === null ? null : self::safely(function (): ?string {
            $known = $this->known();

            return $known['asked'] && ! $this->stillHeld($known) ? null : $known['why'];
        });
    }

    /**
     * Through which mailboxes an alarm can go now, in this order (MailSettings::SITE, ENV). None while each of them is shut: a
     * mail would be one more wrong try.
     *
     * @return list<string>
     */
    public function ways(): array
    {
        return self::safely(function (): array {
            $shut = self::stillShut($this->known()['shut']);
            if ($shut !== []) {
                $this->mail->apply(); // the settings as they are now: what is known of one mailbox holds back no other
                if ($this->mail->customersHaveTheirOwn() === null) {
                    // The database does not say what is saved: nothing is held back, and it goes by the .env.
                    return [$this->mail->envSends() ? MailSettings::ENV : MailSettings::SITE];
                }
            }

            return array_keys(array_diff($this->mail->mailboxes(), array_keys($shut)));
        }) ?? [MailSettings::SITE, MailSettings::ENV];
    }

    /**
     * [$mailbox] did not take a mail of the site.
     *
     * @param  list<string>  $to  who it was for; one mail to several is one
     */
    public function failed(TransportExceptionInterface $e, string $mailbox, array $to = []): void
    {
        self::safely(function () use ($e, $mailbox, $to): void {
            if (self::isOurs($e) || (! self::isAboutTheAddress($e) && $this->refusesEverybody($to))) {
                $this->began($e, $mailbox);
            }
        });
    }

    /** The mailbox of the .env did not take an alarm. That says nothing about the mails of the site. */
    public function envFailed(TransportExceptionInterface $e): void
    {
        self::safely(function () use ($e): void {
            $mailboxes = $this->mail->mailboxes();
            $env = $mailboxes[MailSettings::ENV] ?? $mailboxes[MailSettings::SITE];
            $this->change(static fn (array $known): array => [...$known, 'shut' => self::stillShut($known['shut'], $e, $env)]);
        });
    }

    /** A mail of the site went out through [$mailbox]. */
    public function went(string $mailbox): void
    {
        self::safely(function () use ($mailbox): void {
            $known = $this->known();
            if ($known['since'] !== null && $known['mailbox'] === $mailbox) {
                $this->ended($mailbox);
            } elseif ($known['people'] !== []) {
                $this->change(static fn (array $known): array => [...$known, 'people' => []]);
            }
        });
    }

    /** The settings were saved: looked at with the next minute, whether they are others or it was put right at the provider. */
    public function settingsSaved(): void
    {
        self::safely(fn () => $this->change(static fn (array $known): array => [...$known, 'asked' => true, 'refused' => 0, 'shut' => []]));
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
                    $this->ended($this->mail->mailboxes()[MailSettings::SITE], bySignIn: $in);
                }
            } catch (TransportExceptionInterface $e) {
                $in = false;
                $this->began($e, $this->mail->mailboxes()[MailSettings::SITE], looking: true);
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

    /**
     * Whether the server says that there is no such address, or that the mailbox there takes nothing now: by its own number
     * (RFC 3463: x.1 is the address, but 7 and 8 are the sender's; x.2 is the mailbox there), else by its words.
     */
    private static function isAboutTheAddress(TransportExceptionInterface $e): bool
    {
        if (preg_match('/"\d{3}[ -]\d\.(\d{1,3})\.(\d{1,3})\b/', $e->getMessage(), $number) === 1) {
            return $number[1] === '2' || ($number[1] === '1' && ! in_array($number[2], ['7', '8'], true));
        }

        return in_array($e->getCode(), [550, 551, 553], true)
            && preg_match('/\b(?:no such|unknown|not exist|not found|invalid|unavailable|unrout?able)\b/i', (string) preg_replace('/\S+@\S+/', '', $e->getMessage())) === 1;
    }

    private static function whyOf(TransportExceptionInterface $e): string
    {
        return match (true) {
            // First: a server that wants encryption says so with the number of a missing sign-in.
            str_contains($e->getMessage(), 'STARTTLS'), $e->getCode() === 538 => self::ENCRYPTION,
            self::wasRefused($e), in_array($e->getCode(), [530, 535], true) => self::SIGN_IN,
            self::wasLetIn($e) => self::isOurs($e) ? self::SENDER : self::EVERYBODY,
            default => self::AWAY,
        };
    }

    /** Whether the server had let us in and said no to the mail itself. */
    private static function wasLetIn(TransportExceptionInterface $e): bool
    {
        return $e instanceof UnexpectedResponseException && in_array(self::lastWord($e), ['MAIL', 'RCPT', 'DATA', '.'], true);
    }

    /** Whether our sign-in was refused. No connection at all is no refusal: it locks no mailbox. */
    private static function wasRefused(TransportExceptionInterface $e): bool
    {
        return $e->getCode() > 0 && ! $e instanceof UnexpectedResponseException;
    }

    /**
     * Those of [$shut] that still count, and [$mailbox] when [$e] says that it refused our sign-in.
     *
     * @param  array<string, int>  $shut
     * @return array<string, int>
     */
    private static function stillShut(array $shut, ?TransportExceptionInterface $e = null, string $mailbox = ''): array
    {
        $now = now()->getTimestamp();
        $still = array_filter($shut, static fn (int $at): bool => $now - $at < self::SHUT_SECONDS);

        return $e !== null && self::wasRefused($e) ? [...$still, $mailbox => $now] : $still;
    }

    /**
     * Notes that the mail to [$to] was refused, and says whether that makes PEOPLE different ones in a row.
     *
     * @param  list<string>  $to
     */
    private function refusesEverybody(array $to): bool
    {
        $to = array_map(mb_strtolower(...), $to);
        sort($to);
        $one = 'p'.substr(hash_hmac('sha256', implode(',', $to), (string) config('app.key')), 0, 16);
        $now = now()->getTimestamp();
        $this->change(static fn (array $known): array => [...$known, 'people' => array_slice(
            [...array_filter($known['people'], static fn (int $at, string $who): bool => $who !== $one && $now - $at < self::PEOPLE_SECONDS, ARRAY_FILTER_USE_BOTH), $one => $now], -self::PEOPLE, preserve_keys: true)]);

        return count($this->known()['people']) >= self::PEOPLE;
    }

    /**
     * Whether the account of the settings as they are now is the one that lets us in and refuses our mail. When it refuses
     * everybody, a new password or sender alone makes no other one of it.
     *
     * @param  Known  $known
     */
    private function stillHeld(array $known): bool
    {
        return $known['held'] !== null && in_array($known['held']['account'], [$this->mail->account(), $this->mail->mailboxes()[MailSettings::SITE]], true);
    }

    /** The site cannot send mail through [$mailbox], for [$e]: now, or still. */
    private function began(TransportExceptionInterface $e, string $mailbox, bool $looking = false): void
    {
        $new = false;
        $why = self::whyOf($e);
        // That a busy server or a refused sign-in comes between says nothing about a mail that it refused before.
        $held = self::wasLetIn($e) ? ['account' => $why === self::EVERYBODY ? $mailbox : $this->mail->account(), 'why' => $why] : null;
        $this->change(function (array $known) use ($e, $why, $held, $mailbox, $looking, &$new): array {
            $new = $known['since'] === null;

            return [...$known, 'since' => $known['since'] ?? now()->getTimestamp(), 'why' => $why, 'mailbox' => $mailbox, 'held' => $held ?? $known['held'],
                'refused' => $known['refused'] + ($looking && self::wasRefused($e) ? 1 : 0), 'shut' => self::stillShut($known['shut'], $e, $mailbox)];
        });
        if ($new) {
            Log::error('The site cannot send mail.', ['error' => class_basename($e), 'answer' => $e->getCode()]);
        }
    }

    /** [$mailbox], the one of the site, takes our mails again, or [$bySignIn] it only let us in. */
    private function ended(string $mailbox, bool $bySignIn = false): void
    {
        $over = false;
        $this->change(function (array $known) use ($mailbox, $bySignIn, &$over): array {
            $known = [...$known, 'refused' => 0, 'shut' => array_diff_key($known['shut'], [$mailbox => true])];
            if ($bySignIn && $this->stillHeld($known)) {
                return [...$known, 'why' => $known['held']['why'] ?? $known['why']];
            }
            $over = $known['since'] !== null;

            // A sign-in says nothing about the people who were refused: only a mail that went out ends their row.
            return [...$known, 'since' => null, 'held' => null, 'people' => $bySignIn && ! $over ? $known['people'] : []];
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
                ActivityFeed::line('Sign-up and password mails do not arrive. On the website: Admin, Settings, Email.'), ActivityFeed::MAIL_PROBLEM_KEY);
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
