<?php

declare(strict_types=1);

namespace App\Filament\Auth;

use App\Exceptions\ApiError;
use App\Filament\Pages\GetTheApps;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\NoticeTargets;
use App\Http\Middleware\EnsureFreshStaffSignIn;
use App\Http\Middleware\EnsureNotSuspended;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\SignInGuard;
use App\Services\Accounts\SignInNetwork;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\Turnstile;
use App\Services\Accounts\TwoFactorCodes;
use App\Services\Accounts\TwoStepGuesses;
use App\Support\RecordingConsent;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use Filament\Actions\Action;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\RenderHook;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\View\PanelsRenderHook;
use Illuminate\Auth\Events\Verified;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/**
 * The console's sign-in and sign-up (since v1.6, P1: one flow, as in the apps). "Email → Continue"; an account then
 * signs in with its password or "Email me a code" (and its two-step code when it has one); a new address gets a
 * 6-digit code by email (after the Turnstile check when it is set), then gives its name and accepts the Terms, and
 * lands on "Get the apps". Passkeys, Google and the apps' browser sign-in stay as they were. Five failed passwords for
 * one email lock it here too, as in the apps (since v1.5).
 */
class Login extends BaseLogin
{
    public const STEP_EMAIL = 'email';

    public const STEP_PASSWORD = 'password';

    public const STEP_HUMAN = 'human';

    public const STEP_CODE = 'code';

    public const STEP_OTP = 'otp';

    public const STEP_PROFILE = 'profile';

    /**
     * A step's first field takes the keyboard focus when it appears: the button or field that had it is gone or read-only,
     * and Filament's autofocus only works for a field that is there when the page loads (Alpine runs this when Livewire adds it).
     */
    public const FOCUS_WHEN_SHOWN = ['x-init' => '$nextTick(() => $el.focus())'];

    /** The tries of everyone on one network together, at one sign-in step, in a minute, on both pages (rateLimit). */
    public const PER_NETWORK_PER_MINUTE = 30;

    /** Addresses looked up (Continue) by everyone on one network together in an hour, with the apps' (SignInNetwork). */
    public const LOOKUPS_PER_NETWORK_HOUR = SignInNetwork::LOOKUPS_PER_HOUR;

    /** Wrong passwords from everyone on one network together in 15 minutes, with the apps' (SignInNetwork). */
    public const WRONG_PASSWORDS_PER_NETWORK = SignInNetwork::WRONG_PASSWORDS;

    #[Locked]
    public string $step = self::STEP_EMAIL;

    /** Whether the address has an account (set by Continue). */
    #[Locked]
    public bool $existing = false;

    /** The one-time sign-up token once a new address's code was right. */
    #[Locked]
    public ?string $signUpToken = null;

    /** The address the steps after the first are for; the field cannot be changed then. */
    #[Locked]
    public ?string $confirmedEmail = null;

    /** Whether this request's password try holds a place among the network's wrong passwords (rateLimit). */
    private bool $wrongPasswordPlace = false;

    /** Filament is checking the password just typed (isUserAllowedToAccessPanel). */
    private bool $checkingPassword = false;

    public function mount(): void
    {
        parent::mount();
        // Back here from "I am 18 or older" after Google (Cancel): that new address waits no longer (GoogleController).
        session()->forget('google.new');
        if (session()->pull('account.suspended') === true) {
            Notification::make()->title(__('This account is suspended'))->body(self::suspended())->danger()->persistent()->send();
        }
        if (session()->pull(EnsureFreshStaffSignIn::AGAIN) === true) {
            Notification::make()->title(__('Sign in again to open the admin panel'))
                ->body(__('The admin panel needs a sign-in with your two-step code from the last :hours hours.', ['hours' => EnsureFreshStaffSignIn::HOURS]))->warning()->persistent()->send();
        }
    }

    /** What a suspended account is told when it tries to sign in (since v1.6); the English key, shown through the translator. */
    public const SUSPENDED = EnsureNotSuspended::MESSAGE;

    public function authenticate(): ?LoginResponse
    {
        $this->resetErrorBag();
        // A password manager (or an older form) may send the email and the password together: sign in with them.
        if ($this->step === self::STEP_EMAIL && filled($this->data['password'] ?? null)) {
            $this->step = self::STEP_PASSWORD;
        }

        return match ($this->step) {
            self::STEP_EMAIL => $this->continueWithEmail(),
            self::STEP_HUMAN => $this->emailCode(),
            self::STEP_CODE => $this->checkCode(),
            self::STEP_OTP => $this->checkOtp(),
            self::STEP_PROFILE => $this->createAccount(),
            default => $this->withPassword(),
        };
    }

    private function withPassword(): ?LoginResponse
    {
        $email = $this->email();
        // A password signs in only to the account whose stored address is the one typed (User::byEmail).
        if (User::lookAlikeTaken($email)) {
            $this->throwFailureValidationException();
        }
        // The count is the account's: its stored address.
        $account = User::byEmail($email);
        $key = $account instanceof User ? $account->email : $email;
        $guard = app(SignInGuard::class);
        $locked = $guard->lockedFor($key);
        if ($locked > 0) {
            $this->getRateLimitedNotification(new TooManyRequestsException(static::class, 'authenticate', (string) request()->ip(), $locked))?->send();

            return null;
        }

        // A password or two-step code counts as a try before it is checked, as the apps' do (SignInGuard::claim): five
        // in 15 minutes close the address for the rest of them, however slowly they come, and tries sent at once cannot
        // all pass the check. A right one starts the count again; a try that checked nothing gives its place back.
        $challenged = filled($this->userUndertakingMultiFactorAuthentication);
        // The day's wrong codes are the account's whose code is asked (the challenge's own), and only while that is the
        // account typed: never one named by an address changed in the form.
        $challenger = $challenged ? $this->getUserUndertakingMultiFactorAuthentication() : null;
        $coded = $challenger instanceof User && $account instanceof User && $challenger->is($account) ? $account : null;
        // After a day's share of wrong codes the password no longer leads to the code (TwoStepGuesses): back to the start,
        // where an email code still signs in. Nothing is checked, so nothing is counted.
        if ($coded !== null && app(TwoStepGuesses::class)->pausedFor($coded) > 0) {
            $this->startOver();
            Notification::make()->title(__(TwoStepGuesses::PAUSED))->danger()->send();

            return null;
        }
        try {
            $guard->claim($key);
        } catch (ApiError) {
            $this->getRateLimitedNotification(new TooManyRequestsException(static::class, 'authenticate', (string) request()->ip(), max(1, $guard->lockedFor($key))))?->send();

            return null;
        }
        try {
            $this->checkingPassword = true;
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            // A wrong password's Failed event (AuditLog) settles this try as one failure; a wrong two-step code is one
            // too, and a try that checked neither gives its place back.
            if ($guard->holds($key)) {
                if ($challenged) {
                    $guard->claimedFailed($key, $account?->id);
                    if ($coded !== null) {
                        app(TwoStepGuesses::class)->wrong($coded);
                    }
                } else {
                    $guard->release($key);
                }
            }

            throw $e;
        } finally {
            $this->checkingPassword = false;
            $this->giveBackPasswordPlace();
        }
        if ($response !== null) {
            $guard->clear($key);
        } else {
            $guard->release($key);
        }

        return $response;
    }

    /** "Continue": what the address can do decides the next step. */
    private function continueWithEmail(): ?LoginResponse
    {
        if (! $this->limited(10, 'continue')) {
            return null;
        }
        $state = $this->form->getState();
        $email = EmailCodes::normalize((string) ($state['email'] ?? ''));
        try {
            $answer = app(EmailCodes::class)->start($email);
        } catch (ApiError $e) {
            throw ValidationException::withMessages(['data.email' => self::codeError($e)]);
        }
        // A suspended account goes on as any other: it is told why only once its password or code is right.
        $this->confirmedEmail = $email;
        $this->data['email'] = $email;
        $this->existing = $answer['account'] === 'existing';
        if ($this->existing && in_array('password', $answer['methods'], true)) {
            $this->step = self::STEP_PASSWORD;

            return null;
        }
        if (! $this->existing && app(Turnstile::class)->active()) {
            // The sign-up page shows the check with the email (since v1.6.2): its answer goes along with Continue.
            if (filled($this->data['turnstile'] ?? null)) {
                return $this->emailCode();
            }
            $this->step = self::STEP_HUMAN;

            return null;
        }

        return $this->emailCode();
    }

    /** "Email me a code" (also after the Turnstile check, and to send a new one). */
    public function emailCode(): ?LoginResponse
    {
        if ($this->confirmedEmail === null || ! $this->limited(10, 'emailCode')) {
            return null;
        }
        try {
            app(EmailCodes::class)->send($this->confirmedEmail, $this->data['turnstile'] ?? null, request()->ip(), requireTurnstile: ! $this->existing);
        } catch (ApiError $e) {
            if ($e->apiCode() === 'turnstile_failed') {
                $this->data['turnstile'] = null;
                $this->dispatch('turnstile-reset');
            }
            Notification::make()->title(self::codeError($e))->url(NoticeTargets::forError($e))->danger()->send();

            return null;
        }
        $this->data['code'] = null;
        $this->step = self::STEP_CODE;
        Notification::make()->title(__('Code sent'))->body(__('Check :email for a 6-digit code.', ['email' => $this->confirmedEmail]))->success()->send();

        return null;
    }

    private function checkCode(): ?LoginResponse
    {
        if ($this->confirmedEmail === null || ! $this->limited(10, 'checkCode')) {
            return null;
        }
        $codes = app(EmailCodes::class);
        try {
            $row = $codes->check($this->confirmedEmail, (string) ($this->data['code'] ?? ''));
            // Only the account whose stored address is the one the code went to (User::byEmail).
            $user = User::byEmail($this->confirmedEmail);
            if (! $user instanceof User) {
                $codes->assertMaySignUp($this->confirmedEmail);
                $this->signUpToken = $codes->signUpToken($row);
                $this->step = self::STEP_PROFILE;

                return null;
            }
        } catch (ApiError $e) {
            throw ValidationException::withMessages(['data.code' => self::codeError($e)]);
        }
        if ($user->hasTwoFactor()) {
            $this->step = self::STEP_OTP;

            return null;
        }
        $codes->useUp($row);

        return $this->signInAs($user);
    }

    /** The two-step code after an email code; the email code is checked again (it stays good for 10 minutes). */
    private function checkOtp(): ?LoginResponse
    {
        if ($this->confirmedEmail === null || ! $this->limited(5, 'checkOtp')) {
            return null;
        }
        $guard = app(SignInGuard::class);
        // Counted before it is checked (SignInGuard::claim); a try that checked no two-step code gives its place back.
        if (! $guard->tryClaim($this->confirmedEmail)) {
            Notification::make()->title(__('Too many failed sign-ins. Try again later.'))->danger()->send();

            return null;
        }
        $codes = app(EmailCodes::class);
        try {
            $row = $codes->check($this->confirmedEmail, (string) ($this->data['code'] ?? ''));
        } catch (ApiError $e) {
            $guard->release($this->confirmedEmail);
            $this->step = self::STEP_CODE;

            throw ValidationException::withMessages(['data.code' => self::codeError($e)]);
        }
        $user = User::byEmail($this->confirmedEmail);
        if (! $user instanceof User) {
            $guard->release($this->confirmedEmail);
            abort(404);
        }
        if (! app(TwoFactorCodes::class)->verify($user, trim((string) ($this->data['otp'] ?? '')))) {
            $guard->claimedFailed($this->confirmedEmail, $user->id);
            app(TwoStepGuesses::class)->wrong($user);

            throw ValidationException::withMessages(['data.otp' => __('That code is wrong or was used already.')]);
        }
        $codes->useUp($row);
        $guard->release($this->confirmedEmail);

        return $this->signInAs($user);
    }

    /** Name, the Terms and 18 or older: the account, its personal workspace on the default plan, then "Get the apps". */
    private function createAccount(): null
    {
        if ($this->signUpToken === null || ! $this->limited(5, 'createAccount')) {
            return null;
        }
        $state = $this->form->getState();
        $codes = app(EmailCodes::class);
        $ip = request()->ip();
        try {
            // One of the network's new accounts for today, taken first and given back when none is made.
            $user = $codes->withSignUpPlace($ip, fn (): User => DB::transaction(function () use ($codes, $state, $ip): User {
                $code = $codes->redeemSignUp((string) $this->signUpToken);
                $email = $code->email;
                if (User::query()->where('email', $email)->exists()) {
                    throw new ApiError(422, 'invalid_code', 'An account with this email exists already. Sign in instead.', ['account' => 'existing']);
                }
                $codes->assertMaySignUp($email);
                $user = app(SignUp::class)->create(['name' => (string) $state['name'], 'email' => $email, 'password' => Str::password(40)],
                    $this->invitationForSignUp(), emailVerified: true, via: 'code', acceptedTerms: true, humanChecked: $code->human_checked_at !== null, ip: $ip,
                    language: App::getLocale(), adult: true);
                // The profile step showed the recording-consent words with the Terms.
                $user->forceFill(['consent_seen_at' => now()])->save();

                return $user;
            }));
        } catch (ApiError $e) {
            $this->signUpToken = null;
            $this->step = self::STEP_EMAIL;
            Notification::make()->title(self::codeError($e))->url(NoticeTargets::forError($e))->danger()->send();

            return null;
        }
        Filament::auth()->login($user);
        session()->regenerate();
        $this->redirect(GetTheApps::getUrl(panel: 'app'));

        return null;
    }

    /**
     * The words for an answer of EmailCodes (docs/API.md "Sign-up and sign-in with an email code") in the console's
     * language; the API's own words stay English. Each English line is the API's, word for word.
     */
    public static function codeError(ApiError $e): string
    {
        $extra = $e->extra();
        $left = $extra['attempts_left'] ?? null;

        return match ($e->apiCode()) {
            'invalid_code' => match (true) {
                is_int($left) && $left > 0 => trans_choice('That code is not right. :count try left.|That code is not right. :count tries left.', $left),
                is_int($left) => __('That code is not right. Ask for a new one.'),
                ($extra['account'] ?? null) === 'existing' => __('An account with this email exists already. Sign in instead.'),
                // EmailCodes::redeemSignUpToken ("This sign-up has expired. Start again with your email."), or any other
                // wording of the API's: its own words, in the console's language when they have a line.
                default => $e->said(),
            },
            'code_expired' => __('This code has expired. Ask for a new one.'),
            'resend_too_soon' => is_int($extra['resend_after'] ?? null)
                ? __('Wait :seconds seconds before asking for a new code.', ['seconds' => (string) $extra['resend_after']])
                : $e->said(),
            'too_many_attempts' => __('Too many codes asked for. Try again later.'),
            'turnstile_failed' => __('The check that you are not a robot did not pass. Try it again.'),
            'sign_up_closed' => __('Sign-up is by invitation only. Ask a workspace owner for an invitation.'),
            'email_not_allowed' => __('This email address cannot be used to sign up. Use your usual email address.'),
            'sign_up_limit' => __('Too many new accounts from this network today. Try again tomorrow.'),
            default => $e->said(),
        };
    }

    /** Whether the Turnstile check shows with the email, on the first step: on the sign-up page (since v1.6.2). */
    protected function asksForTurnstileFirst(): bool
    {
        return false;
    }

    /**
     * The form, then (on the first step) "or" and the other ways in, side by side: Continue with Google and a passkey
     * (since v1.6.2; they were render hooks under the form).
     */
    public function content(Schema $schema): Schema
    {
        return $schema->components([
            RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE),
            $this->getFormContentComponent(),
            $this->getMultiFactorChallengeFormContentComponent(),
            View::make('filament.auth.other-ways')
                ->visible(fn (): bool => $this->step === self::STEP_EMAIL && blank($this->userUndertakingMultiFactorAuthentication)),
            RenderHook::make(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER),
        ]);
    }

    /** The invitation the sign-up page was opened with (the Register page has one). */
    protected function invitationForSignUp(): ?WorkspaceInvitation
    {
        return null;
    }

    /**
     * Filament asks this once the password is right, in the same time box as a wrong one: only then is a suspended account
     * told why, so the email step and a wrong password say nothing of it. Asked anywhere else, it is just a no.
     */
    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        if ($user instanceof User && $user->isSuspended()) {
            if ($this->checkingPassword) {
                throw ValidationException::withMessages(['data.email' => self::suspended()]);
            }

            return false;
        }

        return parent::isUserAllowedToAccessPanel($user);
    }

    private function signInAs(User $user): LoginResponse
    {
        if ($user->isSuspended()) {
            throw ValidationException::withMessages(['data.code' => self::suspended()]);
        }
        if (! $this->isUserAllowedToAccessPanel($user)) {
            throw ValidationException::withMessages(['data.code' => __('This account cannot use the console. Ask a workspace owner to add you.')]);
        }
        if (! $user->hasVerifiedEmail()) {
            // The code proves the address, as the confirmation link does (and the welcome follows it).
            $user->markEmailAsVerified();
            event(new Verified($user));
        }
        app(SignInGuard::class)->clear((string) $this->confirmedEmail);
        Filament::auth()->login($user, (bool) ($this->data['remember'] ?? false));
        session()->regenerate();

        return app(LoginResponse::class);
    }

    /** "Use another email": back to the first step. */
    public function startOver(): void
    {
        $this->step = self::STEP_EMAIL;
        $this->existing = false;
        $this->signUpToken = null;
        $this->confirmedEmail = null;
        $this->userUndertakingMultiFactorAuthentication = null;
        $this->form->fill(['email' => $this->data['email'] ?? null]);
    }

    /**
     * Each step's tries are counted per network and email, so people behind one address (an office, a carrier's
     * shared address) do not use up each other's. Everyone on one network together has a looser cap per step
     * (PER_NETWORK_PER_MINUTE), at most LOOKUPS_PER_NETWORK_HOUR addresses looked up an hour, and at most
     * WRONG_PASSWORDS_PER_NETWORK wrong passwords in 15 minutes, whichever accounts they were for. The sign-in and
     * sign-up pages share the counts, and an IPv6 address counts by its /64 (IpNetwork). Filament's own password step
     * (`authenticate`) comes through here too; a wrong password also counts for the account itself (SignInGuard).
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
        $ip = (string) request()->ip();
        // [key, most tries, seconds a try counts; 0: only looked at here, counted elsewhere]
        $limits = [
            [self::networkKey($method.'|'.$this->limitedEmail()), (int) $maxAttempts, (int) $decaySeconds],
            [self::networkKey($method), self::PER_NETWORK_PER_MINUTE, 60],
        ];
        if ($method === 'continue') {
            $limits[] = [self::networkKey('lookups'), self::LOOKUPS_PER_NETWORK_HOUR, 3600];
        }
        if ($method === 'authenticate') {
            // A place among the network's wrong passwords, taken before the password is checked so that tries sent
            // at once cannot all pass; a try that was not a wrong password gives it back (withPassword).
            $limits[] = [self::networkKey('wrong-passwords'), self::WRONG_PASSWORDS_PER_NETWORK, SignInNetwork::WRONG_PASSWORD_SECONDS];
        }
        // Each count takes its place first and checks what it came to, so tries sent at once cannot pass together;
        // a try refused gives back what it took.
        $taken = [];
        foreach ($limits as [$key, $max, $decay]) {
            if (! SignInNetwork::take($key, $max, $decay)) {
                foreach ($taken as [$back, $backDecay]) {
                    SignInNetwork::giveBack($back, $backDecay);
                }

                throw new TooManyRequestsException($component, $method, $ip, SignInNetwork::secondsLeft($key));
            }
            $taken[] = [$key, $decay];
        }
        $this->wrongPasswordPlace = $method === 'authenticate';
    }

    /** A wrong email and password counts for the network too (WRONG_PASSWORDS_PER_NETWORK): it keeps its place. */
    protected function throwFailureValidationException(): never
    {
        if ($this->wrongPasswordPlace) {
            $this->wrongPasswordPlace = false;
        } else {
            RateLimiter::hit(self::networkKey('wrong-passwords'), SignInNetwork::WRONG_PASSWORD_SECONDS);
        }

        parent::throwFailureValidationException();
    }

    /** A password try that was not a wrong password (signed in, the two-step code asked, the form refused) gives its place back. */
    private function giveBackPasswordPlace(): void
    {
        if ($this->wrongPasswordPlace) {
            $this->wrongPasswordPlace = false;
            SignInNetwork::giveBack(self::networkKey('wrong-passwords'), SignInNetwork::WRONG_PASSWORD_SECONDS);
        }
    }

    /** A sign-in count of [$what] for the network the request comes from, the same on both pages and in the apps. */
    public static function networkKey(string $what, ?string $ip = null): string
    {
        return SignInNetwork::key($what, $ip);
    }

    /** The email the step's tries count for: the confirmed one, else the one typed (none yet: ''). */
    private function limitedEmail(): string
    {
        return $this->confirmedEmail ?? $this->email();
    }

    /**
     * A full count, in the page's own words rather than Filament's "Too many login attempts · Please try again in 888
     * seconds.": "failed sign-ins" where a password or code was checked, "tries" for the steps that look up or send, and
     * the wait in whole minutes, rounded up (a password lock is 15 minutes, a step's minute is 1).
     */
    protected function getRateLimitedNotification(TooManyRequestsException $exception): ?FilamentNotification
    {
        $minutes = max(1, (int) ceil((int) $exception->secondsUntilAvailable / 60));
        $title = in_array($exception->method, ['authenticate', 'checkCode', 'checkOtp'], true)
            ? trans_choice('Too many failed sign-ins. Try again in :count minute.|Too many failed sign-ins. Try again in :count minutes.', $minutes)
            : trans_choice('Too many tries. Try again in :count minute.|Too many tries. Try again in :count minutes.', $minutes);

        return Notification::make()->title($title)->danger();
    }

    private function limited(int $perMinute, string $method = 'authenticate'): bool
    {
        try {
            $this->rateLimit($perMinute, method: $method);

            return true;
        } catch (TooManyRequestsException $exception) {
            $this->getRateLimitedNotification($exception)?->send();

            return false;
        }
    }

    private function email(): string
    {
        return EmailCodes::normalize(is_string($this->data['email'] ?? null) ? $this->data['email'] : '');
    }

    /**
     * The password is checked for the account whose stored address is the one typed (User::byEmail).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function getCredentialsFromFormData(#[\SensitiveParameter] array $data): array
    {
        return ['email' => User::byEmail($this->email())->email ?? $this->email(), 'password' => $data['password']];
    }

    public function form(Schema $schema): Schema
    {
        $turnstile = app(Turnstile::class);

        return $schema->components([
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            View::make('filament.auth.turnstile')->viewData(['siteKey' => $turnstile->siteKey()])
                ->visible(fn (): bool => $turnstile->active() && ($this->step === self::STEP_HUMAN || ($this->step === self::STEP_EMAIL && $this->asksForTurnstileFirst()))),
            Hidden::make('turnstile'),
            TextInput::make('code')->label(__('Code from the email'))->placeholder(__('6 digits'))
                ->required(fn (): bool => in_array($this->step, [self::STEP_CODE, self::STEP_OTP], true))
                ->autocomplete('one-time-code')->extraInputAttributes(['inputmode' => 'numeric', 'maxlength' => '9'] + self::FOCUS_WHEN_SHOWN)
                ->maxLength(9)
                ->visible(fn (): bool => $this->step === self::STEP_CODE),
            TextInput::make('otp')->label(__('Code from your authenticator app'))->helperText(__('Or one of your recovery codes.'))
                ->required(fn (): bool => $this->step === self::STEP_OTP)->autocomplete('one-time-code')->maxLength(64)
                ->extraInputAttributes(self::FOCUS_WHEN_SHOWN)
                ->visible(fn (): bool => $this->step === self::STEP_OTP),
            TextInput::make('name')->label(__('Your name'))->required(fn (): bool => $this->step === self::STEP_PROFILE)->maxLength(120)->autocomplete('name')
                ->extraInputAttributes(self::FOCUS_WHEN_SHOWN)
                ->visible(fn (): bool => $this->step === self::STEP_PROFILE),
            Text::make(__(RecordingConsent::TEXT))->visible(fn (): bool => $this->step === self::STEP_PROFILE),
            Checkbox::make('accept_terms')
                // One sentence; each link is made around its own words (escaped), the address never inside the words.
                ->label(new HtmlString(__('I accept the <terms>Terms</terms> and the <privacy>Privacy Policy</privacy>', [
                    'terms' => fn (string $words): string => '<a href="'.e(route('legal.terms')).'" target="_blank" class="underline">'.e($words).'</a>',
                    'privacy' => fn (string $words): string => '<a href="'.e(route('legal.privacy')).'" target="_blank" class="underline">'.e($words).'</a>',
                ])))
                ->accepted(fn (): bool => $this->step === self::STEP_PROFILE)
                ->validationMessages(['accepted' => __('Accept the Terms and the Privacy Policy to make your account.')])
                ->visible(fn (): bool => $this->step === self::STEP_PROFILE),
            Checkbox::make('adult')->label(__('I am 18 or older'))
                ->accepted(fn (): bool => $this->step === self::STEP_PROFILE)
                ->validationMessages(['accepted' => __('You must be 18 or older to make an account.')])
                ->visible(fn (): bool => $this->step === self::STEP_PROFILE),
            $this->getRememberFormComponent(),
        ]);
    }

    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label(__('Email'))
            ->email()
            ->required()
            ->maxLength(255)
            // Since v1.6.2 a saved passkey is offered from the email box itself (WebAuthn conditional mediation).
            ->autocomplete('username webauthn')
            ->autofocus()
            ->readOnly(fn (): bool => $this->step !== self::STEP_EMAIL)
            ->hintAction(Action::make('startOver')->label(__('Use another email'))->action(fn () => $this->startOver())
                ->visible(fn (): bool => $this->step !== self::STEP_EMAIL));
    }

    protected function getPasswordFormComponent(): Component
    {
        /** @var TextInput $field */
        $field = parent::getPasswordFormComponent();

        return $field->extraInputAttributes(self::FOCUS_WHEN_SHOWN, merge: true)
            ->visible(fn (): bool => $this->step === self::STEP_PASSWORD);
    }

    protected function getRememberFormComponent(): Component
    {
        return Checkbox::make('remember')->label(__('Keep me signed in'))
            ->visible(fn (): bool => in_array($this->step, [self::STEP_PASSWORD, self::STEP_CODE], true));
    }

    protected function getFormActions(): array
    {
        return [
            // The label follows the step (a closure: the actions are made once for the page).
            $this->getAuthenticateFormAction()->label(fn (): string => match ($this->step) {
                self::STEP_PASSWORD => __('Sign in'),
                self::STEP_HUMAN => __('Email me a code'),
                self::STEP_PROFILE => __('Create my account'),
                default => __('Continue'),
            }),
            Action::make('emailMeACode')->label(__('Email me a code instead'))->link()->color('gray')
                ->visible(fn (): bool => $this->step === self::STEP_PASSWORD)
                ->action(fn () => $this->emailCode()),
            Action::make('sendAgain')->label(__('Send a new code'))->link()->color('gray')
                ->visible(fn (): bool => $this->step === self::STEP_CODE)
                ->action(fn () => $this->emailCode()),
        ];
    }

    public function getHeading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getHeading();
        }

        return match ($this->step) {
            self::STEP_PASSWORD => __('Welcome back'),
            self::STEP_HUMAN => __('One quick check'),
            self::STEP_CODE => __('Check your email'),
            self::STEP_OTP => __('Two-step sign-in'),
            self::STEP_PROFILE => __('Create your account'),
            default => __('Sign in or create an account'),
        };
    }

    public function getSubheading(): string|Htmlable|null
    {
        if (filled($this->userUndertakingMultiFactorAuthentication)) {
            return parent::getSubheading();
        }

        return match ($this->step) {
            self::STEP_CODE => __('We sent a 6-digit code to :email. It works for 10 minutes.', ['email' => (string) $this->confirmedEmail]),
            self::STEP_HUMAN => __('Confirm you are not a robot, then we email you a code.'),
            self::STEP_OTP => __('Enter the code from your authenticator app.'),
            self::STEP_PROFILE => __('Last step: your name, and the Terms.'),
            self::STEP_PASSWORD => null,
            default => app(SignUp::class)->mode() === SignUp::ANYONE ? __('Enter your email. New here? We will make your free account.') : __('Enter your email to continue.'),
        };
    }

    /** The suspended account's line, with our support address (since launch, 2.3, PR-M10). */
    private static function suspended(): string
    {
        return EnsureNotSuspended::message();
    }
}
