<?php

declare(strict_types=1);

use App\Models\Device;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

uses(ApiClient::class);

/**
 * Routes behind the device guard, with the Sanctum ability each one requires (null = any valid token).
 *
 * @return array<string, array{0: string, 1: string, 2: string|null}>
 */
function secDeviceGuardedRoutes(): array
{
    return [
        'POST devices/rotate-token' => ['POST', '/api/devices/rotate-token', null],
        'POST devices/sign-out' => ['POST', '/api/devices/sign-out', 'config:read'],
        'POST devices/report' => ['POST', '/api/devices/report', null],
        // Since v1.8: a call the device saw but did not record.
        'POST devices/missed-recordings' => ['POST', '/api/devices/missed-recordings', 'config:read'],
        // Since v1.8.1: screen-share privacy.
        'POST diagnostics/share-checks' => ['POST', '/api/diagnostics/share-checks', 'config:read'],
        'GET config/share-bars' => ['GET', '/api/config/share-bars', 'config:read'],
        // CA-A6: the web calling sites.
        'GET config/call-sites' => ['GET', '/api/config/call-sites', 'config:read'],
        'GET config' => ['GET', '/api/config', 'config:read'],
        'GET me/entitlements' => ['GET', '/api/me/entitlements', 'config:read'],
        'GET v1/plan-change' => ['GET', '/api/v1/plan-change', 'config:read'],
        'PUT me/transcription-key' => ['PUT', '/api/me/transcription-key', 'sessions:write'],
        'DELETE me/transcription-key' => ['DELETE', '/api/me/transcription-key', 'sessions:write'],
        'POST upgrade-requests' => ['POST', '/api/upgrade-requests', 'sessions:write'],
        'PATCH devices/{id}' => ['PATCH', '/api/devices/'.Fx::MISSING_ID, 'sessions:write'],
        'GET upgrade-requests/latest' => ['GET', '/api/upgrade-requests/latest', 'config:read'],
        // Since v1.7: payment receipts.
        'POST upgrade-requests/{id}/proofs' => ['POST', '/api/upgrade-requests/'.Fx::MISSING_ID.'/proofs', 'sessions:write'],
        'GET upgrade-requests/{id}/proofs/{proof}' => ['GET', '/api/upgrade-requests/'.Fx::MISSING_ID.'/proofs/'.Fx::MISSING_ID, 'config:read'],
        'DELETE upgrade-requests/{id}/proofs/{proof}' => ['DELETE', '/api/upgrade-requests/'.Fx::MISSING_ID.'/proofs/'.Fx::MISSING_ID, 'sessions:write'],
        'POST upgrade-requests/{id}/paid' => ['POST', '/api/upgrade-requests/'.Fx::MISSING_ID.'/paid', 'sessions:write'],
        'POST upgrade-requests/{id}/cancel' => ['POST', '/api/upgrade-requests/'.Fx::MISSING_ID.'/cancel', 'sessions:write'],
        // Since 2.0.0-ap: the owner or an admin cancels a plan change that waits to start.
        'POST v1/plan-change/cancel' => ['POST', '/api/v1/plan-change/cancel', 'sessions:write'],
        // Since STO-D: storage add-ons, the packs and asking for one.
        'GET v1/storage/addons' => ['GET', '/api/v1/storage/addons', 'library:read'],
        'POST v1/storage/addon-requests' => ['POST', '/api/v1/storage/addon-requests', 'sessions:write'],
        'POST promo-codes/check' => ['POST', '/api/promo-codes/check', 'config:read'],
        'GET clients' => ['GET', '/api/clients', 'library:read'],
        'DELETE clients/{id}' => ['DELETE', '/api/clients/'.Fx::MISSING_ID, 'sessions:write'],
        'POST clients/{id}/archive' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/archive', 'sessions:write'],
        'POST clients/{id}/unarchive' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/unarchive', 'sessions:write'],
        'GET clients/{id}/rules' => ['GET', '/api/clients/'.Fx::MISSING_ID.'/rules', 'library:read'],
        'GET clients/{id}/members' => ['GET', '/api/clients/'.Fx::MISSING_ID.'/members', 'library:read'],
        'POST clients/{id}/rules' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/rules', 'sessions:write'],
        'DELETE clients/{id}/rules/{rule}' => ['DELETE', '/api/clients/'.Fx::MISSING_ID.'/rules/1', 'sessions:write'],
        'GET clients/{id}/workspace' => ['GET', '/api/clients/'.Fx::MISSING_ID.'/workspace', 'library:read'],
        'GET clients/{id}/overview' => ['GET', '/api/clients/'.Fx::MISSING_ID.'/overview', 'library:read'],
        'GET clients/{id}/bundle' => ['GET', '/api/clients/'.Fx::MISSING_ID.'/bundle', 'library:read'],
        'PUT clients/{id}/brief' => ['PUT', '/api/clients/'.Fx::MISSING_ID.'/brief', 'sessions:write'],
        'POST clients/{id}/brief/refresh' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/brief/refresh', 'sessions:write'],
        'POST clients/{id}/memory' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/memory', 'sessions:write'],
        'PATCH clients/{id}/memory/{item}' => ['PATCH', '/api/clients/'.Fx::MISSING_ID.'/memory/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE clients/{id}/memory/{item}' => ['DELETE', '/api/clients/'.Fx::MISSING_ID.'/memory/'.Fx::MISSING_ID, 'sessions:write'],
        'POST clients/{id}/files' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/files', 'sessions:write'],
        'DELETE clients/{id}/files/{file}' => ['DELETE', '/api/clients/'.Fx::MISSING_ID.'/files/'.Fx::MISSING_ID, 'sessions:write'],
        'POST clients/{id}/ask' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/ask', 'sessions:write'],
        'POST sessions/{id}/ask' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/ask', 'sessions:write'],
        'POST ask' => ['POST', '/api/ask', 'sessions:write'],
        'GET sessions/{id}/notes' => ['GET', '/api/sessions/'.Fx::MISSING_ID.'/notes', 'library:read'],
        'POST sessions/{id}/notes' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/notes', 'sessions:write'],
        'POST transcripts/{id}/suggestions/{suggestion}' => ['POST', '/api/transcripts/'.Fx::MISSING_ID.'/suggestions/0', 'sessions:write'],
        'POST stt/token' => ['POST', '/api/stt/token', 'stt:token'],
        'POST usage' => ['POST', '/api/usage', 'stt:token'],
        'POST live-translate/token' => ['POST', '/api/live-translate/token', 'stt:token'],
        // Since 2.0.0-ad (ADM-01): a refused live session, counted for the admin's alert.
        'POST v1/stt/refusals' => ['POST', '/api/v1/stt/refusals', 'stt:token'],
        // PR-H08: a rating or report of an AI answer.
        'POST v1/ai-feedback' => ['POST', '/api/v1/ai-feedback', 'sessions:write'],
        // PR-H09: Send feedback.
        'POST v1/feedback' => ['POST', '/api/v1/feedback', 'sessions:write'],
        'POST sessions/{id}/opened' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/opened', 'library:read'],
        'DELETE sessions/{id}/opened' => ['DELETE', '/api/sessions/'.Fx::MISSING_ID.'/opened', 'library:read'],
        // Since 2.0.0-y: the same for many.
        'POST sessions/opened' => ['POST', '/api/sessions/opened', 'library:read'],
        'DELETE sessions/opened' => ['DELETE', '/api/sessions/opened', 'library:read'],
        // Since 2.0.0-j: audio only and "Transcribe later".
        'POST sessions/{id}/transcribe' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/transcribe', 'sessions:write'],
        'POST sessions/transcribe' => ['POST', '/api/sessions/transcribe', 'sessions:write'],
        'POST sessions/transcribe-estimate' => ['POST', '/api/sessions/transcribe-estimate', 'library:read'],
        // Since 2.0.0-i: a label's colour.
        'PUT labels/color' => ['PUT', '/api/labels/color', 'sessions:write'],
        // Since 2.0.0-m: lists.
        'GET lists' => ['GET', '/api/lists', 'config:read'],
        'POST lists' => ['POST', '/api/lists', 'sessions:write'],
        'PUT lists/order' => ['PUT', '/api/lists/order', 'sessions:write'],
        'PATCH lists/{key}' => ['PATCH', '/api/lists/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE lists/{key}' => ['DELETE', '/api/lists/'.Fx::MISSING_ID, 'sessions:write'],
        // Since 2.0.0-ce: the default labels, and Undo of a delete.
        'POST lists/defaults' => ['POST', '/api/lists/defaults', 'sessions:write'],
        'POST lists/{key}/restore' => ['POST', '/api/lists/'.Fx::MISSING_ID.'/restore', 'sessions:write'],
        // Since 2.0.0-p: saved views and the filter panel's counts.
        'GET views' => ['GET', '/api/views', 'library:read'],
        'POST views' => ['POST', '/api/views', 'sessions:write'],
        'PUT views/order' => ['PUT', '/api/views/order', 'sessions:write'],
        'PATCH views/{id}' => ['PATCH', '/api/views/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE views/{id}' => ['DELETE', '/api/views/'.Fx::MISSING_ID, 'sessions:write'],
        'GET library/facets' => ['GET', '/api/library/facets', 'library:read'],
        'POST sessions' => ['POST', '/api/sessions', 'sessions:write'],
        'POST sessions/{id}/finish' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/finish', 'sessions:write'],
        'POST sessions/{id}/markers' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/markers', 'sessions:write'],
        'POST sessions/{id}/retranscribe' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/retranscribe', 'sessions:write'],
        'DELETE sessions/{id}/markers/{marker}' => ['DELETE', '/api/sessions/'.Fx::MISSING_ID.'/markers/'.Fx::MISSING_ID, 'sessions:write'],
        'PUT sessions/{id}/speakers' => ['PUT', '/api/sessions/'.Fx::MISSING_ID.'/speakers', 'sessions:write'],
        'PATCH transcripts/{id}' => ['PATCH', '/api/transcripts/'.Fx::MISSING_ID, 'sessions:write'],
        'POST transcripts/{id}/replace' => ['POST', '/api/transcripts/'.Fx::MISSING_ID.'/replace', 'sessions:write'],
        'POST transcripts/{id}/restore' => ['POST', '/api/transcripts/'.Fx::MISSING_ID.'/restore', 'sessions:write'],
        'GET transcripts/{id}/revisions' => ['GET', '/api/transcripts/'.Fx::MISSING_ID.'/revisions', 'library:read'],
        'GET search' => ['GET', '/api/search?q=invoice', 'library:read'],
        'GET transcripts/{id}/export' => ['GET', '/api/transcripts/'.Fx::MISSING_ID.'/export?format=txt', 'library:read'],
        // Since 2.1 (AIX-01): a For AI export made on the queue.
        'GET ai-exports/{id}' => ['GET', '/api/ai-exports/'.Fx::MISSING_ID, 'library:read'],
        'GET transcripts/{id}/views' => ['GET', '/api/transcripts/'.Fx::MISSING_ID.'/views', 'library:read'],
        'POST transcripts/{id}/views' => ['POST', '/api/transcripts/'.Fx::MISSING_ID.'/views', 'sessions:write'],
        'GET sessions/{id}/shares' => ['GET', '/api/sessions/'.Fx::MISSING_ID.'/shares', 'library:read'],
        'POST sessions/{id}/shares' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/shares', 'sessions:write'],
        'DELETE shares/{id}' => ['DELETE', '/api/shares/'.Fx::MISSING_ID, 'sessions:write'],
        'POST clients/{id}/shares' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/shares', 'sessions:write'],
        'GET shares' => ['GET', '/api/shares', 'library:read'],
        'POST sessions/{id}/send' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/send', 'sessions:write'],
        'POST clients/{id}/send' => ['POST', '/api/clients/'.Fx::MISSING_ID.'/send', 'sessions:write'],
        'GET sent' => ['GET', '/api/sent?session_id='.Fx::MISSING_ID, 'library:read'],
        'DELETE sent/{id}' => ['DELETE', '/api/sent/'.Fx::MISSING_ID, 'sessions:write'],
        'GET shared-with-me' => ['GET', '/api/shared-with-me', 'library:read'],
        'POST shared-with-me/{id}/save' => ['POST', '/api/shared-with-me/'.Fx::MISSING_ID.'/save', 'sessions:write'],
        'DELETE shared-with-me/{id}' => ['DELETE', '/api/shared-with-me/'.Fx::MISSING_ID, 'sessions:write'],
        'POST request-links' => ['POST', '/api/request-links', 'sessions:write'],
        'GET request-links' => ['GET', '/api/request-links', 'library:read'],
        'DELETE request-links/{id}' => ['DELETE', '/api/request-links/'.Fx::MISSING_ID, 'sessions:write'],
        'PATCH request-links/{id}' => ['PATCH', '/api/request-links/'.Fx::MISSING_ID, 'sessions:write'],
        'GET request-submissions' => ['GET', '/api/request-submissions', 'library:read'],
        'GET request-submissions/{id}' => ['GET', '/api/request-submissions/'.Fx::MISSING_ID, 'library:read'],
        'GET request-submissions/{id}/zip' => ['GET', '/api/request-submissions/'.Fx::MISSING_ID.'/zip', 'library:read'],
        'DELETE request-submissions/{id}' => ['DELETE', '/api/request-submissions/'.Fx::MISSING_ID, 'sessions:write'],
        'POST request-submissions/{id}/move' => ['POST', '/api/request-submissions/'.Fx::MISSING_ID.'/move', 'sessions:write'],
        'DELETE request-submissions/{id}/parts/{part}' => ['DELETE', '/api/request-submissions/'.Fx::MISSING_ID.'/parts/message', 'sessions:write'],
        'POST request-submissions/{id}/parts/{part}/restore' => ['POST', '/api/request-submissions/'.Fx::MISSING_ID.'/parts/message/restore', 'sessions:write'],
        'GET links/resolve' => ['GET', '/api/links/resolve?url=https%3A%2F%2Fecholedger.test%2Fs%2Fx', 'library:read'],
        'GET vocabulary' => ['GET', '/api/vocabulary', 'library:read'],
        'POST vocabulary/keyterms' => ['POST', '/api/vocabulary/keyterms', 'sessions:write'],
        'POST vocabulary/replacements' => ['POST', '/api/vocabulary/replacements', 'sessions:write'],
        'POST sessions/{id}/recordings' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/recordings', 'sessions:write'],
        'POST sessions/{id}/transcripts' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/transcripts', 'sessions:write'],
        'DELETE sessions/{id}' => ['DELETE', '/api/sessions/'.Fx::MISSING_ID, 'sessions:write'],
        'GET recordings/{id}' => ['GET', '/api/recordings/'.Fx::MISSING_ID, 'recordings:upload'],
        'POST recordings/{id}/chunks' => ['POST', '/api/recordings/'.Fx::MISSING_ID.'/chunks', 'recordings:upload'],
        'POST recordings/{id}/complete' => ['POST', '/api/recordings/'.Fx::MISSING_ID.'/complete', 'recordings:upload'],
        'GET library' => ['GET', '/api/library', 'library:read'],
        'GET sessions/{id}' => ['GET', '/api/sessions/'.Fx::MISSING_ID, 'library:read'],
        'GET transcripts/{id}' => ['GET', '/api/transcripts/'.Fx::MISSING_ID, 'library:read'],
        'POST sessions/{id}/screens' => ['POST', '/api/sessions/'.Fx::MISSING_ID.'/screens', 'sessions:write'],
        'GET sessions/{id}/screens' => ['GET', '/api/sessions/'.Fx::MISSING_ID.'/screens', 'library:read'],
        'DELETE sessions/{id}/screens/{screen}' => ['DELETE', '/api/sessions/'.Fx::MISSING_ID.'/screens/'.Fx::MISSING_ID, 'sessions:write'],
        'GET clients/{id}/screens' => ['GET', '/api/clients/'.Fx::MISSING_ID.'/screens', 'library:read'],
        'GET sessions/{id}/pack' => ['GET', '/api/sessions/'.Fx::MISSING_ID.'/pack', 'library:read'],
        'POST account/sign-out-everywhere' => ['POST', '/api/account/sign-out-everywhere', 'sessions:write'],
        'GET account' => ['GET', '/api/account', 'config:read'],
        // Since 2.0.0-a: the person's "Switch back to classic".
        'PUT account/ui' => ['PUT', '/api/account/ui', 'config:read'],
        'GET account/ui' => ['GET', '/api/account/ui', 'config:read'],
        // Since 2.0.0-w: call rules (404 while the call_rules flag is off, after the token and its ability).
        'GET call-rules' => ['GET', '/api/call-rules', 'config:read'],
        'PUT call-rules/settings' => ['PUT', '/api/call-rules/settings', 'sessions:write'],
        'POST call-rules' => ['POST', '/api/call-rules', 'sessions:write'],
        'PATCH call-rules/{id}' => ['PATCH', '/api/call-rules/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE call-rules/{id}' => ['DELETE', '/api/call-rules/'.Fx::MISSING_ID, 'sessions:write'],
        // Since 2.0.0-x (CC5).
        'PATCH call-rules/preferences' => ['PATCH', '/api/call-rules/preferences', 'sessions:write'],
        'POST call-rules/declined' => ['POST', '/api/call-rules/declined', 'sessions:write'],
        'DELETE call-rules/declined' => ['DELETE', '/api/call-rules/declined', 'sessions:write'],
        // Since 2.0.0-cg: the person's sidebar (404 while the sidebar_custom flag is off, after the token and its ability).
        'GET settings/sidebar' => ['GET', '/api/settings/sidebar', 'config:read'],
        'PUT settings/sidebar' => ['PUT', '/api/settings/sidebar', 'sessions:write'],
        'DELETE account' => ['DELETE', '/api/account', 'sessions:write'],
        'POST account/export' => ['POST', '/api/account/export', 'library:read'],
        'GET account/export/{id}' => ['GET', '/api/account/export/'.Fx::MISSING_ID, 'library:read'],
        // Since 2.0.0-l: account and security from the apps.
        'GET account/security' => ['GET', '/api/account/security', 'config:read'],
        'POST account/proof-code' => ['POST', '/api/account/proof-code', 'sessions:write'],
        'PATCH account' => ['PATCH', '/api/account', 'sessions:write'],
        'POST account/avatar' => ['POST', '/api/account/avatar', 'sessions:write'],
        'DELETE account/avatar' => ['DELETE', '/api/account/avatar', 'sessions:write'],
        'POST account/email' => ['POST', '/api/account/email', 'sessions:write'],
        'POST account/email/confirm' => ['POST', '/api/account/email/confirm', 'sessions:write'],
        'DELETE account/email' => ['DELETE', '/api/account/email', 'sessions:write'],
        'PUT account/password' => ['PUT', '/api/account/password', 'sessions:write'],
        'PATCH account/devices/{id}' => ['PATCH', '/api/account/devices/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE account/devices/{id}' => ['DELETE', '/api/account/devices/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE account/browsers/{id}' => ['DELETE', '/api/account/browsers/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE account/google' => ['DELETE', '/api/account/google', 'sessions:write'],
        'POST account/passkeys/options' => ['POST', '/api/account/passkeys/options', 'sessions:write'],
        'POST account/passkeys' => ['POST', '/api/account/passkeys', 'sessions:write'],
        'PATCH account/passkeys/{id}' => ['PATCH', '/api/account/passkeys/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE account/passkeys/{id}' => ['DELETE', '/api/account/passkeys/'.Fx::MISSING_ID, 'sessions:write'],
        'POST account/two-factor' => ['POST', '/api/account/two-factor', 'sessions:write'],
        'POST account/two-factor/confirm' => ['POST', '/api/account/two-factor/confirm', 'sessions:write'],
        'POST account/two-factor/recovery-codes' => ['POST', '/api/account/two-factor/recovery-codes', 'sessions:write'],
        'DELETE account/two-factor' => ['DELETE', '/api/account/two-factor', 'sessions:write'],
        // Since v1.9 (L1): Live Assist.
        'GET assist/preps' => ['GET', '/api/assist/preps', 'library:read'],
        'GET assist/preps/{id}' => ['GET', '/api/assist/preps/'.Fx::MISSING_ID, 'library:read'],
        'GET assist/sessions' => ['GET', '/api/assist/sessions', 'library:read'],
        'GET assist/sessions/{id}' => ['GET', '/api/assist/sessions/'.Fx::MISSING_ID, 'library:read'],
        'GET assist/sessions/{id}/report' => ['GET', '/api/assist/sessions/'.Fx::MISSING_ID.'/report', 'library:read'],
        'POST assist/preps' => ['POST', '/api/assist/preps', 'sessions:write'],
        'PATCH assist/preps/{id}' => ['PATCH', '/api/assist/preps/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE assist/preps/{id}' => ['DELETE', '/api/assist/preps/'.Fx::MISSING_ID, 'sessions:write'],
        'POST assist/preps/{id}/documents' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/documents', 'sessions:write'],
        'DELETE assist/preps/{id}/documents/{fileId}' => ['DELETE', '/api/assist/preps/'.Fx::MISSING_ID.'/documents/'.Fx::MISSING_ID, 'sessions:write'],
        'POST assist/preps/{id}/arm' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/arm', 'sessions:write'],
        // Since 1.9.0-t: Get ready.
        'GET assist/library' => ['GET', '/api/assist/library', 'library:read'],
        'POST assist/preps/{id}/items' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/items', 'sessions:write'],
        'POST assist/preps/{id}/items/file' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/items/file', 'sessions:write'],
        'POST assist/preps/{id}/items/voice' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/items/voice', 'sessions:write'],
        'POST assist/preps/{id}/voice-words' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/voice-words', 'sessions:write'],
        'POST assist/preps/{id}/items/saved' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/items/saved', 'sessions:write'],
        'PATCH assist/preps/{id}/items/{item}' => ['PATCH', '/api/assist/preps/'.Fx::MISSING_ID.'/items/'.Fx::MISSING_ID, 'sessions:write'],
        'DELETE assist/preps/{id}/items/{item}' => ['DELETE', '/api/assist/preps/'.Fx::MISSING_ID.'/items/'.Fx::MISSING_ID, 'sessions:write'],
        'POST assist/preps/{id}/prepare' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/prepare', 'sessions:write'],
        'POST assist/preps/{id}/correct' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/correct', 'sessions:write'],
        'POST assist/preps/{id}/answers/{index}' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/answers/0', 'sessions:write'],
        'POST assist/preps/{id}/copy' => ['POST', '/api/assist/preps/'.Fx::MISSING_ID.'/copy', 'sessions:write'],
        'POST assist/library' => ['POST', '/api/assist/library', 'sessions:write'],
        'DELETE assist/library/{id}' => ['DELETE', '/api/assist/library/'.Fx::MISSING_ID, 'sessions:write'],
        'POST assist/sessions/{id}/turns' => ['POST', '/api/assist/sessions/'.Fx::MISSING_ID.'/turns', 'sessions:write'],
        'POST assist/sessions/{id}/end' => ['POST', '/api/assist/sessions/'.Fx::MISSING_ID.'/end', 'sessions:write'],
        'DELETE assist/sessions/{id}' => ['DELETE', '/api/assist/sessions/'.Fx::MISSING_ID, 'sessions:write'],
        'POST assist/sessions/{id}/suggestions/{s}/action' => ['POST', '/api/assist/sessions/'.Fx::MISSING_ID.'/suggestions/s1/action', 'sessions:write'],
        'POST assist/sessions/{id}/ask' => ['POST', '/api/assist/sessions/'.Fx::MISSING_ID.'/ask', 'sessions:write'],
        // Since 1.9.0-q: HTTP mode, one app message per POST, the answer streamed back.
        'POST assist/sessions/{id}/live' => ['POST', '/api/assist/sessions/'.Fx::MISSING_ID.'/live', 'sessions:write'],
        // Since v1.8 P6.3: inviting people.
        'GET workspace/invitations' => ['GET', '/api/workspace/invitations', 'config:read'],
        'POST workspace/invitations' => ['POST', '/api/workspace/invitations', 'sessions:write'],
        'DELETE workspace/invitations/{id}' => ['DELETE', '/api/workspace/invitations/999999', 'sessions:write'],
        'POST workspace/invite-links' => ['POST', '/api/workspace/invite-links', 'sessions:write'],
        'DELETE workspace/invite-links/{id}' => ['DELETE', '/api/workspace/invite-links/999999', 'sessions:write'],
        // Since v1.8 P6.4: help and Contact support.
        'GET help/guides' => ['GET', '/api/help/guides', 'config:read'],
        'GET help/guides/{id}' => ['GET', '/api/help/guides/after-a-call', 'config:read'],
        'GET help/whats-new' => ['GET', '/api/help/whats-new', 'config:read'],
        'POST support/messages' => ['POST', '/api/support/messages', 'sessions:write'],
        'POST assist/sessions' => ['POST', '/api/assist/sessions', 'stt:token'],
        'POST assist/sessions/{id}/token' => ['POST', '/api/assist/sessions/'.Fx::MISSING_ID.'/token', 'stt:token'],
        // Since 1.10.5 (V23-33): the phone's token for Show on my phone.
        'POST assist/companion' => ['POST', '/api/assist/companion', 'stt:token'],
    ];
}

dataset('device-guarded routes', secDeviceGuardedRoutes());

/** The guarded routes that require a specific ability; token rotation is open to any valid token (docs/API.md). */
dataset('ability-gated routes', array_filter(secDeviceGuardedRoutes(), fn (array $route): bool => $route[2] !== null));

/** @return array<string, string> */
function secMalformedTokens(): array
{
    return [
        'empty' => '',
        'literal null' => 'null',
        'literal undefined' => 'undefined',
        'single character' => 'x',
        'prefix only' => 'eld_',
        'id and separator only' => '1|',
        'separator only' => '|',
        'id with bare prefix' => '1|eld_',
        'very long' => str_repeat('A', 20000),
        'sql injection' => "1' OR '1'='1",
        'sql injection after id' => "1|' OR 1=1 --",
        'unicode' => "1|eld_\u{202E}\u{1F4A9}",
        'path traversal' => '../../etc/passwd',
        'script tag' => '<script>alert(1)</script>',
    ];
}

it('exposes exactly the documented public API routes and guards every other one', function () {
    $public = [];
    $guarded = 0;
    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/')) {
            continue;
        }
        foreach ($route->methods() as $method) {
            if ($method === 'HEAD') {
                continue;
            }
            in_array('auth:sanctum', $route->gatherMiddleware(), true) ? $guarded++ : $public[] = $method.' '.$route->uri();
        }
    }
    sort($public);

    expect($public)->toBe([
        // Since v1.5 (Phase 1C): what the sign-in screen offers.
        'GET api/auth/options',
        // Since 2.0.0-l: a profile picture, by its signed, expiring, versioned URL (AvatarController checks the signature).
        'GET api/avatars/{user}/{version}',
        // Since v1.9 (L1): the Live Assist relay's internal API, never a device token: HMAC-signed by the relay
        // (VerifyAssistRelay; tests/Feature/Assist/AssistRelayInternalTest.php).
        'GET api/internal/assist/providers',
        'GET api/recordings/{recording}/audio',
        // Since v1.5: signing in with an account (the email and password, or the browser sign-in's code).
        // Since v1.6: the email first, a code by email, and the new account's sign-up.
        'POST api/auth/code',
        'POST api/auth/code/verify',
        'POST api/auth/device/token',
        'POST api/auth/password',
        'POST api/auth/sign-up',
        'POST api/auth/start',
        'POST api/devices/register',
        'POST api/internal/assist/facts',
        'POST api/internal/assist/refused',
        'POST api/internal/assist/suggestions',
        'POST api/internal/assist/summary',
        'POST api/internal/assist/uncharged',
        'POST api/internal/assist/usage',
        'POST api/webhooks/freemius',
        'POST api/webhooks/stt/{provider}',
    ]);
    // A new guarded route must be added to the dataset above so it is covered by every case in this file.
    // 2.0.0-m: the five list routes; since 2.0.0-l 21 more, the account and security routes; 2.0.0-o: the two Ask routes;
    // 2.0.0-p: the five saved view routes and the filter counts; 2.0.0-r: the badge, the Activity's groups and Retry all;
    // 2.0.0-t: Mark as unread (DELETE sessions/{id}/opened); 2.0.0-w: the five call rules routes; 2.0.0-x: three more;
    // 2.0.0-y: Mark as read / unread for many; 2.0.0-ab: Improve (start, read, stop) and the versions (read, use);
    // 2.0.0-ad: the refused live sessions; 2.0.0-ai: archive and unarchive a project; 2.0.0-al: storage, free up and restore audio;
    // 2.1 (AIX-01): a For AI export; STO-D: the storage add-ons and asking for one; 2.0.0-am: Keep recordings for (read,
    // preview, change); 2.0.0-ap: a plan change's preview; PR-H08: rating and reporting an AI answer; PR-H09: Send feedback;
    // CA-A6: the web calling sites; 1.9.0-t (Get ready): the 13 bubble, preparing and saved CV routes; 1.10.2: words
    // spoken into a field; 1.10.5: Show on my phone's token; 2.0.0-bp: who can open a project; 2.0.0-cc: a request
    // link's settings, and its submissions (list, one, delete, a part out and back, move, ZIP); 2.0.0-cd: a project's
    // Overview; 2.0.0-cg: the sidebar (read, change); 2.0.0-ce: the default labels and Undo of a list's delete;
    // 2027-01-01: a device that signs itself out.
    expect($guarded)->toBe(240);
});

it('rejects a missing token with 401 JSON, not a redirect', function (string $method, string $uri) {
    $this->api()->json($method, $uri)->assertUnauthorized();
    $this->api(null, false)->call($method, $uri)->assertUnauthorized();
    $this->api(null, false)->withHeaders(['Accept' => 'text/html'])->call($method, $uri)->assertUnauthorized();
})->with('device-guarded routes');

it('rejects malformed bearer tokens on every guarded route', function (string $method, string $uri) {
    $failures = [];
    foreach (secMalformedTokens() as $label => $token) {
        $status = $this->api()->withHeaders(['Authorization' => 'Bearer '.$token])->json($method, $uri)->getStatusCode();
        if ($status !== 401) {
            $failures[] = "{$label} => {$status}";
        }
    }

    expect($failures)->toBe([]);
})->with('device-guarded routes');

it('rejects authorization schemes other than Bearer', function () {
    $plain = Fx::token(Fx::device());

    foreach (['Basic '.base64_encode('user:'.$plain), 'Token '.$plain, 'Digest '.$plain, $plain] as $header) {
        $this->api()->withHeaders(['Authorization' => $header])->getJson('/api/config')->assertUnauthorized();
    }
});

it('does not accept the token from the query string, a cookie or a body field', function () {
    $plain = Fx::token(Fx::device());

    $this->api()->getJson('/api/config?token='.urlencode($plain))->assertUnauthorized();
    $this->api()->getJson('/api/config?api_token='.urlencode($plain))->assertUnauthorized();
    $this->api()->withUnencryptedCookie('token', $plain)->getJson('/api/config')->assertUnauthorized();
    $this->api()->postJson('/api/devices/rotate-token', ['token' => $plain, 'api_token' => $plain])->assertUnauthorized();
});

it('rejects a token whose secret part was altered', function () {
    $plain = Fx::token(Fx::device());
    $flipped = substr($plain, 0, -1).(str_ends_with($plain, 'a') ? 'b' : 'a');

    $this->api($plain)->getJson('/api/config')->assertOk();
    $this->api($flipped)->getJson('/api/config')->assertUnauthorized();
});

it('rejects one token\'s id paired with another token\'s secret', function () {
    $a = Fx::token(Fx::device());
    $b = Fx::token(Fx::device());
    [$idA] = explode('|', $a, 2);
    [, $secretB] = explode('|', $b, 2);

    $this->api($idA.'|'.$secretB)->getJson('/api/config')->assertUnauthorized();
});

it('stores only a hash of the token and never the plain text', function () {
    $plain = Fx::token(Fx::device());
    [, $secret] = explode('|', $plain, 2);

    $row = DB::table('personal_access_tokens')->first();

    expect($row->token)->toBe(hash('sha256', $secret))
        ->and($row->token)->not->toBe($secret)
        ->and(json_encode($row))->not->toContain($secret);
    expect($plain)->toContain('eld_');
});

it('rejects a revoked token immediately on every guarded route', function (string $method, string $uri) {
    $plain = Fx::token(Fx::device());
    $this->api($plain)->json('GET', '/api/config')->assertOk();

    PersonalAccessToken::findToken($plain)->delete();

    $this->api($plain)->json($method, $uri)->assertUnauthorized();
})->with('device-guarded routes');

it('rejects an expired token on every guarded route', function (string $method, string $uri) {
    $plain = Fx::token(Fx::device(), null, now()->subSecond());

    $this->api($plain)->json($method, $uri)->assertUnauthorized();
})->with('device-guarded routes');

it('stops honouring a token the moment its expiry passes', function () {
    $plain = Fx::token(Fx::device(), null, now()->addMinutes(10));
    $this->api($plain)->getJson('/api/config')->assertOk();

    $this->travel(11)->minutes();

    $this->api($plain)->getJson('/api/config')->assertUnauthorized();
});

it('denies a token that lacks the ability a route requires', function (string $method, string $uri, string $ability) {
    $plain = Fx::token(Fx::device(), array_values(array_diff(Device::ABILITIES, [$ability])));

    $this->api($plain)->json($method, $uri)->assertForbidden();
})->with('ability-gated routes');

it('lets a token holding only the required ability past the ability check', function (string $method, string $uri, string $ability) {
    $plain = Fx::token(Fx::device(), [$ability]);

    $status = $this->api($plain)->json($method, $uri)->getStatusCode();

    expect($status)->not->toBe(401)->and($status)->not->toBe(403);
})->with('ability-gated routes');

it('denies a token with no abilities on every ability-gated route', function (string $method, string $uri, string $ability) {
    $plain = Fx::token(Fx::device(), []);

    $this->api($plain)->json($method, $uri)->assertForbidden();
})->with('ability-gated routes');

it('stops a device token the moment its device is removed', function () {
    $device = Fx::device();
    $plain = Fx::token($device);
    $this->api($plain)->getJson('/api/config')->assertOk();

    $device->delete();

    $this->api($plain)->getJson('/api/config')->assertUnauthorized();
    expect(PersonalAccessToken::query()->count())->toBe(0);
});

it('rejects an orphaned token whose device row vanished without the model event', function () {
    $device = Fx::device();
    $plain = Fx::token($device);
    DB::table('devices')->where('id', $device->id)->delete();

    $this->api($plain)->getJson('/api/config')->assertUnauthorized();
});

it('stops device tokens when the owning user is deleted', function () {
    $user = Fx::user();
    $plain = Fx::token(Fx::device($user));
    $this->api($plain)->getJson('/api/config')->assertOk();

    $user->delete();

    $this->api($plain)->getJson('/api/config')->assertUnauthorized();
});

it('does not let an admin web session satisfy the device guard', function () {
    $this->actingAs(Fx::superAdmin(), 'web');

    $this->api()->getJson('/api/config')->assertUnauthorized();
    $this->api()->getJson('/api/library')->assertUnauthorized();
    $this->api()->postJson('/api/sessions', Fx::sessionPayload())->assertUnauthorized();
});

it('does not let a device token open the admin panel or the admin media route', function () {
    $plain = Fx::token(Fx::device());

    $this->api($plain, false)->get('/app')->assertRedirect();
    $this->api($plain, false)->get('/admin-media/recordings/'.Fx::MISSING_ID)->assertRedirect();
});

it('revokes the old token as soon as it is rotated and issues one that works', function () {
    $old = Fx::token(Fx::device());

    $new = $this->api($old)->postJson('/api/devices/rotate-token')->assertOk()->json('token');

    expect($new)->not->toBe($old);
    $this->api($old)->getJson('/api/config')->assertUnauthorized();
    $this->api($new)->getJson('/api/config')->assertOk();
    expect(PersonalAccessToken::query()->count())->toBe(1);
});

it('gives a rotated token a bounded lifetime', function () {
    $response = $this->api(Fx::token(Fx::device()))->postJson('/api/devices/rotate-token')->assertOk();

    $expires = Carbon::parse($response->json('token_expires_at'));

    expect($expires->isFuture())->toBeTrue()
        ->and($expires->lessThanOrEqualTo(now()->addDays(366)))->toBeTrue();
});

it('keeps a rotated token no more privileged than the token that asked for it', function () {
    $limited = Fx::token(Fx::device(), ['library:read']);

    $new = $this->api($limited)->postJson('/api/devices/rotate-token')->assertOk()->json('token');

    // The replacement must not be able to do anything the limited token could not.
    $this->api($new)->postJson('/api/sessions', Fx::sessionPayload())->assertForbidden();
});

it('lets one device rotate its own token without touching a sibling device\'s token', function () {
    $user = Fx::user();
    $tokenA = Fx::token(Fx::device($user));
    $tokenB = Fx::token(Fx::device($user));

    $this->api($tokenA)->postJson('/api/devices/rotate-token')->assertOk();

    $this->api($tokenB)->getJson('/api/config')->assertOk();
});
