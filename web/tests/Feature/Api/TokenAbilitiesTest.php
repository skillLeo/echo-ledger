<?php

declare(strict_types=1);

use App\Models\CaptureSession;
use App\Models\Device;
use App\Models\User;
use App\Services\PairingService;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/** Every ability-protected device route: method, URI, required ability. */
function abilityRoutes(): array
{
    $id = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

    return [
        'config' => ['GET', '/api/config', 'config:read'],
        'switch back to classic' => ['PUT', '/api/account/ui', 'config:read'],
        'the design switch, read' => ['GET', '/api/account/ui', 'config:read'],
        // Since 2.0.0-w: call rules (404 while the call_rules flag is off, after the token's ability).
        'call rules' => ['GET', '/api/call-rules', 'config:read'],
        'call rules settings' => ['PUT', '/api/call-rules/settings', 'sessions:write'],
        'call rule add' => ['POST', '/api/call-rules', 'sessions:write'],
        'call rule change' => ['PATCH', "/api/call-rules/{$id}", 'sessions:write'],
        'call rule remove' => ['DELETE', "/api/call-rules/{$id}", 'sessions:write'],
        // Since 2.0.0-x (CC5).
        'call preferences' => ['PATCH', '/api/call-rules/preferences', 'sessions:write'],
        'call offer declined' => ['POST', '/api/call-rules/declined', 'sessions:write'],
        'call offers declined forgotten' => ['DELETE', '/api/call-rules/declined', 'sessions:write'],
        'sign out' => ['POST', '/api/devices/sign-out', 'config:read'],
        'device report' => ['POST', '/api/devices/report', 'config:read'],
        'missed recording' => ['POST', '/api/devices/missed-recordings', 'config:read'],
        'share check result' => ['POST', '/api/diagnostics/share-checks', 'config:read'],
        'sharing-bar patterns' => ['GET', '/api/config/share-bars', 'config:read'],
        'web calling sites' => ['GET', '/api/config/call-sites', 'config:read'],
        'clients' => ['GET', '/api/clients', 'library:read'],
        'stt token' => ['POST', '/api/stt/token', 'stt:token'],
        'a refused live session' => ['POST', '/api/v1/stt/refusals', 'stt:token'],
        'rate or report an AI answer' => ['POST', '/api/v1/ai-feedback', 'sessions:write'],
        'send feedback' => ['POST', '/api/v1/feedback', 'sessions:write'],
        'live translate token' => ['POST', '/api/live-translate/token', 'stt:token'],
        'usage report' => ['POST', '/api/usage', 'stt:token'],
        'create session' => ['POST', '/api/sessions', 'sessions:write'],
        'finish session' => ['POST', "/api/sessions/{$id}/finish", 'sessions:write'],
        'add bookmark' => ['POST', "/api/sessions/{$id}/markers", 'sessions:write'],
        're-transcribe as' => ['POST', "/api/sessions/{$id}/retranscribe", 'sessions:write'],
        'improve a transcript' => ['POST', "/api/sessions/{$id}/improve", 'sessions:write'],
        'the newest improve' => ['GET', "/api/sessions/{$id}/improve", 'library:read'],
        'stop an improve' => ['DELETE', "/api/sessions/{$id}/improve", 'sessions:write'],
        'transcript versions' => ['GET', "/api/sessions/{$id}/versions", 'library:read'],
        'use a version' => ['POST', "/api/sessions/{$id}/versions/{$id}/use", 'sessions:write'],
        'mark opened' => ['POST', "/api/sessions/{$id}/opened", 'library:read'],
        'mark unread' => ['DELETE', "/api/sessions/{$id}/opened", 'library:read'],
        // Since 2.0.0-y.
        'mark many read' => ['POST', '/api/sessions/opened', 'library:read'],
        'mark many unread' => ['DELETE', '/api/sessions/opened', 'library:read'],
        'delete bookmark' => ['DELETE', "/api/sessions/{$id}/markers/{$id}", 'sessions:write'],
        'rename speakers' => ['PUT', "/api/sessions/{$id}/speakers", 'sessions:write'],
        'edit transcript' => ['PATCH', "/api/transcripts/{$id}", 'sessions:write'],
        'replace in transcript' => ['POST', "/api/transcripts/{$id}/replace", 'sessions:write'],
        'restore transcript' => ['POST', "/api/transcripts/{$id}/restore", 'sessions:write'],
        'transcript revisions' => ['GET', "/api/transcripts/{$id}/revisions", 'library:read'],
        'search' => ['GET', '/api/search', 'library:read'],
        'export transcript' => ['GET', "/api/transcripts/{$id}/export", 'library:read'],
        'For AI export' => ['GET', "/api/ai-exports/{$id}", 'library:read'],
        'show as views' => ['GET', "/api/transcripts/{$id}/views", 'library:read'],
        'make show as views' => ['POST', "/api/transcripts/{$id}/views", 'sessions:write'],
        'list share links' => ['GET', "/api/sessions/{$id}/shares", 'library:read'],
        'make share link' => ['POST', "/api/sessions/{$id}/shares", 'sessions:write'],
        'revoke share link' => ['DELETE', "/api/shares/{$id}", 'sessions:write'],
        'make project share link' => ['POST', "/api/clients/{$id}/shares", 'sessions:write'],
        'list every share link' => ['GET', '/api/shares', 'library:read'],
        'send recording' => ['POST', "/api/sessions/{$id}/send", 'sessions:write'],
        'send project' => ['POST', "/api/clients/{$id}/send", 'sessions:write'],
        'what you sent' => ['GET', '/api/sent', 'library:read'],
        'stop sharing' => ['DELETE', "/api/sent/{$id}", 'sessions:write'],
        'shared with me' => ['GET', '/api/shared-with-me', 'library:read'],
        'save shared item' => ['POST', "/api/shared-with-me/{$id}/save", 'sessions:write'],
        'remove shared item' => ['DELETE', "/api/shared-with-me/{$id}", 'sessions:write'],
        'make request link' => ['POST', '/api/request-links', 'sessions:write'],
        'list request links' => ['GET', '/api/request-links', 'library:read'],
        'change request link' => ['PATCH', "/api/request-links/{$id}", 'sessions:write'],
        'revoke request link' => ['DELETE', "/api/request-links/{$id}", 'sessions:write'],
        // Since 2.0.0-cc: the maker's submissions.
        'list request submissions' => ['GET', '/api/request-submissions', 'library:read'],
        'show request submission' => ['GET', "/api/request-submissions/{$id}", 'library:read'],
        'request submission zip' => ['GET', "/api/request-submissions/{$id}/zip", 'library:read'],
        'delete request submission' => ['DELETE', "/api/request-submissions/{$id}", 'sessions:write'],
        'move request submission' => ['POST', "/api/request-submissions/{$id}/move", 'sessions:write'],
        'take a part out' => ['DELETE', "/api/request-submissions/{$id}/parts/{$id}", 'sessions:write'],
        'put a part back' => ['POST', "/api/request-submissions/{$id}/parts/{$id}/restore", 'sessions:write'],
        'resolve app link' => ['GET', '/api/links/resolve', 'library:read'],
        'vocabulary' => ['GET', '/api/vocabulary', 'library:read'],
        'add keyterm' => ['POST', '/api/vocabulary/keyterms', 'sessions:write'],
        'add replacement' => ['POST', '/api/vocabulary/replacements', 'sessions:write'],
        'organise session' => ['PATCH', "/api/sessions/{$id}", 'sessions:write'],
        'bulk action' => ['POST', '/api/sessions/bulk', 'sessions:write'],
        // Since 2.0.0-j: audio only and "Transcribe later".
        'transcribe one' => ['POST', "/api/sessions/{$id}/transcribe", 'sessions:write'],
        'transcribe many' => ['POST', '/api/sessions/transcribe', 'sessions:write'],
        'transcribe estimate' => ['POST', '/api/sessions/transcribe-estimate', 'library:read'],
        // Since 2.0.0-i: a label's colour.
        'label colour' => ['PUT', '/api/labels/color', 'sessions:write'],
        // Since 2.0.0-m: lists.
        'lists' => ['GET', '/api/lists', 'config:read'],
        'make list' => ['POST', '/api/lists', 'sessions:write'],
        'order lists' => ['PUT', '/api/lists/order', 'sessions:write'],
        'change list' => ['PATCH', "/api/lists/{$id}", 'sessions:write'],
        'delete list' => ['DELETE', "/api/lists/{$id}", 'sessions:write'],
        // Since 2.0.0-ce: the default labels, and Undo of a delete.
        'add default lists' => ['POST', '/api/lists/defaults', 'sessions:write'],
        'restore list' => ['POST', "/api/lists/{$id}/restore", 'sessions:write'],
        // Since 2.0.0-p: saved views and the filter panel's counts.
        'views' => ['GET', '/api/views', 'library:read'],
        'make view' => ['POST', '/api/views', 'sessions:write'],
        'order views' => ['PUT', '/api/views/order', 'sessions:write'],
        'change view' => ['PATCH', "/api/views/{$id}", 'sessions:write'],
        'delete view' => ['DELETE', "/api/views/{$id}", 'sessions:write'],
        'library facets' => ['GET', '/api/library/facets', 'library:read'],
        'bulk export' => ['POST', '/api/sessions/export', 'library:read'],
        'smart views' => ['GET', '/api/library/views', 'library:read'],
        'create client' => ['POST', '/api/clients', 'sessions:write'],
        'update client' => ['PATCH', "/api/clients/{$id}", 'sessions:write'],
        'delete project' => ['DELETE', "/api/clients/{$id}", 'sessions:write'],
        'archive project' => ['POST', "/api/clients/{$id}/archive", 'sessions:write'],
        'unarchive project' => ['POST', "/api/clients/{$id}/unarchive", 'sessions:write'],
        'list filing rules' => ['GET', "/api/clients/{$id}/rules", 'library:read'],
        // Since 2.0.0-bp: who can open a project.
        'project members' => ['GET', "/api/clients/{$id}/members", 'library:read'],
        'add filing rule' => ['POST', "/api/clients/{$id}/rules", 'sessions:write'],
        'delete filing rule' => ['DELETE', "/api/clients/{$id}/rules/{$id}", 'sessions:write'],
        'client workspace' => ['GET', "/api/clients/{$id}/workspace", 'library:read'],
        // Since 2.0.0-cd: a project's Overview.
        'project overview' => ['GET', "/api/clients/{$id}/overview", 'library:read'],
        'copy for AI bundle' => ['GET', "/api/clients/{$id}/bundle", 'library:read'],
        'edit brief' => ['PUT', "/api/clients/{$id}/brief", 'sessions:write'],
        'refresh brief' => ['POST', "/api/clients/{$id}/brief/refresh", 'sessions:write'],
        'add memory line' => ['POST', "/api/clients/{$id}/memory", 'sessions:write'],
        'edit memory line' => ['PATCH', "/api/clients/{$id}/memory/{$id}", 'sessions:write'],
        'remove memory line' => ['DELETE', "/api/clients/{$id}/memory/{$id}", 'sessions:write'],
        'add client file' => ['POST', "/api/clients/{$id}/files", 'sessions:write'],
        'remove client file' => ['DELETE', "/api/clients/{$id}/files/{$id}", 'sessions:write'],
        'ask about a client' => ['POST', "/api/clients/{$id}/ask", 'sessions:write'],
        'ask about a recording' => ['POST', "/api/sessions/{$id}/ask", 'sessions:write'],
        'ask across my recordings' => ['POST', '/api/ask', 'sessions:write'],
        'call notes' => ['GET', "/api/sessions/{$id}/notes", 'library:read'],
        'make call notes' => ['POST', "/api/sessions/{$id}/notes", 'sessions:write'],
        'decide suggested fix' => ['POST', "/api/transcripts/{$id}/suggestions/{$id}", 'sessions:write'],
        'security centre' => ['GET', '/api/security', 'config:read'],
        'revoke device' => ['DELETE', "/api/devices/{$id}", 'sessions:write'],
        'undo bin' => ['GET', '/api/bin', 'library:read'],
        'storage meter' => ['GET', '/api/storage', 'library:read'],
        'storage (STO-B)' => ['GET', '/api/v1/storage', 'library:read'],
        'free up storage' => ['POST', '/api/v1/storage/free-up', 'sessions:write'],
        'storage add-ons (STO-D)' => ['GET', '/api/v1/storage/addons', 'library:read'],
        'ask for a storage add-on' => ['POST', '/api/v1/storage/addon-requests', 'sessions:write'],
        'restore audio from Trash' => ['POST', "/api/sessions/{$id}/audio/restore", 'sessions:write'],
        'restore session' => ['POST', "/api/sessions/{$id}/restore", 'sessions:write'],
        'erase from bin' => ['DELETE', "/api/bin/{$id}", 'sessions:write'],
        'activity' => ['GET', '/api/activity', 'library:read'],
        'mark activity read' => ['POST', '/api/activity/read', 'library:read'],
        // Since 2.0.0-r (BE-04).
        'the badge' => ['GET', '/api/badge', 'library:read'],
        // Since 2.0.0-r (BE-02).
        'activity groups' => ['GET', '/api/activity/groups', 'library:read'],
        // Since 2.0.0-r (BE-03).
        'retry all uploads' => ['POST', '/api/activity/retry-all', 'sessions:write'],
        'add recording' => ['POST', "/api/sessions/{$id}/recordings", 'sessions:write'],
        'post transcript' => ['POST', "/api/sessions/{$id}/transcripts", 'sessions:write'],
        'delete session' => ['DELETE', "/api/sessions/{$id}", 'sessions:write'],
        'recording status' => ['GET', "/api/recordings/{$id}", 'recordings:upload'],
        'upload chunk' => ['POST', "/api/recordings/{$id}/chunks", 'recordings:upload'],
        'complete upload' => ['POST', "/api/recordings/{$id}/complete", 'recordings:upload'],
        'library' => ['GET', '/api/library', 'library:read'],
        'session detail' => ['GET', "/api/sessions/{$id}", 'library:read'],
        'transcript' => ['GET', "/api/transcripts/{$id}", 'library:read'],
        'send a screen' => ['POST', "/api/sessions/{$id}/screens", 'sessions:write'],
        'list screens' => ['GET', "/api/sessions/{$id}/screens", 'library:read'],
        'delete a screen' => ['DELETE', "/api/sessions/{$id}/screens/{$id}", 'sessions:write'],
        'project screens' => ['GET', "/api/clients/{$id}/screens", 'library:read'],
        'meeting pack' => ['GET', "/api/sessions/{$id}/pack", 'library:read'],
        'sign out everywhere' => ['POST', '/api/account/sign-out-everywhere', 'sessions:write'],
        'your account' => ['GET', '/api/account', 'config:read'],
        'your entitlements' => ['GET', '/api/me/entitlements', 'config:read'],
        // Since 2.0.0-ap: what changing plan would do.
        'a plan change\'s preview' => ['GET', '/api/v1/plan-change', 'config:read'],
        'set your transcription key' => ['PUT', '/api/me/transcription-key', 'sessions:write'],
        'remove your transcription key' => ['DELETE', '/api/me/transcription-key', 'sessions:write'],
        'ask for a plan' => ['POST', '/api/upgrade-requests', 'sessions:write'],
        'rename a device' => ['PATCH', "/api/devices/{$id}", 'sessions:write'],
        'your latest upgrade request' => ['GET', '/api/upgrade-requests/latest', 'config:read'],
        // Since v1.7: payment receipts.
        'send a receipt' => ['POST', "/api/upgrade-requests/{$id}/proofs", 'sessions:write'],
        'read a receipt' => ['GET', "/api/upgrade-requests/{$id}/proofs/{$id}", 'config:read'],
        'remove a receipt' => ['DELETE', "/api/upgrade-requests/{$id}/proofs/{$id}", 'sessions:write'],
        'say it is paid' => ['POST', "/api/upgrade-requests/{$id}/paid", 'sessions:write'],
        'cancel a request' => ['POST', "/api/upgrade-requests/{$id}/cancel", 'sessions:write'],
        'cancel a plan change waiting to start' => ['POST', '/api/v1/plan-change/cancel', 'sessions:write'],
        'check a promo code' => ['POST', '/api/promo-codes/check', 'config:read'],
        'delete your account' => ['DELETE', '/api/account', 'sessions:write'],
        'export your data' => ['POST', '/api/account/export', 'library:read'],
        'your export' => ['GET', "/api/account/export/{$id}", 'library:read'],
        // Since 2.0.0-l: account and security from the apps.
        'get account/security' => ['GET', '/api/account/security', 'config:read'],
        'post account/proof-code' => ['POST', '/api/account/proof-code', 'sessions:write'],
        'patch account' => ['PATCH', '/api/account', 'sessions:write'],
        // Since 2.0.0-am (STO-A): Keep recordings for and What to delete.
        'retention, read' => ['GET', '/api/settings/retention', 'config:read'],
        'retention preview' => ['GET', '/api/settings/retention/preview', 'config:read'],
        'retention, change' => ['PUT', '/api/settings/retention', 'sessions:write'],
        // Since 2.0.0-cg: the person's sidebar.
        'sidebar, read' => ['GET', '/api/settings/sidebar', 'config:read'],
        'sidebar, change' => ['PUT', '/api/settings/sidebar', 'sessions:write'],
        'post account/avatar' => ['POST', '/api/account/avatar', 'sessions:write'],
        'delete account/avatar' => ['DELETE', '/api/account/avatar', 'sessions:write'],
        'post account/email' => ['POST', '/api/account/email', 'sessions:write'],
        'post account/email/confirm' => ['POST', '/api/account/email/confirm', 'sessions:write'],
        'delete account/email' => ['DELETE', '/api/account/email', 'sessions:write'],
        'put account/password' => ['PUT', '/api/account/password', 'sessions:write'],
        'patch account/devices/{id}' => ['PATCH', "/api/account/devices/{$id}", 'sessions:write'],
        'delete account/devices/{id}' => ['DELETE', "/api/account/devices/{$id}", 'sessions:write'],
        'delete account/browsers/{id}' => ['DELETE', "/api/account/browsers/{$id}", 'sessions:write'],
        'delete account/google' => ['DELETE', '/api/account/google', 'sessions:write'],
        'post account/passkeys/options' => ['POST', '/api/account/passkeys/options', 'sessions:write'],
        'post account/passkeys' => ['POST', '/api/account/passkeys', 'sessions:write'],
        'patch account/passkeys/{id}' => ['PATCH', "/api/account/passkeys/{$id}", 'sessions:write'],
        'delete account/passkeys/{id}' => ['DELETE', "/api/account/passkeys/{$id}", 'sessions:write'],
        'post account/two-factor' => ['POST', '/api/account/two-factor', 'sessions:write'],
        'post account/two-factor/confirm' => ['POST', '/api/account/two-factor/confirm', 'sessions:write'],
        'post account/two-factor/recovery-codes' => ['POST', '/api/account/two-factor/recovery-codes', 'sessions:write'],
        'delete account/two-factor' => ['DELETE', '/api/account/two-factor', 'sessions:write'],
        // Since v1.9 (L1): Live Assist, behind the live_assist flag (the ability is checked first).
        'assist: list preps' => ['GET', '/api/assist/preps', 'library:read'],
        'assist: a prep' => ['GET', "/api/assist/preps/{$id}", 'library:read'],
        'assist: list sessions' => ['GET', '/api/assist/sessions', 'library:read'],
        'assist: a session' => ['GET', "/api/assist/sessions/{$id}", 'library:read'],
        'assist: a report' => ['GET', "/api/assist/sessions/{$id}/report", 'library:read'],
        'assist: save a prep' => ['POST', '/api/assist/preps', 'sessions:write'],
        'assist: change a prep' => ['PATCH', "/api/assist/preps/{$id}", 'sessions:write'],
        'assist: delete a prep' => ['DELETE', "/api/assist/preps/{$id}", 'sessions:write'],
        'assist: attach documents' => ['POST', "/api/assist/preps/{$id}/documents", 'sessions:write'],
        'assist: detach a document' => ['DELETE', "/api/assist/preps/{$id}/documents/{$id}", 'sessions:write'],
        'assist: arm a prep' => ['POST', "/api/assist/preps/{$id}/arm", 'sessions:write'],
        // Since 1.9.0-t: Get ready.
        'assist: saved CVs' => ['GET', '/api/assist/library', 'library:read'],
        'assist: add a bubble' => ['POST', "/api/assist/preps/{$id}/items", 'sessions:write'],
        'assist: add a file' => ['POST', "/api/assist/preps/{$id}/items/file", 'sessions:write'],
        'assist: add a voice note' => ['POST', "/api/assist/preps/{$id}/items/voice", 'sessions:write'],
        'assist: words spoken into a field' => ['POST', "/api/assist/preps/{$id}/voice-words", 'sessions:write'],
        'assist: add the saved CV' => ['POST', "/api/assist/preps/{$id}/items/saved", 'sessions:write'],
        'assist: change a bubble' => ['PATCH', "/api/assist/preps/{$id}/items/{$id}", 'sessions:write'],
        'assist: delete a bubble' => ['DELETE', "/api/assist/preps/{$id}/items/{$id}", 'sessions:write'],
        'assist: get ready' => ['POST', "/api/assist/preps/{$id}/prepare", 'sessions:write'],
        'assist: correct the preparation' => ['POST', "/api/assist/preps/{$id}/correct", 'sessions:write'],
        'assist: my own answer' => ['POST', "/api/assist/preps/{$id}/answers/{$id}", 'sessions:write'],
        'assist: copy a prep' => ['POST', "/api/assist/preps/{$id}/copy", 'sessions:write'],
        'assist: save a CV' => ['POST', '/api/assist/library', 'sessions:write'],
        'assist: delete a saved CV' => ['DELETE', "/api/assist/library/{$id}", 'sessions:write'],
        'assist: send turns' => ['POST', "/api/assist/sessions/{$id}/turns", 'sessions:write'],
        'assist: end a session' => ['POST', "/api/assist/sessions/{$id}/end", 'sessions:write'],
        'assist: delete a session' => ['DELETE', "/api/assist/sessions/{$id}", 'sessions:write'],
        'assist: what was done with a suggestion' => ['POST', "/api/assist/sessions/{$id}/suggestions/{$id}/action", 'sessions:write'],
        'assist: ask about a session' => ['POST', "/api/assist/sessions/{$id}/ask", 'sessions:write'],
        // Since 1.9.0-q: HTTP mode.
        'assist: a live message and its streamed answer' => ['POST', "/api/assist/sessions/{$id}/live", 'sessions:write'],
        // Since v1.8 P6.3: inviting people.
        'the invitations and links' => ['GET', '/api/workspace/invitations', 'config:read'],
        'invite by email' => ['POST', '/api/workspace/invitations', 'sessions:write'],
        'cancel an invitation' => ['DELETE', "/api/workspace/invitations/{$id}", 'sessions:write'],
        'make an invite link' => ['POST', '/api/workspace/invite-links', 'sessions:write'],
        'revoke an invite link' => ['DELETE', "/api/workspace/invite-links/{$id}", 'sessions:write'],
        // Since v1.8 P6.4: help and Contact support.
        'the guide' => ['GET', '/api/help/guides', 'config:read'],
        'a guide' => ['GET', "/api/help/guides/{$id}", 'config:read'],
        'what is new' => ['GET', '/api/help/whats-new', 'config:read'],
        'write to support' => ['POST', '/api/support/messages', 'sessions:write'],
        'assist: start a session' => ['POST', '/api/assist/sessions', 'stt:token'],
        'assist: refresh its tokens' => ['POST', "/api/assist/sessions/{$id}/token", 'stt:token'],
        // Since 1.10.5 (V23-33): Show on my phone's token, the same ability as the session's own.
        'assist: a phone token' => ['POST', '/api/assist/companion', 'stt:token'],
    ];
}

dataset('ability routes', fn () => abilityRoutes());

describe('route coverage', function () {
    it('has an ability test for every authenticated API route', function () {
        $declared = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->methods()[0].' /'.preg_replace('/\{[^}]+\}/', '01ARZ3NDEKTSV4RRFFQ69G5FAV', $route->uri()))
            ->sort()->values()->all();

        $tested = collect(abilityRoutes())->map(fn (array $row) => $row[0].' '.$row[1])->push('POST /api/devices/rotate-token')->sort()->values()->all();

        expect($declared)->toBe($tested);
    });

    it('leaves only registration, account sign-in and its options, signed audio and pictures, provider webhooks and the relay\'s signed API reachable without a token', function () {
        $open = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && ! in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->map(fn ($route) => $route->methods()[0].' /'.$route->uri())
            ->sort()->values()->all();

        expect($open)->toBe([
            'GET /api/auth/options',
            // Since 2.0.0-l: a profile picture's signed, versioned URL.
            'GET /api/avatars/{user}/{version}',
            'GET /api/internal/assist/providers',
            'GET /api/recordings/{recording}/audio',
            'POST /api/auth/code',
            'POST /api/auth/code/verify',
            'POST /api/auth/device/token',
            'POST /api/auth/password',
            'POST /api/auth/sign-up',
            'POST /api/auth/start',
            'POST /api/devices/register',
            // Since v1.9 (L1): the Live Assist relay's internal API, HMAC-signed by the relay (VerifyAssistRelay).
            'POST /api/internal/assist/facts',
            // The AI company takes no request of our account, as the relay heard it (AiRest).
            'POST /api/internal/assist/refused',
            'POST /api/internal/assist/suggestions',
            'POST /api/internal/assist/summary',
            // Since V23-15: seconds lost to our own failures, from the relay (its own secret, like usage).
            'POST /api/internal/assist/uncharged',
            'POST /api/internal/assist/usage',
            // Card payments: Freemius's webhook, signed by Freemius (x-signature, an HMAC of the raw body) and refused unsigned.
            'POST /api/webhooks/freemius',
            'POST /api/webhooks/stt/{provider}',
        ]);
    });

    it('guards every authenticated route with an explicit ability except token rotation', function () {
        $unguarded = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_starts_with($route->uri(), 'api/') && in_array('auth:sanctum', $route->gatherMiddleware(), true))
            ->reject(fn ($route) => collect($route->gatherMiddleware())->contains(fn ($m) => is_string($m) && str_starts_with($m, 'abilities:')))
            ->map(fn ($route) => $route->uri())->values()->all();

        expect($unguarded)->toBe(['api/devices/rotate-token']);
    });
});

describe('abilities', function () {
    it('answers 403 when the token lacks the route ability', function (string $method, string $uri, string $ability) {
        [, $token] = $this->enroll(abilities: array_values(array_diff(Device::ABILITIES, [$ability])));

        $this->asToken($token)->json($method, $uri)->assertForbidden()->assertJsonStructure(['message']);
    })->with('ability routes');

    it('answers 403 for a token with a different single ability', function (string $method, string $uri, string $ability) {
        $other = collect(Device::ABILITIES)->first(fn (string $a) => $a !== $ability);
        [, $token] = $this->enroll(abilities: [$other]);

        $this->asToken($token)->json($method, $uri)->assertForbidden();
    })->with('ability routes');

    it('answers 403 for a token with no abilities at all', function (string $method, string $uri) {
        [, $token] = $this->enroll(abilities: []);

        $this->asToken($token)->json($method, $uri)->assertForbidden();
    })->with('ability routes');

    it('lets a token that carries only the required ability past authorization', function (string $method, string $uri, string $ability) {
        [, $token] = $this->enroll(abilities: [$ability]);

        $status = $this->asToken($token)->json($method, $uri)->getStatusCode();

        expect($status)->not->toBe(401)->not->toBe(403);
    })->with('ability routes');

    it('answers 401 without a token', function (string $method, string $uri) {
        $this->json($method, $uri)->assertUnauthorized()->assertJsonPath('message', 'Unauthenticated.');
    })->with('ability routes');

    it('treats a wildcard token as unrestricted but only when issued that way', function () {
        [, $token] = $this->enroll(abilities: ['*']);

        $this->asToken($token)->getJson('/api/config')->assertOk();
    });

    it('does not let an ability for one resource stand in for another with a similar name', function () {
        [, $token] = $this->enroll(abilities: ['library:write', 'config', 'sessions:read', 'recordings']);

        $this->asToken($token)->getJson('/api/library')->assertForbidden();
        $this->asToken($token)->postJson('/api/sessions', [])->assertForbidden();
    });
});

describe('authentication', function () {
    it('rejects malformed or unknown credentials', function (array $headers) {
        $this->withHeaders($headers)->getJson('/api/config')->assertUnauthorized();
    })->with([
        'empty bearer' => [['Authorization' => 'Bearer ']],
        'scheme only' => [['Authorization' => 'Bearer']],
        'unknown token' => [['Authorization' => 'Bearer 1|eld_doesnotexist']],
        'garbage' => [['Authorization' => 'Bearer not-a-token']],
        'basic auth' => [['Authorization' => 'Basic dXNlcjpwYXNz']],
        'raw token without scheme' => [['Authorization' => '1|eld_abcdefghijklmnop']],
    ]);

    it('does not accept the token in the query string', function () {
        [, $token] = $this->enroll();

        $this->getJson('/api/config?token='.urlencode($token))->assertUnauthorized();
        $this->getJson('/api/config?access_token='.urlencode($token))->assertUnauthorized();
    });

    it('rejects a token whose secret part was altered', function () {
        [, $token] = $this->enroll();
        $tampered = substr($token, 0, -1).(str_ends_with($token, 'a') ? 'b' : 'a');

        $this->asToken($tampered)->getJson('/api/config')->assertUnauthorized();
    });

    it('rejects a valid secret presented under another token id', function () {
        [, $first] = $this->enroll();
        [, $second] = $this->enroll();
        $secret = explode('|', $first, 2)[1];
        $id = explode('|', $second, 2)[0];

        $this->asToken($id.'|'.$secret)->getJson('/api/config')->assertUnauthorized();
    });

    it('returns a JSON 401, never a redirect, even for a browser-style request', function () {
        $this->get('/api/config', ['Accept' => 'text/html'])->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
    });

    it('stops accepting a token the moment it expires', function () {
        $this->freezeTime();
        [$device] = $this->enroll();
        $token = $device->createToken('short', Device::ABILITIES, now()->addMinutes(5))->plainTextToken;

        $this->asToken($token)->getJson('/api/config')->assertOk();

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();
        $this->asToken($token)->getJson('/api/config')->assertUnauthorized();
    });

    it('rejects a token that expired in the past', function () {
        [$device] = $this->enroll();
        $token = $device->createToken('old', Device::ABILITIES, now()->subSecond())->plainTextToken;

        $this->asToken($token)->getJson('/api/config')->assertUnauthorized();
    });

    it('honours the configured token lifetime for new devices', function () {
        $this->freezeTime();
        config(['echoledger.device_token_days' => 30]);
        [$device] = $this->enroll();
        $issued = app(PairingService::class)->issueToken($device);

        expect($issued->accessToken->expires_at->getTimestamp())->toBe(now()->addDays(30)->getTimestamp());
    });

    it('records the time a token was last used', function () {
        [, $token] = $this->enroll();
        expect(PersonalAccessToken::query()->sole()->last_used_at)->toBeNull();

        $this->asToken($token)->getJson('/api/config')->assertOk();

        expect(PersonalAccessToken::query()->sole()->last_used_at)->not->toBeNull();
    });
});

describe('rotation', function () {
    it('issues a new token and revokes the old one immediately', function () {
        [$device, $old] = $this->enroll();

        $response = $this->asToken($old)->postJson('/api/devices/rotate-token')->assertOk()
            ->assertJsonStructure(['token', 'token_expires_at']);
        $new = $response->json('token');

        expect($new)->not->toBe($old)->and($new)->toMatch('/^\d+\|eld_[A-Za-z0-9]+$/');
        $this->asToken($old)->getJson('/api/config')->assertUnauthorized();
        $this->asToken($new)->getJson('/api/config')->assertOk()->assertJsonPath('device.id', $device->id);
    });

    it('keeps exactly one token for the device, with the standard abilities and a fresh expiry', function () {
        $this->freezeTime();
        [$device, $old] = $this->enroll();
        $this->travel(10)->days();

        $response = $this->asToken($old)->postJson('/api/devices/rotate-token')->assertOk();

        $tokens = PersonalAccessToken::query()->get();
        expect($tokens)->toHaveCount(1)
            ->and($tokens->first()->tokenable_id)->toBe($device->id)
            ->and($tokens->first()->abilities)->toEqualCanonicalizing(Device::ABILITIES)
            ->and($tokens->first()->expires_at->getTimestamp())->toBe(now()->addDays(365)->getTimestamp())
            ->and(strtotime($response->json('token_expires_at')))->toBe(now()->addDays(365)->getTimestamp());
    });

    it('can be repeated, and each generation revokes the previous one', function () {
        [, $token] = $this->enroll();
        $generations = [$token];
        foreach (range(1, 3) as $_) {
            $generations[] = $this->asToken(end($generations))->postJson('/api/devices/rotate-token')->assertOk()->json('token');
        }

        foreach (array_slice($generations, 0, 3) as $retired) {
            $this->asToken($retired)->getJson('/api/config')->assertUnauthorized();
        }
        $this->asToken($generations[3])->getJson('/api/config')->assertOk();
        expect(PersonalAccessToken::query()->count())->toBe(1);
    });

    it('revokes only the token presented, not the device\'s other tokens or other devices', function () {
        [$deviceA, $tokenA] = $this->enroll();
        $secondTokenOfA = $deviceA->createToken('second', Device::ABILITIES, now()->addDay())->plainTextToken;
        [, $tokenB] = $this->enroll();

        $this->asToken($tokenA)->postJson('/api/devices/rotate-token')->assertOk();

        $this->asToken($tokenA)->getJson('/api/config')->assertUnauthorized();
        $this->asToken($secondTokenOfA)->getJson('/api/config')->assertOk();
        $this->asToken($tokenB)->getJson('/api/config')->assertOk();
    });

    it('gives the new token no more abilities than the token that asked for it', function () {
        [, $limited] = $this->enroll(abilities: ['library:read']);

        $new = $this->asToken($limited)->postJson('/api/devices/rotate-token')->assertOk()->json('token');

        expect(PersonalAccessToken::findToken($new)->abilities)->toBe(['library:read']);
        $this->asToken($new)->postJson('/api/sessions', [])->assertForbidden();
    });

    it('requires authentication', function () {
        $this->postJson('/api/devices/rotate-token')->assertUnauthorized();
    });

    it('does not carry over an expired token', function () {
        [$device] = $this->enroll();
        $expired = $device->createToken('old', Device::ABILITIES, now()->subMinute())->plainTextToken;

        $this->asToken($expired)->postJson('/api/devices/rotate-token')->assertUnauthorized();
    });

    it('does not expose the secret of the new token anywhere else', function () {
        [, $old] = $this->enroll();
        $response = $this->asToken($old)->postJson('/api/devices/rotate-token')->assertOk();
        $secret = explode('|', $response->json('token'), 2)[1];

        expect(PersonalAccessToken::query()->sole()->token)->not->toContain($secret);
    });
});

describe('revocation', function () {
    it('invalidates every token of a device that is removed', function () {
        [$device, $first] = $this->enroll();
        $second = $device->createToken('second', Device::ABILITIES)->plainTextToken;
        [, $untouched] = $this->enroll();

        $device->delete();

        $this->asToken($first)->getJson('/api/config')->assertUnauthorized();
        $this->asToken($second)->getJson('/api/config')->assertUnauthorized();
        $this->asToken($untouched)->getJson('/api/config')->assertOk();
        expect(PersonalAccessToken::query()->where('tokenable_id', $device->id)->count())->toBe(0);
    });

    it('invalidates a single revoked token without touching the device', function () {
        [$device, $token] = $this->enroll();

        $device->tokens()->delete();

        $this->asToken($token)->getJson('/api/config')->assertUnauthorized();
        expect(Device::query()->find($device->id))->not->toBeNull();
    });

    it('keeps the sessions of a revoked device in the library, detached from it', function () {
        [$revoked] = $this->enroll($owner = User::factory()->create());
        [, $survivor] = $this->enroll($owner);
        $session = CaptureSession::factory()->create(['user_id' => $owner->id, 'device_id' => $revoked->id]);

        $revoked->delete();

        $item = collect($this->asToken($survivor)->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $session->id);
        expect($item)->not->toBeNull()->and($item['device'])->toBeNull();
    });

    it('stops a revoked device from uploading, even mid-upload', function () {
        [$device, $token] = $this->enroll();
        $bytes = Fixtures::audio(2048);
        $created = $this->asToken($token)->createSession($bytes)->assertCreated();
        $recording = $created->json('recordings.0.id');

        $device->delete();

        $this->asToken($token)->postChunk($recording, 0, $bytes)->assertUnauthorized();
        $this->asToken($token)->postJson("/api/recordings/{$recording}/complete")->assertUnauthorized();
    });
});

describe('last seen tracking', function () {
    it('updates last seen and address when the previous value is more than a minute old', function () {
        $this->freezeTime();
        [$device, $token] = $this->enroll();
        $device->forceFill(['last_seen_at' => now()->subMinutes(5), 'last_ip' => '192.0.2.1'])->save();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->asToken($token)->getJson('/api/config')->assertOk();

        $device->refresh();
        expect($device->last_seen_at->getTimestamp())->toBe(now()->getTimestamp())->and($device->last_ip)->toBe('203.0.113.50');
    });

    it('does not write again within the same minute', function () {
        $this->freezeTime();
        [$device, $token] = $this->enroll();
        $seen = now()->subSeconds(20);
        $device->forceFill(['last_seen_at' => $seen, 'last_ip' => '192.0.2.1'])->save();

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.50'])->asToken($token)->getJson('/api/config')->assertOk();

        $device->refresh();
        expect($device->last_seen_at->getTimestamp())->toBe($seen->getTimestamp())->and($device->last_ip)->toBe('192.0.2.1');
    });

    it('sets last seen for a device that has never been seen', function () {
        [$device, $token] = $this->enroll();
        $device->forceFill(['last_seen_at' => null])->save();

        $this->asToken($token)->getJson('/api/config')->assertOk();

        expect($device->refresh()->last_seen_at)->not->toBeNull();
    });
});

describe('rate limits', function () {
    it('defines the documented budgets', function (string $name, int $perMinute) {
        $request = Request::create('/api/x');
        $request->setUserResolver(fn () => Device::factory()->make(['id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV']));

        /** @var Limit $limit */
        $limit = RateLimiter::limiter($name)($request);

        expect($limit->maxAttempts)->toBe($perMinute)->and($limit->decaySeconds)->toBe(60);
    })->with([
        'device' => ['device', 240],
        'uploads' => ['uploads', 600],
        'stt-token' => ['stt-token', 30],
        'pairing' => ['pairing', 5],
        'webhooks' => ['webhooks', 300],
    ]);

    it('keys the authenticated limits on the device so two devices behind one address do not share a budget', function () {
        $request = Request::create('/api/x');
        $request->setUserResolver(fn () => Device::factory()->make(['id' => 'DEVICE_A']));
        $other = Request::create('/api/x');
        $other->setUserResolver(fn () => Device::factory()->make(['id' => 'DEVICE_B']));

        foreach (['device', 'uploads', 'stt-token'] as $name) {
            expect(RateLimiter::limiter($name)($request)->key)->not->toBe(RateLimiter::limiter($name)($other)->key);
        }
    });

    it('answers 429 with Retry-After after 240 requests a minute and leaves other devices unaffected', function () {
        $this->freezeTime();
        [, $busy] = $this->enroll();
        [, $quiet] = $this->enroll();

        foreach (range(1, 240) as $_) {
            $this->asToken($busy)->getJson('/api/clients')->assertOk();
        }
        $blocked = $this->asToken($busy)->getJson('/api/clients');

        $blocked->assertStatus(429);
        expect((int) $blocked->headers->get('Retry-After'))->toBeGreaterThan(0);
        $this->asToken($quiet)->getJson('/api/clients')->assertOk();
    });

    it('lets a rotated token keep sharing the device budget', function () {
        $this->freezeTime();
        [, $token] = $this->enroll();
        foreach (range(1, 239) as $_) {
            $this->asToken($token)->getJson('/api/clients')->assertOk();
        }
        $rotated = $this->asToken($token)->postJson('/api/devices/rotate-token')->assertOk()->json('token'); // the 240th

        $this->asToken($rotated)->getJson('/api/clients')->assertStatus(429);
    });
});
