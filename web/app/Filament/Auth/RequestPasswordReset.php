<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Filament\Support\Notice as Notification;
use App\Models\User;
use App\Support\EmailAddress;
use App\Support\Limits;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Auth\Pages\PasswordReset\RequestPasswordReset as BaseRequestPasswordReset;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as FilamentNotification;
use Illuminate\Contracts\Auth\CanResetPassword;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\RateLimiter;

/**
 * "Forgot password?" (since v1.5): Filament's page with our own queued email, and one answer whether or not the
 * address has an account, so the page cannot be used to find out who has one.
 */
class RequestPasswordReset extends BaseRequestPasswordReset
{
    /**
     * Filament's limit on the page's sends (per address and page), counted before it compares (App\Support\Limits), so
     * sends arriving together cannot pass it together.
     *
     * @param  int  $maxAttempts
     * @param  int  $decaySeconds
     * @param  string|null  $method
     * @param  string|null  $component
     */
    protected function rateLimit($maxAttempts, $decaySeconds = 60, $method = null, $component = null): void
    {
        $method ??= debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, limit: 2)[1]['function'];
        $component ??= static::class;
        $key = $this->getRateLimitKey($method, $component);
        if (! Limits::take($key, (int) $maxAttempts, (int) $decaySeconds)) {
            throw new TooManyRequestsException($component, $method, (string) request()->ip(), RateLimiter::availableIn($key));
        }
    }

    /**
     * Too many sends, in the page's own words rather than Filament's "Too many requests · Please try again in 54
     * seconds.", with the wait in whole minutes, rounded up (as the sign-in page says it).
     */
    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?FilamentNotification
    {
        $minutes = max(1, (int) ceil((int) $exception->secondsUntilAvailable / 60));

        return Notification::make()->title(trans_choice('Too many requests for a link. Try again in :count minute.|Too many requests for a link. Try again in :count minutes.', $minutes))->danger();
    }

    public function request(): void
    {
        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return;
        }

        $data = $this->form->getState();
        // Only for the account whose stored address is the one typed (User::byEmail); the link goes to that address.
        $account = User::byEmail(EmailAddress::normalize((string) $data['email']));
        if ($account instanceof User) {
            Password::broker(Filament::getAuthPasswordBroker())->sendResetLink(
                ['email' => $account->email],
                function (CanResetPassword $user, #[\SensitiveParameter] string $token): void {
                    if ($user instanceof User && $user->canAccessPanel(Filament::getPanel('app'))) {
                        $user->sendPasswordResetNotification($token);
                    }
                },
            );
        }

        Notification::make()->title(__('Check your email'))
            ->body(__('If an account uses that address, a link to choose a new password is on its way.'))
            ->success()->send();
        $this->form->fill();
    }
}
