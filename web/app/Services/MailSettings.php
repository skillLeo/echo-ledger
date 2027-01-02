<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Setting;
use App\Support\Brand;
use Closure;
use Illuminate\Mail\MailManager;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Throwable;

/**
 * Settings → Email (since v1.5): the SMTP server that every email goes through. The settings hold the host, port,
 * encryption, user and sender; the password is in the credential vault (`mail.password`), never in the settings.
 * Without a host the mailer of the server's .env file is used, as before.
 *
 * A mailer reads its configuration once, so the stored settings are applied when the mail manager is made, after a
 * save and before every queued email (a worker runs for days); mailers made with older settings are rebuilt.
 * One instance per application (a singleton), so it remembers the .env configuration to go back to.
 */
final class MailSettings
{
    public const ENCRYPTIONS = [
        'tls' => 'STARTTLS (usually port 587)',
        'ssl' => 'SSL/TLS (usually port 465)',
        'none' => 'None (only inside a private network)',
    ];

    /** The vault entry of the SMTP password. */
    public const VAULT = ['mail', 'password'];

    /** The mailer of "Send a test email" and of a look at the mail server: made for the moment and forgotten right after. */
    public const TEST_MAILER = 'echoledger_test';

    /** The mailbox that every mail of the site goes through (mailboxes()). */
    public const SITE = 'site';

    /** The mailbox of the .env file while Settings → Email has another one: only the alarms of the server go through it. */
    public const ENV = 'env';

    /** How long a mail waits for each answer of its mail server, in seconds. */
    private const TIMEOUT = 15;

    /** @var array{default: mixed, smtp: mixed, from: mixed}|null */
    private ?array $original = null;

    private ?string $applied = null;

    /**
     * The SMTP mailer configuration for these values, or null without a host. The stored password goes only to the
     * saved server: with other values (a test email) it is left out, see forServer().
     *
     * @param  array<string, mixed>  $settings  the `mail.*` settings
     * @return array<string, mixed>|null
     */
    public static function mailerConfig(array $settings, ?string $password): ?array
    {
        return self::config($settings, self::forServer($settings, $password));
    }

    /**
     * The password to send to the server of [$settings]. The stored one goes only with the saved host, port, user and
     * encryption: staff who may change settings but not credentials must not send it to a server of their own, or in
     * plain text. A password typed on the page is the typist's own, so it goes where they say.
     *
     * @param  array<string, mixed>  $settings
     */
    private static function forServer(array $settings, ?string $password): ?string
    {
        $stored = $password === null || $password === '' ? null : self::storedPassword();
        if ($stored === null || ! hash_equals($stored, (string) $password)) {
            return $password;
        }

        return self::server($settings) === self::server((new SettingsRepository)->all()) ? $password : null;
    }

    /**
     * The server [$settings] send through, as compared when the stored password may go with it and when the page
     * changes it.
     *
     * @param  array<string, mixed>  $settings
     * @return array{0: string, 1: int, 2: string, 3: string} host, port, user and encryption
     */
    public static function server(array $settings): array
    {
        return [
            strtolower(trim((string) ($settings['mail.host'] ?? ''))),
            (int) ($settings['mail.port'] ?? 0) ?: 587,
            trim((string) ($settings['mail.username'] ?? '')),
            isset(self::ENCRYPTIONS[$settings['mail.encryption'] ?? '']) ? (string) $settings['mail.encryption'] : 'tls',
        ];
    }

    /**
     * Whether [$host] is on this machine or a private network, the only place an SMTP server without encryption (plain
     * AUTH, the password in clear) is allowed: localhost, a private or loopback IPv4 address, a name with no dot (the
     * local network's own), or a name under .local, .internal, .lan or .home.arpa. A number with no dot (134744072,
     * 0x08080808) is an address to the resolver, not a name, so it is never private here.
     */
    public static function isPrivateHost(string $host): bool
    {
        $host = strtolower(trim($host));
        if (preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', $host) === 1) {
            return false;
        }
        if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || ! str_contains($host, '.')) {
            return $host !== '';
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return (bool) preg_match('/\.(local|internal|lan|home\.arpa)$/', $host);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>|null
     */
    private static function config(array $settings, ?string $password): ?array
    {
        [$host, $port, $username, $encryption] = self::server($settings);
        if ($host === '') {
            return null;
        }

        return [
            'transport' => 'smtp',
            // smtps = TLS from the first byte; smtp = STARTTLS, required for "tls" and never tried for "none".
            'scheme' => $encryption === 'ssl' ? 'smtps' : 'smtp',
            'url' => null,
            'host' => trim((string) $settings['mail.host']),
            'port' => $port,
            'username' => $username !== '' ? $username : null,
            'password' => $username !== '' ? $password : null,
            'require_tls' => $encryption === 'tls',
            'auto_tls' => $encryption !== 'none',
            'timeout' => self::TIMEOUT,
            'local_domain' => parse_url((string) config('app.url'), PHP_URL_HOST) ?: null,
        ];
    }

    /**
     * The sender: the from address of the settings, else [$fallback]'s (the .env one); the from name saved in the
     * settings, else the product's name (since v1.9, L0: a rename changes the sender too), else the .env one.
     *
     * @param  array<string, mixed>  $settings
     * @param  array<string, mixed>  $fallback
     * @return array{address: mixed, name: mixed}
     */
    public static function from(array $settings, array $fallback): array
    {
        $address = trim((string) ($settings['mail.from_address'] ?? ''));
        $name = trim((string) ($settings['mail.from_name'] ?? ''));
        $brand = trim(Brand::name());

        return [
            'address' => $address !== '' ? $address : ($fallback['address'] ?? null),
            'name' => $name !== '' ? $name : ($brand !== '' ? $brand : ($fallback['name'] ?? null)),
        ];
    }

    /**
     * The sender of the .env file (the fallback of empty from fields).
     *
     * @return array<string, mixed>
     */
    public function envFrom(): array
    {
        return (array) ($this->original['from'] ?? config('mail.from'));
    }

    /**
     * Whether an email can leave the server (W-INC-1125): an SMTP server in Settings → Email, or a .env mailer that
     * sends. `log` and `array` only write it down, so alerts never reach anyone.
     */
    public function delivers(): bool
    {
        if (filled((new SettingsRepository)->all()['mail.host'] ?? null)) {
            return true;
        }

        return ! in_array((string) ($this->original['default'] ?? config('mail.default')), ['log', 'array'], true);
    }

    /** Puts the stored settings into the mail configuration; mailers already made are rebuilt when they changed. */
    public function apply(?MailManager $manager = null): void
    {
        $this->original ??= ['default' => config('mail.default'), 'smtp' => config('mail.mailers.smtp'), 'from' => config('mail.from')];
        // Read afresh: the scoped repository of a long-running worker can be older than the last save.
        $settings = (new SettingsRepository)->all();
        // The saved server with the stored password.
        $smtp = self::config($settings, filled($settings['mail.host'] ?? null) ? self::storedPassword() : null);
        $config = $smtp === null ? $this->original : [
            'default' => 'smtp',
            'smtp' => [...(array) $this->original['smtp'], ...$smtp],
            'from' => self::from($settings, (array) $this->original['from']),
        ];
        $fingerprint = hash('sha256', serialize($config));
        if ($fingerprint === $this->applied) {
            return;
        }
        config(['mail.default' => $config['default'], 'mail.mailers.smtp' => $config['smtp'], 'mail.from' => $config['from']]);
        $this->applied = $fingerprint;
        $manager ??= app()->resolved('mail.manager') ? app('mail.manager') : null;
        if ($manager instanceof MailManager) {
            $manager->forgetMailers();
        }
    }

    /**
     * Whether the mails to customers go out through a server and a sender of Settings → Email. Else they would take the
     * account of the .env file, which on the live server is the alarms' own. Null: the database does not say.
     */
    public function customersHaveTheirOwn(): ?bool
    {
        try {
            Setting::query()->exists();
        } catch (Throwable) {
            return null; // the settings would read as if none were saved
        }
        $settings = (new SettingsRepository)->all();

        return filled($settings['mail.host'] ?? null) && filled($settings['mail.from_address'] ?? null);
    }

    /**
     * Sends a plain mail through the account of the .env file, also while Settings → Email has another one: it is the one
     * that is left when the database is away. False when the .env has none.
     */
    public function sendByEnv(string $to, string $subject, string $text): bool
    {
        $this->apply(); // from here on the .env configuration is remembered
        if (! $this->envSends()) {
            return false;
        }
        $from = $this->envFrom();
        $smtp = (array) ($this->original['smtp'] ?? []);
        // Whoever meets a problem may wait for this mail: no longer than for one of the site.
        config(['mail.mailers.'.self::TEST_MAILER => [...$smtp, 'timeout' => $smtp['timeout'] ?? self::TIMEOUT]]);
        try {
            Mail::mailer(self::TEST_MAILER)->raw($text, fn (Message $mail) => $mail->from((string) $from['address'], $from['name'] ?? null)->to($to)->subject($subject));
        } finally {
            Mail::purge(self::TEST_MAILER);
            config(['mail.mailers.'.self::TEST_MAILER => null]);
        }

        return true;
    }

    /** Whether the .env has a mail account of its own (sendByEnv()). Known once the settings were applied. */
    public function envSends(): bool
    {
        return ($this->original['default'] ?? null) === 'smtp';
    }

    /**
     * The mailboxes that an alarm can go through, as they stand now: SITE, and ENV where that is another one. Each by what
     * mailbox() makes of it.
     *
     * @return array{site: string, env?: string}
     */
    public function mailboxes(): array
    {
        $site = self::mailbox((array) config('mail.mailers.'.(string) config('mail.default')));
        $env = $this->envSends() ? self::mailbox((array) ($this->original['smtp'] ?? [])) : $site;

        return $env === $site ? [self::SITE => $site] : [self::SITE => $site, self::ENV => $env];
    }

    /**
     * What tells the mailbox of [$mailer] from any other: its server, port, user and encryption. It can be written down: nobody
     * reads an address out of it.
     *
     * @param  array<string, mixed>  $mailer
     */
    public static function mailbox(array $mailer): string
    {
        $port = (int) ($mailer['port'] ?? 0);
        // As the framework reads it: without a scheme, port 465 is TLS from the first byte.
        $encryption = match (true) {
            ($mailer['scheme'] ?? ($port === 465 ? 'smtps' : 'smtp')) === 'smtps' => 'ssl',
            ($mailer['auto_tls'] ?? true) === false => 'none',
            default => 'tls',
        };

        return hash_hmac('sha256', (string) json_encode([strtolower(trim((string) ($mailer['host'] ?? ''))), $port, trim((string) ($mailer['username'] ?? '')), $encryption]), (string) config('app.key'));
    }

    /**
     * What tells the account and the sender of the mails of the site from any other: server, port, user, encryption, password and
     * From address. The From name is none of it. It can be written down: nobody reads anything out of it.
     */
    public function account(): string
    {
        $mailer = (array) config('mail.mailers.'.(string) config('mail.default'));

        return hash_hmac('sha256', (string) json_encode([self::mailbox($mailer), (string) ($mailer['password'] ?? ''), strtolower(trim((string) config('mail.from.address')))]), (string) config('app.key'));
    }

    /**
     * Runs [$send], whose mails go out while somebody waits for a page: together they take at most [$seconds], whatever the mail
     * server does (WatchedSmtpTransport). After that the mails go as before.
     */
    public function within(int $seconds, Closure $send): void
    {
        $mailer = 'mail.mailers.'.(string) config('mail.default');
        $before = config($mailer);
        // Nothing is asked any more in the last seconds, so that the last answer still fits in.
        $answer = max(1, intdiv($seconds, 2));
        config([$mailer => [...(array) $before, 'timeout' => $answer, 'until' => microtime(true) + $seconds - $answer]]);
        Mail::purge();
        try {
            $send();
        } finally {
            Mail::purge();
            config([$mailer => $before]);
        }
    }

    /**
     * Signs in at the mail server that the mails of the site go through, and hangs up: no mail is sent. True when it let us in,
     * false when no SMTP server is set up, null when the database does not say which one it is. What goes wrong is thrown.
     *
     * @throws TransportExceptionInterface
     */
    public function signIn(int $seconds): ?bool
    {
        if ($this->customersHaveTheirOwn() === null) {
            return null;
        }
        $this->apply();
        $mailer = (array) config('mail.mailers.'.(string) config('mail.default'));
        if (($mailer['transport'] ?? null) !== 'smtp') {
            return false;
        }
        config(['mail.mailers.'.self::TEST_MAILER => [...$mailer, 'timeout' => $seconds]]);
        try {
            $transport = Mail::mailer(self::TEST_MAILER)->getSymfonyTransport();
            if ($transport instanceof SmtpTransport) {
                $transport->start();
                $transport->stop();
            }
        } finally {
            Mail::purge(self::TEST_MAILER);
            config(['mail.mailers.'.self::TEST_MAILER => null]);
        }

        return true;
    }

    private static function storedPassword(): ?string
    {
        try {
            return (new CredentialVault)->get(...self::VAULT);
        } catch (Throwable) {
            // During install the credentials table may not exist yet.
            return null;
        }
    }
}
