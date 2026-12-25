<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\DevicePlatform;
use App\Exceptions\ApiError;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\DeviceSignIn;
use App\Services\Accounts\WebProof;
use App\Services\Workspaces\Workspaces;
use App\Support\Brand;
use App\Support\Limits;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\Response;

/**
 * The apps' browser sign-in (since v1.5, docs/API.md "Signing in with an account"): the app opens /device/sign-in
 * with a PKCE S256 challenge, its state, its redirect and its name. The person signs in on the console's own page
 * (password and two-step code, a passkey or Google), approves "Sign in EchoLedger on <name>?", and the browser goes on
 * to echoledger://signed-in with a one-time code and the same state. Nothing is sent anywhere else: a link with any
 * other redirect, method or a malformed challenge is refused here, never redirected. The app keeps a lasting token, so
 * "Sign in" first asks for the proof AccountProof accepts (the password, a two-step code, or a code by email), unless
 * this browser gave one in the last 10 minutes (WebProof); wrong tries count like failed sign-ins. Cancel needs none.
 */
final class DeviceSignInController extends Controller
{
    /** Flashed after "Email me a code", so the page says where it went. */
    private const CODE_SENT = 'device_sign_in.code_sent';

    public function __construct(private readonly DeviceSignIn $signIn, private readonly AccountProof $proof) {}

    public function show(Request $request): Response
    {
        $params = $this->params($request->query());
        if ($params === null) {
            return $this->message(400, __('This sign-in link is not valid'), __('Start the sign-in again from the :brand app.', ['brand' => Brand::name()]));
        }
        $user = Auth::guard('web')->user();
        if (! $user instanceof User) {
            // The console's sign-in page brings the browser back here afterwards.
            return redirect()->guest(Filament::getPanel('app')->getLoginUrl() ?? '/app/login');
        }
        try {
            $this->signIn->assertCanSignIn($user);
        } catch (ApiError $e) {
            return $this->message(403, __('This account cannot sign in a device'), $e->said(), url('/app'), __('Open the console'));
        }

        $response = response()->view('auth.device-sign-in', [
            'params' => $params,
            'platform' => DevicePlatform::from($params['platform'])->getLabel(),
            'email' => $user->email,
            'workspace' => app(Workspaces::class)->current($user)?->name,
            // The proof "Sign in" asks for, or null while this browser has a recent one.
            'proof' => WebProof::fresh() ? null : (AccountProof::accepts($user)[0] ?? 'password'),
            'codeSent' => $request->session()->get(self::CODE_SENT) === true,
        ]);
        // The approval form sends the browser on to the app's own link; the page's policy allows only this site.
        $response->headers->set('Content-Security-Policy', str_replace("form-action 'self'", "form-action 'self' echoledger:", SecurityHeaders::publicCsp()));

        return $response;
    }

    public function approve(Request $request): Response
    {
        $params = $this->params($request->post());
        if ($params === null) {
            return $this->message(400, __('This sign-in link is not valid'), __('Start the sign-in again from the :brand app.', ['brand' => Brand::name()]));
        }
        /** @var User $user */
        $user = $request->user('web');
        if ($request->boolean('cancel')) {
            return redirect()->away(DeviceSignIn::REDIRECT_URI.'?'.http_build_query(['error' => 'access_denied', 'state' => $params['state']]));
        }
        try {
            // An account that cannot sign a device in hears so before any proof is asked for or counted.
            $this->signIn->assertCanSignIn($user);
        } catch (ApiError $e) {
            return $this->message(403, __('This device cannot be signed in'), $e->said(), url('/app'), __('Open the console'));
        }
        if (! WebProof::fresh()) {
            $kind = AccountProof::accepts($user)[0] ?? 'password';
            $back = redirect()->route('device.sign-in', $params);
            if ($request->boolean('send_code')) {
                return $this->sendCode($user, $kind, $back);
            }
            $value = $request->post('proof');
            $value = is_string($value) ? $value : '';
            try {
                $this->proof->check($user, [$kind => $kind === 'password' ? $value : trim($value)]);
            } catch (ApiError $e) {
                return $back->withErrors(['proof' => $e->said()]);
            }
            WebProof::remember();
        }
        try {
            $code = $this->signIn->approve($user, $params);
        } catch (ApiError $e) {
            return $this->message(403, __('This device cannot be signed in'), $e->said(), url('/app'), __('Open the console'));
        }

        return redirect()->away(DeviceSignIn::REDIRECT_URI.'?'.http_build_query(['code' => $code, 'state' => $params['state']]));
    }

    /** "Email me a code" for an account with no password and no two-step (5 an hour), then back to the page. */
    private function sendCode(User $user, string $kind, RedirectResponse $back): RedirectResponse
    {
        if ($kind !== 'email_code') {
            return $back;
        }
        $sent = Limits::attempt('web-proof-code:'.$user->id, 5, fn () => $this->proof->sendCode($user), 3600);

        return $sent === false ? $back->withErrors(['proof' => __('Use the last code we sent, or try again in an hour.')]) : $back->with(self::CODE_SENT, true);
    }

    /**
     * @param  array<mixed>  $input
     * @return array{code_challenge: string, code_challenge_method: string, state: string, redirect_uri: string, name: string, platform: string}|null
     */
    private function params(array $input): ?array
    {
        $validator = Validator::make($input, [
            // BASE64URL(SHA-256(verifier)) is 43 characters without padding.
            'code_challenge' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{43}$/'],
            'code_challenge_method' => ['required', 'string', 'in:S256'],
            'state' => ['required', 'string', 'max:255', 'regex:/^[\x21-\x7E]+$/'],
            'redirect_uri' => ['required', 'string', 'in:'.DeviceSignIn::REDIRECT_URI],
            'name' => ['required', 'string', 'max:120'],
            'platform' => ['required', 'string', 'in:'.implode(',', array_column(DevicePlatform::cases(), 'value'))],
        ]);
        if ($validator->fails()) {
            return null;
        }
        /** @var array{code_challenge: string, code_challenge_method: string, state: string, redirect_uri: string, name: string, platform: string} $valid */
        $valid = $validator->validated();

        return $valid;
    }

    private function message(int $status, string $title, string $message, ?string $back = null, ?string $backLabel = null): Response
    {
        return response()->view('auth.message', ['title' => $title, 'message' => $message, 'back' => $back, 'backLabel' => $backLabel], $status);
    }
}
