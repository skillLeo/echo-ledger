<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Filament\Auth\EditProfile;
use App\Mail\SecurityChangeMail;
use App\Models\User;
use App\Services\AuditLog;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

/**
 * Wrong authenticator codes at sign-in, counted for each account over a day, on top of SignInGuard's 15-minute lock.
 * Only someone who got the first step right (the password or an email code) reaches the code, so:
 * - the fifth wrong code in a day emails the holder once (SecurityChangeMail::TWO_STEP_GUESSED);
 * - from the twentieth, the password no longer leads to the code until the day is over: signing in needs an email code
 *   first, which needs the inbox as well, and that way's code step stays on the 15-minute lock.
 * The console and the apps count here, with their password and their email-code sign-in alike.
 */
final class TwoStepGuesses
{
    /** The wrong code that emails the holder. */
    public const EMAIL_AT = 5;

    /** Wrong codes in a day after which the password no longer leads to the code. */
    public const DAILY_MAX = 20;

    public const DAY_SECONDS = 86_400;

    /** What the person is told while the password no longer leads to the code (the console and the apps). */
    public const PAUSED = 'Too many wrong two-step codes. For up to a day, sign in with an email code instead.';

    public function __construct(private readonly AuditLog $audit) {}

    /** A wrong authenticator or recovery code for [$user] at sign-in. */
    public function wrong(User $user): void
    {
        // Counted first: the new count is the request's own, so tries at the same moment cannot all see the same number.
        $count = RateLimiter::increment(self::key($user), self::DAY_SECONDS);
        if ($count === self::EMAIL_AT) {
            Mail::to($user->email)->locale($user->preferredLocale())->queue(new SecurityChangeMail(SecurityChangeMail::TWO_STEP_GUESSED, '',
                EditProfile::settingsUrl('security')));
        }
        if ($count === self::DAILY_MAX) {
            $this->audit->record('two_step_paused', $user->id, null, 'Password sign-in paused for a day after '.self::DAILY_MAX.' wrong two-step codes for '.Str::limit($user->email, 120, ''));
        }
    }

    /** Seconds until [$user]'s password leads to the code again; 0 while it does. */
    public function pausedFor(User $user): int
    {
        $key = self::key($user);

        return RateLimiter::tooManyAttempts($key, self::DAILY_MAX) ? max(1, RateLimiter::availableIn($key)) : 0;
    }

    private static function key(User $user): string
    {
        return 'two-step-guesses:'.$user->getKey();
    }
}
