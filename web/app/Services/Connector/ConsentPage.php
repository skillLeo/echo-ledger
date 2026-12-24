<?php

declare(strict_types=1);

namespace App\Services\Connector;

use App\Exceptions\ApiError;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use App\Services\Accounts\AccountProof;
use App\Services\Accounts\DeviceSignIn;
use App\Services\Accounts\WebProof;
use App\Services\Workspaces\Workspaces;
use Laravel\Passport\Client as OAuthClient;
use Laravel\Passport\Scope;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Allow Claude to read your EchoLedger recordings?" (since v1.5): Passport's authorization view, shown after the
 * person signed in on the console (with two-step sign-in when it is on). It names the app as it registered, says in
 * plain words what it may read and where the browser goes next. An account that could not sign in a device (email not
 * confirmed, being deleted, in no workspace) gets the reason instead of the question, as does a member of a workspace
 * whose owner turned AI apps off.
 */
final class ConsentPage
{
    /** The session's key for the consent page's address (this server's /oauth/authorize with the app's request). */
    public const AUTHORIZE_URL = 'connector.authorize_url';

    public function __construct(private readonly DeviceSignIn $signIn, private readonly Workspaces $workspaces) {}

    /** @param array<string, mixed> $parameters Passport's: client, user, scopes, request and authToken */
    public function __invoke(array $parameters): Response
    {
        /** @var OAuthClient $client */
        $client = $parameters['client'];
        /** @var User $user */
        $user = $parameters['user'];
        try {
            $this->signIn->assertCanSignIn($user);
        } catch (ApiError $e) {
            return self::refusal($e->getMessage());
        }
        $workspace = $this->workspaces->current($user);
        if ($workspace !== null && ! $this->workspaces->allowsAiApps($user, $workspace)) {
            return self::refusal(ConnectorCalls::AI_APPS_OFF);
        }
        // Allow pressed after the proof ran out comes back here (ApproveController), to confirm again and then allow.
        session()->put(self::AUTHORIZE_URL, url(request()->getRequestUri()));
        $name = mb_substr(trim((string) $client->name) ?: 'An app', 0, 80);
        // Since the QA-H03 follow-up: the app would keep a lasting token, so "Confirm it's you" first (10 minutes).
        if (! WebProof::fresh()) {
            return self::withFormAction($this->confirmFirst($user, $name, (string) $parameters['authToken']), self::origins($client));
        }
        $origins = self::origins($client);
        /** @var list<Scope> $scopes */
        $scopes = $parameters['scopes'];

        $response = response()->view('auth.connector-consent', [
            'name' => $name,
            'email' => $user->email,
            'workspace' => $this->workspaces->current($user)?->name,
            'scopes' => array_map(fn (Scope $scope): string => (string) $scope->description, $scopes),
            'hosts' => array_values(array_unique(array_map(fn (string $origin): string => (string) parse_url($origin, PHP_URL_HOST), $origins))),
            // Passport finds the request in the session by this token; nothing else of it goes through the form.
            'authToken' => (string) $parameters['authToken'],
        ]);

        return self::withFormAction($response, $origins);
    }

    /**
     * Allow and Cancel send the browser on to the app's registered address (Cancel on the "Confirm it's you" page too,
     * Passport's Deny); the page's policy allows forms only to this site, and Chrome applies that to the redirect.
     *
     * @param  list<string>  $origins
     */
    private static function withFormAction(Response $response, array $origins): Response
    {
        $response->headers->set('Content-Security-Policy', str_replace("form-action 'self'", trim("form-action 'self' ".implode(' ', $origins)), SecurityHeaders::publicCsp()));

        return $response;
    }

    /**
     * The proof's form. An account with nothing else to prove itself with asks for its email code with a button
     * (ConfirmController::sendCode): opening the page sends nothing. Cancel is Passport's Deny, as on the Allow page.
     */
    private function confirmFirst(User $user, string $name, string $authToken): Response
    {
        $kind = AccountProof::accepts($user)[0] ?? 'password';

        return response()->view('auth.connector-confirm', ['name' => $name, 'kind' => $kind, 'email' => $user->email,
            'back' => request()->fullUrl(), 'authToken' => $authToken, 'codeSent' => session('connector.code_sent') === true]);
    }

    /**
     * The origins of the app's registered redirect addresses (https, or http on this machine), for the form's policy.
     *
     * @return list<string>
     */
    private static function origins(OAuthClient $client): array
    {
        $origins = [];
        foreach ((array) $client->getAttribute('redirect_uris') as $uri) {
            $parts = parse_url((string) $uri);
            if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['https', 'http'], true) || ($parts['host'] ?? '') === '') {
                continue;
            }
            $origins[] = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
        }

        return array_values(array_unique($origins));
    }

    /** Why this account cannot connect an app, instead of Allow: in the person's language, as the consent page is. */
    private static function refusal(string $reason): Response
    {
        return response()->view('auth.message', ['title' => __('This account cannot connect an app'), 'message' => __($reason),
            'back' => url('/app'), 'backLabel' => __('Open the console')], 403);
    }
}
