<?php

declare(strict_types=1);

namespace App\Filament\Auth\Settings;

use App\Exceptions\ApiError;
use App\Filament\Auth\AppAuthentication;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Security;
use App\Filament\Support\Notice as Notification;
use App\Filament\Support\SettingsContext;
use App\Mail\SecurityChangeMail;
use App\Models\KnownBrowser;
use App\Models\Passkey;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\AccountSessions;
use App\Services\Accounts\GoogleSignIn;
use App\Services\Accounts\WebProof;
use App\Services\AuditLog;
use App\Services\Passkeys;
use App\Services\WebSessions;
use App\Support\Brand;
use App\Support\ClientCountry;
use App\Support\Formats;
use App\Support\Limits;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\App\Actions\DisableAppAuthenticationAction;
use Filament\Auth\MultiFactor\App\Actions\RegenerateAppAuthenticationRecoveryCodesAction;
use Filament\Auth\MultiFactor\App\Actions\SetUpAppAuthenticationAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\Rules\Password as PasswordRule;
use Illuminate\Validation\ValidationException;
use SensitiveParameter;

/**
 * Settings › Sign-in & security: the password, two-step sign-in, recovery codes, passkeys, Google, the browsers
 * signed in, the sign-in activity and Sign out everywhere. Since QA-H03 adding a passkey and unlinking Google ask the
 * person to confirm it is them first, as the apps do (AccountProof), and the account holder is emailed about both.
 */
trait ManagesSecurityPages
{
    /** @return array<string, mixed> */
    public function securityData(): array
    {
        $user = $this->account();

        return [
            'twoStep' => $user->hasTwoFactor(),
            'hasPassword' => $user->has_password !== false,
            'google' => app(GoogleSignIn::class)->configured() || $user->google_id !== null,
            'googleLinked' => $user->google_id !== null,
            'googleUrl' => route('auth.google.redirect', ['intent' => 'link']),
            'googleConfigured' => app(GoogleSignIn::class)->configured(),
            'passkeysOn' => $this->context()->flag('full_console'),
            'passkeys' => Passkey::query()->where('user_id', $user->id)->latest()->get()->map(fn (Passkey $p): array => [
                'id' => $p->id, 'name' => $p->name,
                'value' => $p->last_used_at !== null ? __('Used :when', ['when' => Formats::ago($p->last_used_at)]) : __('Added :date', ['date' => Formats::shortDate($p->created_at)]),
            ])->all(),
            'maxPasskeys' => Passkeys::MAX_PER_USER,
            'browsersOn' => WebSessions::available(),
            'browsers' => $this->browsersWithCountry(),
            'activityUrl' => $this->context()->flag('full_console') ? Security::getUrl(panel: 'app') : null,
        ];
    }

    /** Password: a new one twice, and the current one when the account has one. */
    public function changePasswordAction(): Action
    {
        return Action::make('changePassword')
            ->label(__('Password'))
            ->modalHeading(fn (): string => $this->account()->has_password !== false ? __('Change password') : __('Choose a password'))
            ->modalWidth('md')
            // Since QA-H03 an account with no password (made with Google or a code) proves itself first, as the apps
            // ask (AccountProfileController::password): a code by email, or from the authenticator app.
            ->beforeFormFilled(fn () => $this->account()->has_password !== false ? null : $this->sendProofCodeWhenNeeded())
            ->schema(fn (): array => [
                TextInput::make('currentPassword')->label(__('Current password'))
                    ->password()->revealable(filament()->arePasswordsRevealable())->autocomplete('current-password')
                    ->currentPassword(guard: Filament::getAuthGuard())->required()
                    ->visible(fn (): bool => $this->account()->has_password !== false),
                TextInput::make('password')->label(__('New password'))
                    ->password()->revealable(filament()->arePasswordsRevealable())->autocomplete('new-password')
                    ->rule(PasswordRule::default())->required()->same('passwordConfirmation'),
                TextInput::make('passwordConfirmation')->label(__('Confirm the new password'))
                    ->password()->revealable(filament()->arePasswordsRevealable())->autocomplete('new-password')->required(),
                ...($this->account()->has_password !== false ? [] : [$this->proofField()]),
            ])
            ->modalSubmitActionLabel(fn (): string => $this->account()->has_password !== false ? __('Change password') : __('Set password'))
            ->action(function (#[SensitiveParameter] array $data, Schema $schema): void {
                if ($this->account()->has_password === false) {
                    $this->checkProof($data, $schema);
                }
                $hash = Hash::make((string) $data['password']);
                $this->account()->forceFill(['password' => $hash])->save();
                if (request()->hasSession()) {
                    request()->session()->put(['password_hash_'.Filament::getAuthGuard() => $hash]);
                }
                // As the apps do (AccountProfileController::password): the account holder hears of it.
                $this->tellAccountHolder(SecurityChangeMail::PASSWORD_CHANGED);
                Notification::make()->title(__('Password saved'))->success()->send();
            });
    }

    private function appAuthentication(): AppAuthentication
    {
        foreach (Filament::getMultiFactorAuthenticationProviders() as $provider) {
            if ($provider instanceof AppAuthentication) {
                return $provider;
            }
        }

        return AppAuthentication::make()->recoverable()->brandName(Brand::name());
    }

    /**
     * Two-step sign-in, set up with an authenticator app. Since QA-H03 only after "Confirm it's you" in the last 10
     * minutes (setUpTwoStep): without it the set-up does not open, so a signed-in browser alone cannot tie the
     * account to its own authenticator.
     */
    public function setUpAppAuthenticationAction(): Action
    {
        return SetUpAppAuthenticationAction::make($this->appAuthentication())->after(function (): void {
            SettingsContext::forget();
            $this->tellAccountHolder(SecurityChangeMail::TWO_FACTOR_ON);
        })
            ->disabled(fn (): bool => ! WebProof::fresh())
            // Filament's set-up asks for the current password too, which an account made with Google or a code does
            // not have: the proof just given stands in for it. The field stays (Filament looks it up for its rate
            // limit) but is out of sight and no longer required; anything typed into it is still checked.
            ->modifyWizardUsing(function (Wizard $wizard): Wizard {
                $steps = $wizard->getDefaultChildComponents();
                foreach (is_array($steps) ? $steps : [] as $step) {
                    $components = $step instanceof Component ? $step->getDefaultChildComponents() : [];
                    foreach (is_array($components) ? $components : [] as $component) {
                        if ($component instanceof TextInput && $component->getName() === 'password') {
                            $component->required(fn (): bool => ! WebProof::fresh())
                                ->extraFieldWrapperAttributes(fn (): array => WebProof::fresh() ? ['style' => 'display: none'] : []);
                        }
                    }
                }

                return $wizard->hiddenHeader();
            });
    }

    /** Two-step sign-in › Off: "Confirm it's you" first (unless done in the last 10 minutes), then the set-up. */
    public function setUpTwoStep(): void
    {
        WebProof::fresh() ? $this->mountAction('setUpAppAuthentication') : $this->mountAction('confirmIdentity', ['then' => 'two_step']);
    }

    public function regenerateAppAuthenticationRecoveryCodesAction(): Action
    {
        return RegenerateAppAuthenticationRecoveryCodesAction::make($this->appAuthentication())
            ->after(fn () => $this->tellAccountHolder(SecurityChangeMail::RECOVERY_CODES));
    }

    public function disableAppAuthenticationAction(): Action
    {
        return DisableAppAuthenticationAction::make($this->appAuthentication())->after(function (): void {
            SettingsContext::forget();
            $this->tellAccountHolder(SecurityChangeMail::TWO_FACTOR_OFF);
        });
    }

    /** Google sign-in › Unlink, with the proof the account can give (QA-H03). */
    public function unlinkGoogleAction(): Action
    {
        return Action::make('unlinkGoogle')->label(__('Unlink'))->color('danger')
            ->modalIcon(null)->modalHeading(__('Unlink Google?'))->modalWidth('md')
            ->modalDescription(__('Google will no longer sign you in. You sign in with your password or a passkey.'))
            // Asked before anything else (no code is emailed for an unlink that cannot happen), and again on Unlink.
            ->beforeFormFilled(function (Action $action): void {
                $this->refuseIfGoogleIsTheOnlyWayIn($action);
                $this->sendProofCodeWhenNeeded();
            })
            ->schema(fn (): array => [$this->proofField()])
            ->modalSubmitActionLabel(__('Unlink'))
            ->action(function (array $data, Schema $schema, Action $action): void {
                $this->refuseIfGoogleIsTheOnlyWayIn($action);
                $this->checkProof($data, $schema);
                $this->account()->forceFill(['google_id' => null])->save();
                app(AuditLog::class)->record('google_unlinked', $this->account()->id, $this->account());
                $this->tellAccountHolder(SecurityChangeMail::GOOGLE_UNLINKED);
                Notification::make()->title(__('Google unlinked'))->success()->send();
            });
    }

    /** As the apps (AccountSecurityController::unlinkGoogle, 409 last_sign_in_method): with no password and no passkey, Google stays. */
    private function refuseIfGoogleIsTheOnlyWayIn(Action $action): void
    {
        $user = $this->account();
        if (AccountProof::hasPassword($user) || Passkey::query()->where('user_id', $user->id)->exists()) {
            return;
        }
        Notification::make()->title(__('Google is your only way to sign in'))
            ->body(__('Choose a password or add a passkey first.'))->warning()->send();
        $action->cancel();
    }

    /**
     * "Confirm it's you" before a passkey is added, a Google account is linked or two-step sign-in is set up (QA-H03):
     * the proof counts for 10 minutes in this browser (WebProof). Then the page asks for a tap on Add for the passkey
     * (el-proof-confirmed), goes to Google (then = google), or opens the two-step set-up (then = two_step).
     */
    public function confirmIdentityAction(): Action
    {
        return Action::make('confirmIdentity')->label(__('Confirm it’s you'))
            ->modalIcon(null)->modalHeading(__('Confirm it’s you'))->modalWidth('md')
            ->modalDescription(fn (array $arguments): string => match ($arguments['then'] ?? null) {
                'google' => match ($this->proofKind()) {
                    'otp' => __('To link Google, enter a code from your authenticator app.'),
                    'email_code' => __('To link Google, enter the code we just emailed you.'),
                    default => __('To link Google, enter your password.'),
                },
                'two_step' => $this->proofKind() === 'email_code' ? __('To turn on two-step sign-in, enter the code we just emailed you.')
                    : __('To turn on two-step sign-in, enter your password.'),
                default => match ($this->proofKind()) {
                    'otp' => __('To add a passkey, enter a code from your authenticator app.'),
                    'email_code' => __('To add a passkey, enter the code we just emailed you.'),
                    default => __('To add a passkey, enter your password.'),
                },
            })
            ->beforeFormFilled(fn () => $this->sendProofCodeWhenNeeded())
            ->schema(fn (): array => [$this->proofField()])
            ->modalSubmitActionLabel(__('Continue'))
            ->action(function (array $arguments, array $data, Schema $schema): void {
                $this->checkProof($data, $schema);
                WebProof::remember();
                if (($arguments['then'] ?? null) === 'google') {
                    $this->redirect(route('auth.google.redirect', ['intent' => 'link']));

                    return;
                }
                if (($arguments['then'] ?? null) === 'two_step') {
                    $this->replaceMountedAction('setUpAppAuthentication');

                    return;
                }
                // The passkey waits for a tap on Add: a browser makes one only right after a tap (Safari refuses otherwise).
                $this->dispatch('el-proof-confirmed');
            });
    }

    /** Google sign-in › Link: straight to Google after a recent "Confirm it's you", else that first. */
    public function linkGoogle(): void
    {
        if (WebProof::fresh()) {
            $this->redirect(route('auth.google.redirect', ['intent' => 'link']));

            return;
        }
        $this->mountAction('confirmIdentity', ['then' => 'google']);
    }

    /**
     * Options for `navigator.credentials.create()`, kept in the session until the answer comes back. Empty until the
     * person confirmed it is them in the last 10 minutes: the page then opens "Confirm it's you" (QA-H03), so a
     * signed-in browser alone cannot add a way into the account.
     */
    public function passkeyOptions(): string
    {
        if (! WebProof::fresh()) {
            return '';
        }

        return app(Passkeys::class)->registrationOptions($this->account());
    }

    /** @param array<string, mixed> $credential */
    public function savePasskey(array $credential, string $name = ''): void
    {
        // The proof is checked again here: options asked for in time do not carry a passkey past its 10 minutes.
        $passkey = WebProof::fresh() ? app(Passkeys::class)->register($this->account(), (string) json_encode($credential), $name) : null;
        if ($passkey === null) {
            Notification::make()->title(__("Couldn't add that passkey"))->body(__('Try again, or use another device.'))->danger()->send();

            return;
        }
        $this->tellAccountHolder(SecurityChangeMail::PASSKEY_ADDED, $passkey->name);
        Notification::make()->title(__('Passkey added'))->body(__('“:name” can now sign you in.', ['name' => $passkey->name]))->success()->send();
    }

    /** The one proof this account can give (AccountProof::accepts): otp with two-step on, else password, else email_code. */
    private function proofKind(): string
    {
        return AccountProof::accepts($this->account())[0] ?? 'password';
    }

    /** The proof's field: only required here, checked by checkProof() once the other fields of its dialog are right. */
    private function proofField(): TextInput
    {
        $field = TextInput::make('proof')->required()->maxLength(255);

        return match ($this->proofKind()) {
            'otp' => $field->label(__('Code from your authenticator app'))->helperText(__('Or one of your recovery codes.'))
                ->autocomplete('one-time-code')->extraInputAttributes(['dir' => 'ltr']),
            'email_code' => $field->label(__('Code from your email'))->helperText(__('Sent to :email. It works for 10 minutes.', ['email' => $this->account()->email]))
                ->autocomplete('one-time-code')->extraInputAttributes(['inputmode' => 'numeric', 'dir' => 'ltr']),
            default => $field->label(__('Your password'))->password()->revealable(filament()->arePasswordsRevealable())->autocomplete('current-password'),
        };
    }

    /**
     * Checks the proof with AccountProof, as the apps' are (wrong tries count like failed sign-ins: 5 in 15 minutes lock
     * the address for a while). Called first in an action, so after every other field passed: a new password that does
     * not match never uses up an emailed code. A wrong proof is the field's error.
     *
     * @param  array<string, mixed>  $data
     */
    private function checkProof(#[SensitiveParameter] array $data, Schema $schema): void
    {
        $kind = $this->proofKind();
        $value = is_string($data['proof'] ?? null) ? $data['proof'] : '';
        try {
            app(AccountProof::class)->check($this->account(), [$kind => $kind === 'password' ? $value : trim($value)]);
        } catch (ApiError $e) {
            $field = $schema->getComponent('proof');
            throw ValidationException::withMessages([($field instanceof TextInput ? $field->getStatePath() : 'proof') => __($e->getMessage())]);
        }
    }

    /** An account with no password and no two-step proves itself with a code by email, sent as the dialog opens (5 an hour). */
    private function sendProofCodeWhenNeeded(): void
    {
        if ($this->proofKind() !== 'email_code') {
            return;
        }
        $user = $this->account();
        $sent = Limits::attempt('web-proof-code:'.$user->id, 5, fn () => app(AccountProof::class)->sendCode($user), 3600);
        if ($sent === false) {
            Notification::make()->title(__('Too many codes'))->body(__('Use the last code we sent, or try again in an hour.'))->warning()->send();
        }
    }

    /** The account holder hears of a way to sign in added or changed on the website (SecurityChangeMail). */
    private function tellAccountHolder(string $change, ?string $passkey = null): void
    {
        $user = $this->account();
        Mail::to($user->email)->locale($user->preferredLocale())->queue(new SecurityChangeMail($change, WebSessions::describe((string) request()->userAgent()),
            EditProfile::settingsUrl('security'), $passkey, web: true));
    }

    /**
     * Passkeys › Remove. Since the pre-launch audit with the proof adding one takes (WebProof, 10 minutes in this
     * browser), asked in this dialog when there is none, and the account holder is emailed, as from the apps.
     */
    public function removePasskeyAction(): Action
    {
        return Action::make('removePasskey')->label(__('Remove'))->color('danger')
            ->modalIcon(null)->modalHeading(__('Remove this passkey?'))->modalWidth('md')
            ->modalDescription(fn (): string => WebProof::fresh() ? __('It will no longer sign you in.')
                : __('It will no longer sign you in.').' '.match ($this->proofKind()) {
                    'otp' => __('To remove it, enter a code from your authenticator app.'),
                    'email_code' => __('To remove it, enter the code we just emailed you.'),
                    default => __('To remove it, enter your password.'),
                })
            // Asked before anything else (no code is emailed for a removal that cannot happen).
            ->beforeFormFilled(function (array $arguments, Action $action): void {
                if ($this->refuseIfPasskeyIsTheOnlyWayIn((string) ($arguments['passkey'] ?? ''))) {
                    $action->cancel();
                }
                if (! WebProof::fresh()) {
                    $this->sendProofCodeWhenNeeded();
                }
            })
            ->schema(fn (): array => WebProof::fresh() ? [] : [$this->proofField()])
            ->modalSubmitActionLabel(__('Remove'))
            // No schema while the proof is recent (the dialog has no field then).
            ->action(function (array $arguments, array $data, ?Schema $schema): void {
                if (! WebProof::fresh() && $schema instanceof Schema) {
                    $this->checkProof($data, $schema);
                    WebProof::remember();
                }
                $this->removePasskey((string) ($arguments['passkey'] ?? ''));
            });
    }

    /** Removes one of the account's passkeys; without a recent proof the Remove dialog asks for it first. */
    public function removePasskey(string $id): void
    {
        if ($this->refuseIfPasskeyIsTheOnlyWayIn($id)) {
            return;
        }
        if (! WebProof::fresh()) {
            $this->mountAction('removePasskey', ['passkey' => $id]);

            return;
        }
        $user = $this->account();
        $name = Passkey::query()->where('user_id', $user->id)->whereKey($id)->value('name');
        if (app(Passkeys::class)->remove($user, $id)) {
            $this->tellAccountHolder(SecurityChangeMail::PASSKEY_REMOVED, is_string($name) ? $name : null);
            Notification::make()->title(__('Passkey removed'))->success()->send();
        }
    }

    /** As the apps (AccountSecurityController::removePasskey, 409 last_sign_in_method): says so, and whether it is. */
    private function refuseIfPasskeyIsTheOnlyWayIn(string $id): bool
    {
        $user = $this->account();
        $others = Passkey::query()->where('user_id', $user->id)->whereKeyNot($id)->exists();
        if (AccountProof::hasPassword($user) || $user->google_id !== null || $others
            || ! Passkey::query()->where('user_id', $user->id)->whereKey($id)->exists()) {
            return false;
        }
        Notification::make()->title(__('This passkey is your only way to sign in'))->body(__('Choose a password first.'))->warning()->send();

        return true;
    }

    /** Signed-in browsers › Sign out, confirmed. */
    public function signOutBrowserAction(): Action
    {
        return Action::make('signOutBrowser')->label(__('Sign out'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)->modalHeading(__('Sign out this browser?'))
            ->modalDescription(__('It will need to sign in again.'))->modalSubmitActionLabel(__('Sign out'))
            ->action(fn (array $arguments) => $this->signOutBrowser((string) ($arguments['browser'] ?? '')));
    }

    public function signOutBrowser(string $id): void
    {
        $sessions = app(WebSessions::class);
        $session = $sessions->sessionOf($this->account()->id, $id);
        $done = $session !== null && $sessions->revoke($this->account()->id, $session, session()->getId());
        Notification::make()->title($done ? __('Browser signed out') : __('That browser was already signed out'))->success()->send();
    }

    /** Sign out everywhere: every phone, computer, browser and connected app, this browser too. */
    public function signOutEverywhereAction(): Action
    {
        return Action::make('signOutEverywhere')->label(__('Sign out everywhere'))->color('danger')
            ->requiresConfirmation()->modalIcon(null)->modalHeading(__('Sign out everywhere?'))
            ->modalDescription(__("You'll be signed out on every phone, computer and browser, including this one."))
            ->modalSubmitActionLabel(__('Sign out everywhere'))
            ->action(function (): void {
                app(AccountSessions::class)->signOutEverywhere($this->account());
                Filament::auth()->logout();
                session()->invalidate();
                session()->regenerateToken();
                $this->redirect(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
            });
    }

    /**
     * The console browsers with the country of their address when the server's proxy named it.
     *
     * @return list<array<string, mixed>>
     */
    private function browsersWithCountry(): array
    {
        if (! WebSessions::available()) {
            return [];
        }
        $browsers = app(WebSessions::class)->list($this->account()->id, session()->getId());
        $countries = KnownBrowser::query()->where('user_id', $this->account()->id)->whereNotNull('country')
            ->whereIn('ip', array_values(array_filter(array_column($browsers, 'ip'))))
            ->orderByDesc('last_used_at')->get(['ip', 'country'])->unique('ip')->pluck('country', 'ip');

        // The page shows each browser by its public id: another browser's session id would sign in as the person.
        return array_map(fn (array $browser): array => [
            ...$browser,
            'id' => WebSessions::publicId($this->account()->id, $browser['id']),
            'country' => $browser['current'] ? (ClientCountry::of(request()) ?? $countries[$browser['ip']] ?? null) : ($countries[$browser['ip']] ?? null),
        ], $browsers);
    }
}
