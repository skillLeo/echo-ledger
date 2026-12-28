<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Exceptions\ApiError;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\GetTheApps;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\VisitorLanguage;
use App\Mail\SecurityChangeMail;
use App\Models\User;
use App\Services\Accounts\EmailCodes;
use App\Services\Accounts\GoogleSignIn;
use App\Services\Accounts\InviteLinks;
use App\Services\Accounts\JoinSession;
use App\Services\Accounts\SignInGuard;
use App\Services\Accounts\SignUp;
use App\Services\Accounts\TwoFactorCodes;
use App\Services\Accounts\WebProof;
use App\Services\AuditLog;
use App\Services\Entitlements\Trials;
use App\Services\WebSessions;
use App\Support\Brand;
use Filament\Facades\Filament;
use Illuminate\Contracts\View\View;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Laravel\Socialite\Two\AbstractProvider;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * "Sign in with Google" on the console (since v1.5). A Google account already linked signs in (with the two-step code
 * when the account has two-step sign-in: Google stands in for the password, never for the second step). A verified
 * Google address that matches an account not linked yet links only after that account's password, or its two-step
 * code, is given here: never silently. A new address makes an account only while sign-up allows it, and only after the
 * tick "I am 18 or older" (Google says nothing about age). From the
 * profile, a signed-in person links the Google account they choose; on /account/delete, an account linked to Google
 * may confirm with it instead of a password (one made with Google has none it knows).
 */
final class GoogleController extends Controller
{
    /** Minutes a "confirm it is you" step waits after Google answered. */
    private const PENDING_MINUTES = 10;

    public function __construct(
        private readonly GoogleSignIn $google,
        private readonly AuditLog $audit,
        private readonly SignInGuard $guard,
        private readonly TwoFactorCodes $codes,
    ) {}

    public function redirect(Request $request): Response
    {
        abort_unless($this->google->configured(), 404);
        $signedIn = Auth::guard('web')->check();
        $intent = match (true) {
            $signedIn && $request->query('intent') === 'link' => 'link',
            $signedIn && $request->query('intent') === 'confirm' => 'confirm',
            default => 'sign-in',
        };
        if ($intent === 'link' && $this->unconfirmed(Auth::guard('web')->user())) {
            return $this->notLinked();
        }
        if ($intent === 'link' && ! WebProof::fresh()) {
            return $this->proofFirst();
        }
        $request->session()->put('google.intent', $intent);
        $provider = $this->google->provider();
        // Confirming it is you: Google asks which account, rather than taking whichever is open in the browser.
        if ($intent === 'confirm' && $provider instanceof AbstractProvider) {
            $provider->with(['prompt' => 'select_account']);
        }

        return $provider->redirect();
    }

    public function callback(Request $request): Response
    {
        abort_unless($this->google->configured(), 404);
        $intent = $request->session()->pull('google.intent', 'sign-in');
        $signedIn = Auth::guard('web')->user();
        $confirming = $intent === 'confirm' && $signedIn instanceof User;
        if ($request->query('error') !== null) {
            return $confirming ? $this->backToDelete(__('Google did not confirm it. Nothing changed.'))
                : $this->message(__('Google sign-in was cancelled'), __('Nothing changed. You can sign in with your password or try Google again.'));
        }
        try {
            $profile = $this->google->profile($this->google->provider()->user());
        } catch (Throwable) {
            return $confirming ? $this->backToDelete(__('Google did not confirm it. Try again.'))
                : $this->message(__('Google sign-in did not finish'), __('Google did not confirm the sign-in. Try again from the sign-in page.'));
        }
        if ($profile['id'] === '') {
            return $confirming ? $this->backToDelete(__('Google did not say which account it was. Try again.'))
                : $this->message(__('Google sign-in did not finish'), __('Google did not say which account signed in. Try again.'));
        }

        if ($intent === 'link' && $signedIn instanceof User) {
            return match (true) {
                $this->unconfirmed($signedIn) => $this->notLinked(),
                // Since QA-H03: "Confirm it's you" in the last 10 minutes, on the way back from Google too.
                ! WebProof::fresh() => $this->proofFirst(),
                default => $this->linkSignedIn($signedIn, $profile['id']),
            };
        }
        if ($confirming) {
            return $this->confirmSignedIn($request, $signedIn, $profile['id']);
        }

        return $this->enter($request, $profile, adult: false);
    }

    /**
     * Signs in the person Google answered with, or makes their account. A new address is first asked for the tick "I am 18
     * or older": its profile waits in the session (adultForm()), and with [$adult] it comes back here, through every check
     * again.
     *
     * @param  array{id: string, email: string, name: string, verified: bool}  $profile
     */
    private function enter(Request $request, array $profile, bool $adult): Response
    {
        $linked = User::query()->where('google_id', $profile['id'])->first();
        if ($linked instanceof User) {
            return match (true) {
                // Since the pre-launch audit, as the password sign-in: before any code is asked for.
                $linked->isSuspended() => $this->suspended(),
                $linked->hasTwoFactor() => $this->pending($request, $linked, $profile, link: false),
                default => $this->signIn($request, $linked),
            };
        }
        if (! $profile['verified'] || $profile['email'] === '') {
            return $this->message(__('That Google address is not verified'), __('Google has not confirmed this address, so it cannot sign in here. Sign in with your password instead.'));
        }
        $existing = User::byEmail($profile['email']);
        if ($existing instanceof User) {
            return $existing->isSuspended() ? $this->suspended() : $this->pending($request, $existing, $profile, link: true);
        }
        if (User::lookAlikeTaken($profile['email'])) {
            return $this->message(__('This address cannot be used'), __('This email address cannot be used to sign up. Use your usual email address.'));
        }
        $signUp = app(SignUp::class);
        // The invite link the visitor opened lets the sign-up through while it is by invitation and joins its team, as
        // the email code's sign-up does (SignUp::withLink).
        $link = app(InviteLinks::class)->find(JoinSession::token());
        SignUp::withLink($link);
        if (! $signUp->allows($profile['email'])) {
            return $this->message(__('No account uses this address'), __('Sign-up is by invitation only. Ask a workspace owner to invite you.'));
        }
        // Since the follow-up review, every other gate of the email sign-up, with its words: the allowed domains, no
        // throwaway or reserved address, and one of the network's new accounts for today (taken first, given back
        // when none is made).
        $codes = app(EmailCodes::class);
        try {
            $codes->assertMaySignUp($profile['email']);
            if (! $adult) {
                $request->session()->put('google.new', [...$profile, 'until' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp()]);

                return redirect()->route('auth.google.adult');
            }
            $user = $codes->withSignUpPlace($request->ip(), fn (): User => $signUp->create(['name' => $profile['name'], 'email' => $profile['email'],
                'password' => Str::password(40), 'google_id' => $profile['id']], emailVerified: true, via: 'google', ip: $request->ip(), language: VisitorLanguage::of($request), adult: true));
        } catch (ApiError $e) {
            return $this->message(...self::refusal($e));
        } catch (UniqueConstraintViolationException $e) {
            // The button pressed twice: the first press made this person's account a moment ago.
            $user = User::query()->where('google_id', $profile['id'])->first() ?? throw $e;
        }
        if ($link !== null) {
            // Then the apps, as after the email code's sign-up (they joined already).
            $request->session()->put('url.intended', GetTheApps::getUrl(panel: 'app'));
        }

        return $this->signIn($request, $user);
    }

    /** "I am 18 or older" for the new address that waits. */
    public function adultForm(Request $request): View|RedirectResponse
    {
        $profile = $this->newProfile($request);

        return $profile === null ? redirect()->to(Filament::getPanel('app')->getLoginUrl() ?? '/app/login') : view('auth.google-adult', ['email' => $profile['email']]);
    }

    public function adult(Request $request): Response
    {
        $profile = $this->newProfile($request);
        if ($profile === null) {
            return redirect()->to(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
        }
        if (! $request->boolean('adult')) {
            return response()->view('auth.google-adult', ['email' => $profile['email'], 'error' => __('You must be 18 or older to make an account.')], 422);
        }
        $request->session()->forget('google.new');

        return $this->enter($request, $profile, adult: true);
    }

    public function confirmForm(Request $request): View|RedirectResponse
    {
        $pending = $this->pendingUser($request);
        if ($pending === null) {
            return redirect()->to(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
        }
        [$user, $state] = $pending;

        return view('auth.google-confirm', ['email' => $user->email, 'link' => (bool) $state['link'], 'twoFactor' => $user->hasTwoFactor()]);
    }

    public function confirm(Request $request): View|Response
    {
        $pending = $this->pendingUser($request);
        if ($pending === null) {
            return redirect()->to(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
        }
        [$user, $state] = $pending;
        $data = $request->validate(['password' => ['nullable', 'string', 'max:4096'], 'code' => ['nullable', 'string', 'max:64']]);
        // Counted before it is checked (SignInGuard::claim), so tries sent at once cannot all pass.
        if (! $this->guard->tryClaim($user->email)) {
            return $this->confirmAgain($user, $state, __('Too many tries. Wait a few minutes, then try again.'));
        }
        // With two-step sign-in the code is the proof (Google already stood in for the password); without it, the password.
        $ok = $user->hasTwoFactor()
            ? filled($data['code'] ?? null) && $this->codes->verify($user, (string) $data['code'])
            : (bool) $state['link'] && filled($data['password'] ?? null) && Hash::check((string) $data['password'], $user->password);
        if (! $ok) {
            $this->guard->claimedFailed($user->email, $user->id);
            $this->audit->record('login_failed', $user->id, null, 'Google sign-in not confirmed for '.Str::limit($user->email, 120, ''));

            return $this->confirmAgain($user, $state, $user->hasTwoFactor() ? __('That code is wrong or was used already.') : __('That password is wrong.'));
        }
        $this->guard->clear($user->email);
        $request->session()->forget('google.pending');
        if ($state['link']) {
            if (User::query()->where('google_id', $state['google_id'])->whereKeyNot($user->id)->exists()) {
                return $this->message(__('That Google account is linked elsewhere'), __('It already signs in to another :brand account.', ['brand' => Brand::name()]));
            }
            // Google verified the address and its owner proved the account is theirs: the address is confirmed too.
            $user->forceFill(['google_id' => $state['google_id'], 'email_verified_at' => $user->email_verified_at ?? now()])->save();
            // Since PR-H06: an account that had the free trial passes it on to its Google account (once per person).
            app(Trials::class)->linkGoogle($user);
            $this->audit->record('google_linked', $user->id, $user, 'Google account linked at sign-in');
            self::tellLinked($user);
        }

        return $this->signIn($request, $user);
    }

    /**
     * Whoever signed up with an address they never confirmed may not be its owner: a Google account linked now would
     * still sign in after the real owner took the address over with "Forgot password?".
     */
    private function unconfirmed(mixed $user): bool
    {
        return $user instanceof User && ! $user->hasVerifiedEmail();
    }

    /** Linking Google needs "Confirm it's you" first (QA-H03): back to Sign-in & security, where the row asks for it. */
    private function proofFirst(): RedirectResponse
    {
        session()->flash('google.status', __('Confirm it’s you first: tap Google sign-in again.'));

        return redirect()->to(EditProfile::settingsUrl('security'));
    }

    /** The account holder hears of a Google account linked (SecurityChangeMail), with the browser it was linked in. */
    private static function tellLinked(User $user): void
    {
        Mail::to($user->email)->locale($user->preferredLocale())->queue(new SecurityChangeMail(SecurityChangeMail::GOOGLE_LINKED,
            WebSessions::thisBrowserFor($user), EditProfile::settingsUrl('security'), web: true));
    }

    private function notLinked(): Response
    {
        return $this->message(__('Confirm your email first'), __('A Google account can be linked once the email of this account is confirmed. Nothing changed.'));
    }

    private function linkSignedIn(User $user, string $googleId): RedirectResponse
    {
        $profile = EditProfile::settingsUrl('security');
        if (User::query()->where('google_id', $googleId)->whereKeyNot($user->id)->exists()) {
            session()->flash('google.status', __('That Google account already signs in to another :brand account.', ['brand' => Brand::name()]));

            return redirect()->to($profile);
        }
        $user->forceFill(['google_id' => $googleId])->save();
        app(Trials::class)->linkGoogle($user);
        $this->audit->record('google_linked', $user->id, $user);
        self::tellLinked($user);
        session()->flash('google.status', __('Google account linked. You can now sign in with Google.'));

        return redirect()->to($profile);
    }

    /** "Confirm with Google" on /account/delete: only the Google account linked to the signed-in account counts. */
    private function confirmSignedIn(Request $request, User $user, string $googleId): RedirectResponse
    {
        if ($user->google_id === null || ! hash_equals($user->google_id, $googleId)) {
            $this->audit->record('login_failed', $user->id, null, 'Confirm with Google: another Google account was chosen');

            return $this->backToDelete(__('That is not the Google account linked to this account. Choose the linked one, or use your password.'));
        }
        GoogleSignIn::markConfirmed($request->session(), $user);
        $this->audit->record('google_confirmed', $user->id, $user, 'Confirmed with Google to delete the account');

        return redirect()->route('account.delete');
    }

    private function backToDelete(string $error): RedirectResponse
    {
        return redirect()->route('account.delete')->with('account.delete.error', $error);
    }

    /** @param  array{id: string, email: string, name: string, verified: bool}  $profile */
    private function pending(Request $request, User $user, array $profile, bool $link): RedirectResponse
    {
        $request->session()->put('google.pending', ['user_id' => $user->id, 'google_id' => $profile['id'], 'link' => $link, 'until' => now()->addMinutes(self::PENDING_MINUTES)->getTimestamp()]);

        return redirect()->route('auth.google.confirm');
    }

    /** @return array{0: User, 1: array{user_id: int, google_id: string, link: bool, until: int}}|null */
    private function pendingUser(Request $request): ?array
    {
        $state = $request->session()->get('google.pending');
        if (! is_array($state) || (int) ($state['until'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget('google.pending');

            return null;
        }
        $user = User::query()->find((int) $state['user_id']);

        return $user instanceof User ? [$user, $state] : null;
    }

    /** @return array{id: string, email: string, name: string, verified: bool}|null the new address that waits for its tick */
    private function newProfile(Request $request): ?array
    {
        $state = $request->session()->get('google.new');
        if (! is_array($state) || (int) ($state['until'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget('google.new');

            return null;
        }

        return ['id' => (string) $state['id'], 'email' => (string) $state['email'], 'name' => (string) $state['name'], 'verified' => (bool) $state['verified']];
    }

    /** @param  array<string, mixed>  $state */
    private function confirmAgain(User $user, array $state, string $error): View
    {
        return view('auth.google-confirm', ['email' => $user->email, 'link' => (bool) $state['link'], 'twoFactor' => $user->hasTwoFactor(), 'error' => $error]);
    }

    private function signIn(Request $request, User $user): Response
    {
        // Also when it was suspended while its password or code step was open.
        if ($user->isSuspended()) {
            return $this->suspended();
        }
        if (! $user->canAccessPanel(Filament::getPanel('app'))) {
            return $this->message(__('This account cannot open the console'), __('It belongs to no workspace. Ask a workspace owner to add you.'));
        }
        $request->session()->put('audit.google_login', true);
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $this->audit->record('google_login', $user->id, $user);

        return redirect()->intended(Filament::getPanel('app')->getUrl() ?? '/app');
    }

    /**
     * Why Google made no account: the email sign-up's words for its gates; by invitation, a link that closed or a team
     * that filled meanwhile.
     *
     * @return array{0: string, 1: string} the title and the message
     */
    private static function refusal(ApiError $e): array
    {
        return match ($e->apiCode()) {
            'sign_up_limit' => [__('Too many new accounts today'), $e->said()],
            'email_not_allowed' => [__('This address cannot sign up here'), $e->said()],
            'sign_up_closed' => [__('No account uses this address'), __('Sign-up is by invitation only. Ask a workspace owner to invite you.')],
            'link_closed' => [__('This invite link is no longer open'), $e->said()],
            'invitation_closed' => [__('This invitation is no longer valid'), $e->said()],
            default => [__('This team is full'), $e->said()],
        };
    }

    /** What the password sign-in says to a suspended account, with the support address; nobody is signed in. */
    private function suspended(): Response
    {
        return $this->message(__('This account is suspended'), EnsureNotSuspended::message());
    }

    private function message(string $title, string $message): Response
    {
        return response()->view('auth.message', ['title' => $title, 'message' => $message, 'back' => Filament::getPanel('app')->getLoginUrl()], 422);
    }
}
