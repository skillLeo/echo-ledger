<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Exceptions\ApiError;
use App\Mail\EmailCodeMail;
use App\Models\EmailCode;
use App\Models\User;
use App\Services\SettingsRepository;
use App\Support\EmailAddress;
use App\Support\IpNetwork;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sign-up and sign-in with an email code (since v1.6, P1, docs/API.md): one flow for the apps and the console. The
 * email comes first and the answer says whether it has an account (deliberately: the person must know whether they are
 * signing up; the limits make probing many addresses slow). A 6-digit code goes by email: valid 10 minutes, 5 tries,
 * a new one at most every 60 seconds and 5 an hour per address, 20 an hour per IP address; only a keyed hash is kept.
 * The right code of a new address gives a one-time sign-up token (15 minutes) for the name and the Terms; sign-ups
 * per IP address a day are limited (Settings → Sign-up, default 5).
 */
final class EmailCodes
{
    public const CODE_MINUTES = 10;

    public const MAX_ATTEMPTS = 5;

    public const RESEND_SECONDS = 60;

    public const PER_EMAIL_HOUR = 5;

    public const PER_IP_HOUR = 20;

    public const SIGN_UP_TOKEN_MINUTES = 15;

    public const DEFAULT_SIGN_UPS_PER_IP_DAY = 5;

    public const SIGN_IN = 'sign_in';

    public const SIGN_UP = 'sign_up';

    public function __construct(
        private readonly SignUp $signUp,
        private readonly EmailGate $gate,
        private readonly GoogleSignIn $google,
        private readonly Turnstile $turnstile,
        private readonly SettingsRepository $settings,
    ) {}

    public static function normalize(string $email): string
    {
        return EmailAddress::normalize($email);
    }

    /**
     * POST /api/auth/start: what this address can do. An existing account lists its ways in; a new address may sign up
     * only while sign-up is open to it (`403 sign_up_closed`) and is not a throwaway or outside the allowed domains
     * (`422 email_not_allowed`).
     *
     * @return array{account: string, methods: list<string>, sign_up: bool}
     */
    public function start(string $email): array
    {
        $email = self::normalize($email);
        $user = User::byEmail($email);
        $google = $this->google->configured();
        if ($user instanceof User) {
            return [
                'account' => 'existing',
                'methods' => array_keys(array_filter(['password' => $user->has_password, 'code' => true, 'google' => $google])),
                'sign_up' => $this->signUp->mode() === SignUp::ANYONE,
            ];
        }
        $this->assertMaySignUp($email);

        return ['account' => 'new', 'methods' => $google ? ['code', 'google'] : ['code'], 'sign_up' => true];
    }

    /** `403 sign_up_closed` or `422 email_not_allowed` unless [$email] may make an account now. */
    public function assertMaySignUp(string $email): void
    {
        if (! $this->signUp->allows($email)) {
            throw new ApiError(403, 'sign_up_closed', 'Sign-up is by invitation only. Ask a workspace owner for an invitation.');
        }
        // A new account's address has only ASCII before the @ (its domain is kept in ASCII: EmailAddress).
        if (! EmailAddress::isAscii($email)) {
            throw new ApiError(422, 'email_not_allowed', 'Use an address with only the letters A to Z, numbers and . _ - + before the @.');
        }
        // Since the security review of 2.0.0-l: an address reserved for an account's restore window (EmailChange). And
        // an address the database takes for an account's while it is spelled otherwise: never a second account for it.
        if (! $this->gate->allows($email) || EmailChange::isReserved($email) || User::lookAlikeTaken($email)) {
            throw new ApiError(422, 'email_not_allowed', 'This email address cannot be used to sign up. Use your usual email address.');
        }
    }

    /**
     * POST /api/auth/code: a new code by email (it replaces the last one). The server decides the purpose from the
     * address: an account signs in, a new address signs up (and passes the sign-up checks). Turnstile is checked when the
     * web sign-up sends its answer, or when [$requireTurnstile] (the console's sign-up page) and it is set. Since the
     * pre-launch audit the code remembers a check that passed (`human_checked_at`): while the check is on, only such a
     * sign-up gets the free trial (Trials::startFor), so a script that sends no answer makes an account on Free.
     *
     * @return array{resend_after: int, expires_in: int}
     */
    public function send(string $email, ?string $turnstileToken, ?string $ip, bool $requireTurnstile = false): array
    {
        $email = self::normalize($email);
        $user = User::byEmail($email);
        $exists = $user instanceof User;
        $human = false;
        if (! $exists) {
            $this->assertMaySignUp($email);
            if ($requireTurnstile || filled($turnstileToken)) {
                if (! $this->turnstile->verify($turnstileToken, $ip)) {
                    throw new ApiError(422, 'turnstile_failed', 'The check that you are not a robot did not pass. Try it again.');
                }
                // Asked of Cloudflare only while the check is on; off, verify() lets everything through.
                $human = $this->turnstile->active();
            }
            $this->assertSignUpQuota($ip);
        }

        // An account's code is kept under, and mailed to, its own stored address: never the address as typed.
        $email = $user instanceof User ? $user->email : $email;

        // A new address has no language yet: its sign-up code is in English.
        $language = $user instanceof User ? $user->preferredLocale() : 'en';

        // One request at a time for an address: a lock on its last code holds nobody while there is none, and whoever waited
        // for one may not see the code made meanwhile. The email goes out within the turn, so a second request is not kept
        // waiting for it: its code is on the way.
        $sent = Cache::lock('email-code:'.hash('sha256', $email), self::RESEND_SECONDS)
            ->get(fn (): array => $this->sendInTurn($email, $exists, $ip, $human, $language));

        return is_array($sent) ? $sent : throw self::tooSoon(self::RESEND_SECONDS);
    }

    /** @return array{resend_after: int, expires_in: int} */
    private function sendInTurn(string $email, bool $exists, ?string $ip, bool $human, string $language): array
    {
        return DB::transaction(function () use ($email, $exists, $ip, $human, $language): array {
            $last = EmailCode::query()->where('email', $email)->latest('id')->lockForUpdate()->first();
            if ($last instanceof EmailCode && $last->created_at->gt(now()->subSeconds(self::RESEND_SECONDS))) {
                throw self::tooSoon(max(1, self::RESEND_SECONDS - (int) $last->created_at->diffInSeconds(now())));
            }
            $hourAgo = now()->subHour();
            $byEmail = EmailCode::query()->where('email', $email)->where('created_at', '>', $hourAgo)->oldest('id')->get(['created_at']);
            // The codes of one network (an IPv6 address by its /64: IpNetwork), which is what a code keeps.
            $network = $ip === null ? null : IpNetwork::of($ip);
            $byIp = $network === null ? collect() : EmailCode::query()->where('ip', $network)->where('created_at', '>', $hourAgo)->oldest('id')->get(['created_at']);
            foreach ([[$byEmail, self::PER_EMAIL_HOUR], [$byIp, self::PER_IP_HOUR]] as [$rows, $max]) {
                if ($rows->count() >= $max) {
                    $wait = max(1, (int) now()->diffInSeconds($rows->first()->created_at->copy()->addHour()));

                    throw new ApiError(429, 'too_many_attempts', 'Too many codes asked for. Try again later.', [], ['Retry-After' => (string) $wait]);
                }
            }
            // A new code replaces the old one.
            EmailCode::query()->where('email', $email)->whereNull('used_at')->update(['used_at' => now()]);
            $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            EmailCode::query()->create([
                'email' => $email,
                'purpose' => $exists ? self::SIGN_IN : self::SIGN_UP,
                'code_hash' => self::hash($email, $code),
                'expires_at' => now()->addMinutes(self::CODE_MINUTES),
                'ip' => $network,
                'human_checked_at' => $human ? now() : null,
            ]);
            // Sent at once (the sync connection), not on the next queue run: a code that waits a minute (production's queue
            // runs from the scheduler) makes people tap Send again.
            Mail::to($email)->locale($language)->queue((new EmailCodeMail($code, $exists ? self::SIGN_IN : self::SIGN_UP, self::CODE_MINUTES))->onConnection('sync'));

            return ['resend_after' => self::RESEND_SECONDS, 'expires_in' => self::CODE_MINUTES * 60];
        });
    }

    /**
     * The code of [$email] is right: the code row, still unused (signing in uses it up afterwards, so a two-step account
     * can send the same code again with its authenticator code). A wrong one is `422 invalid_code` with `attempts_left`;
     * after 5 wrong ones, or 10 minutes, `422 code_expired`.
     */
    public function check(string $email, string $code): EmailCode
    {
        $email = self::normalize($email);
        $account = User::byEmail($email);
        // An account's code is kept under its stored address (send()).
        $email = $account->email ?? $email;
        // A code counts only for what it was sent for, as send() decided it: an account's sign-in, a new address's
        // sign-up. One sent before the account was made, or before it was deleted, has expired.
        $purpose = $account instanceof User ? self::SIGN_IN : self::SIGN_UP;
        $code = (string) preg_replace('/\D/', '', $code);

        // The wrong try is counted in the transaction and the answer given after it, so the count is kept.
        [$row, $left] = DB::transaction(function () use ($email, $code, $purpose): array {
            // The database may take another spelling for the address: only a row kept under this one counts.
            $row = EmailCode::query()->where('email', $email)->whereNull('used_at')->latest('id')->lockForUpdate()->get()
                ->first(fn (EmailCode $row): bool => $row->email === $email);
            if (! $row instanceof EmailCode || $row->expires_at->isPast() || $row->attempts >= self::MAX_ATTEMPTS || $row->purpose !== $purpose) {
                return [null, null];
            }
            if (strlen($code) !== 6 || ! hash_equals($row->code_hash, self::hash($email, $code))) {
                $row->increment('attempts');

                return [null, max(0, self::MAX_ATTEMPTS - $row->attempts)];
            }

            return [$row, null];
        });
        if ($row instanceof EmailCode) {
            return $row;
        }
        if ($left === null) {
            throw new ApiError(422, 'code_expired', 'This code has expired. Ask for a new one.');
        }

        throw new ApiError(422, 'invalid_code', $left > 0 ? "That code is not right. {$left} ".($left === 1 ? 'try' : 'tries').' left.' : 'That code is not right. Ask for a new one.', ['attempts_left' => $left]);
    }

    public function useUp(EmailCode $row): void
    {
        $row->forceFill(['used_at' => now()])->save();
    }

    /** The right code of a new address: it is used up and gives the one-time sign-up token (15 minutes). */
    public function signUpToken(EmailCode $row): string
    {
        $token = Str::random(48);
        $row->forceFill([
            'used_at' => now(),
            'verified_at' => now(),
            'sign_up_token_hash' => hash('sha256', $token),
            'sign_up_token_expires_at' => now()->addMinutes(self::SIGN_UP_TOKEN_MINUTES),
        ])->save();

        return $token;
    }

    /**
     * The address a sign-up token proved, using the token up; `422 invalid_code` for a used or old one. Runs inside the
     * caller's transaction so the token is spent only when the account is made.
     */
    public function redeemSignUpToken(string $token): string
    {
        return $this->redeemSignUp($token)->email;
    }

    /** As redeemSignUpToken(), the code's row: its address, and whether its sign-up passed the anti-bot check. */
    public function redeemSignUp(string $token): EmailCode
    {
        $row = EmailCode::query()->where('sign_up_token_hash', hash('sha256', $token))->lockForUpdate()->first();
        if (! $row instanceof EmailCode || $row->sign_up_token_expires_at === null || $row->sign_up_token_expires_at->isPast()) {
            throw new ApiError(422, 'invalid_code', 'This sign-up has expired. Start again with your email.');
        }
        $row->forceFill(['sign_up_token_hash' => null])->save();

        return $row;
    }

    /** Sign-ups a day per IP address (Settings → Sign-up, default 5). */
    public function signUpsPerIpDay(): int
    {
        $value = $this->settings->get('signup.per_ip_day', self::DEFAULT_SIGN_UPS_PER_IP_DAY);

        return is_numeric($value) ? max(1, min(1000, (int) $value)) : self::DEFAULT_SIGN_UPS_PER_IP_DAY;
    }

    /** `429 sign_up_limit` once [$ip]'s network made today's sign-ups (asked before a code is sent; nothing is counted). */
    public function assertSignUpQuota(?string $ip): void
    {
        if ($ip === null) {
            return;
        }
        $key = self::quotaKey($ip);
        if (RateLimiter::tooManyAttempts($key, $this->signUpsPerIpDay())) {
            throw self::signUpLimit($key);
        }
    }

    /**
     * Makes an account with [$make] holding one of today's new accounts from [$ip]'s network: the place is taken first,
     * in one atomic count (`429 sign_up_limit`, and nothing made, when none is left), and given back when [$make]
     * throws, so two sign-ups at the same moment cannot both take the last one. Every sign-up uses it (the email code
     * in the console and the apps, Google). No [$ip]: nothing is counted.
     *
     * @template T
     *
     * @param  Closure(): T  $make
     * @return T
     */
    public function withSignUpPlace(?string $ip, Closure $make): mixed
    {
        if ($ip === null) {
            return $make();
        }
        $key = self::quotaKey($ip);
        if (RateLimiter::hit($key, 86400) > $this->signUpsPerIpDay()) {
            RateLimiter::decrement($key, 86400);

            throw self::signUpLimit($key);
        }
        try {
            return $make();
        } catch (Throwable $e) {
            RateLimiter::decrement($key, 86400);

            throw $e;
        }
    }

    private static function tooSoon(int $wait): ApiError
    {
        return new ApiError(429, 'resend_too_soon', "Wait {$wait} seconds before asking for a new code.", ['resend_after' => $wait], ['Retry-After' => (string) $wait]);
    }

    private static function signUpLimit(string $key): ApiError
    {
        return new ApiError(429, 'sign_up_limit', 'Too many new accounts from this network today. Try again tomorrow.', [],
            ['Retry-After' => (string) max(1, RateLimiter::availableIn($key))]);
    }

    /** Counted per network (IpNetwork: an IPv6 address by its /64), so new addresses inside one get no more accounts. */
    private static function quotaKey(string $ip): string
    {
        return 'sign-ups-per-ip:'.hash('sha256', IpNetwork::of($ip));
    }

    /** A keyed hash: a copy of the table alone does not give the codes back. */
    private static function hash(string $email, string $code): string
    {
        return hash_hmac('sha256', $email.'|'.$code, (string) config('app.key'));
    }
}
