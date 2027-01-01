<?php

declare(strict_types=1);

use App\Models\AiExport;
use App\Models\AiFeedback;
use App\Models\AppFeedback;
use App\Models\AssistLibraryFile;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\CallDeclinedOffer;
use App\Models\CallRule;
use App\Models\CaptureSession;
use App\Models\ClientFile;
use App\Models\Device;
use App\Models\LabelList;
use App\Models\LabelListUndo;
use App\Models\MissedRecording;
use App\Models\Passkey;
use App\Models\RequestSubmission;
use App\Models\SavedView;
use App\Models\Screen;
use App\Models\SentItem;
use App\Models\SessionLabel;
use App\Models\SessionMarker;
use App\Models\ShareCheckResult;
use App\Models\UpgradeRequest;
use App\Models\UpgradeRequestProof;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\Library\SavedViews;
use App\Services\Lists\LabelLists;
use App\Services\ShareLinks;
use App\Services\Sharing\RequestLinks;
use App\Services\Storage\StorageMeter;
use App\Services\Workspaces\Workspaces;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/../../Facts/Support/fact_world.php';

/*
| The isolation cases, shared by WorkspaceIsolationTest (workspace A against workspace B, B20) and PrivacyTest (an owner
| against a member of the same workspace, v1.5): the world, every id and secret of the other side, and one case per API
| route.
*/

/** API routes outside the device token, each with the reason it is safe without a workspace. */
const ISO_API_BYPASS = [
    'api.devices.register' => 'pairing: the one-time code decides the workspace',
    'api.auth.options' => 'sign-in options: server-wide settings (password, Google, sign-up), no workspace data',
    'api.auth.password' => 'signing in: the account decides the workspace (its current one)',
    'api.auth.device.token' => 'signing in: the approved one-time code decides the workspace',
    'api.auth.start' => 'signing in (v1.6): whether an address has an account and its ways in, no workspace data',
    'api.auth.code' => 'signing in (v1.6): emails a code to the address typed, no workspace data',
    'api.auth.code.verify' => 'signing in (v1.6): the emailed code decides the account, then its current workspace',
    'api.auth.sign-up' => 'signing up (v1.6): the new account and its own new workspace',
    'api.webhooks.stt' => 'provider callback: found by transcript id and verified signature',
    'api.webhooks.freemius' => 'card payment callback: HMAC signature of the raw body checked first; the account is found by its email and the request it sent to card checkout',
    'api.recordings.audio' => 'signed, expiring URL issued to a device of the workspace',
    'api.avatars.show' => 'signed, expiring, versioned URL of a profile picture, given only where the API already shows that person (since 2.0.0-l)',
    // Since v1.9 (L1): the Live Assist relay, HMAC-signed with the server's own secret, never a device token; it finds
    // a session by its id, which only a relay token the server minted for that session carries.
    'api.internal.assist.providers' => 'the relay: provider keys and the model catalog, no workspace data',
    'api.internal.assist.usage' => 'the relay: a suggestion\'s cost, found by the session id of its signed token',
    'api.internal.assist.suggestions' => 'the relay: a suggestion\'s words, found by the session id of its signed token',
    'api.internal.assist.facts' => 'the relay: the facts ledger, found by the session id of its signed token',
    'api.internal.assist.summary' => 'the relay: the running summary, found by the session id of its signed token',
    'api.internal.assist.uncharged' => 'the relay: seconds a session lost to our own failures, found by the session id of its signed token',
    'api.internal.assist.refused' => 'the relay: the AI company takes no request of our own account, one word signed by the relay and nothing of a person',
];

/** Named web routes outside Filament, each with the reason it is safe without a workspace. */
const ISO_WEB_BYPASS = [
    'share.show' => 'public share link: the token is the only key',
    'share.unlock' => 'public share link: the token is the only key',
    'share.audio' => 'public share link: the token is the only key',
    'share.download' => 'public share link: the token is the only key',
    'share.project' => 'public project link: the token is the only key',
    'share.project.unlock' => 'public project link: the token is the only key',
    'share.project.session' => 'public project link: the token is the only key',
    'share.project.audio' => 'public project link: the token is the only key',
    'share.project.download' => 'public project link: the token is the only key',
    'papers.check' => 'whether a PDF is the original: open to everyone, and it names no person and no page',
    'papers.check.file' => 'whether a PDF is the original: open to everyone, and it names no person and no page',
    'request.show' => 'public request link: the token is the only key',
    'request.files.store' => 'public request link: the token is the only key',
    'request.files.chunk' => 'public request link: the token is the only key',
    'request.files.complete' => 'public request link: the token is the only key',
    'request.sends' => 'public request link: the token is the only key (2.0.0-cc, then the send token)',
    'request.submissions' => 'public request link: the token is the only key (2.0.0-cc, with the send token)',
    'app-links' => 'Android App Links statement: the app package and signing keys, no workspace data',
    'passkey-origins' => 'WebAuthn related origins: the names this server answers to, no workspace data',
    'site.home' => 'public landing page: no workspace data',
    'health.php' => 'the web PHP\'s own health check for the deploy (W-INC-1124): ok or not, server-wide, no workspace data',
    'healthz' => 'the outside uptime monitor\'s check (QA-H10): a word per server-wide check, no account or workspace data',
    'site.pricing' => 'public pricing page (v2.0, for everyone since v2.1): the plans on offer, server-wide, no workspace data',
    'site.refund' => 'public refund policy (since v2.1): the company\'s words, no workspace data',
    'site.refund-policy' => 'the refund policy\'s other address (since v2.1): a redirect, no data',
    'site.contact' => 'public contact page (since v2.1): the company\'s details, no workspace data',
    'site.about' => 'public about page (since v2.1): the company\'s details, no workspace data',
    'site.interview-coach' => 'public Interview coach page (since PR-H01): the plans on offer, server-wide, no workspace data',
    'site.security' => 'public security page (since v2.1): how recordings are protected, no workspace data',
    'site.support' => 'the contact page\'s other address (since v2.1): a redirect, no data',
    'site.help' => 'the contact page\'s other address (since v2.1): a redirect, no data',
    'site.sitemap' => 'the public pages for search engines (since v2.1): addresses only, no workspace data',
    'site.robots' => 'robots.txt (since v2.1): the sitemap\'s address, no workspace data',
    'site.security-txt' => 'security.txt (since v2.1, RFC 9116): the support address, no workspace data',
    'legacy.profile' => 'the account page\'s old address (before v1.7): a redirect to Settings, no data',
    'legacy.security' => 'the security centre\'s old address (before v1.7): a redirect to Settings, no data',
    'app.passkeys' => 'the desktop app\'s passkeys link (since 2.0.0-l): a redirect to Settings, no data',
    'legacy.console' => 'the app\'s old addresses under /admin (before v1.6): a redirect to the same path under /app, no data',
    'downloads' => 'public downloads page: the apps\' builds, server-wide, no workspace data',
    'downloads.android' => 'public update manifest of the phone app, server-wide',
    'downloads.desktop' => 'public update manifest of the desktop app, server-wide',
    'downloads.file' => 'a published build by its file name, server-wide',
    'passkeys.login.options' => 'sign-in, before any workspace',
    'passkeys.login' => 'sign-in, before any workspace',
    'screens.media' => 'signed, expiring URL of a screen moment issued to a device of the workspace',
    'auth.google.redirect' => 'sign-in with Google, before any workspace',
    'auth.google.callback' => 'sign-in with Google, before any workspace',
    'auth.google.confirm' => 'sign-in with Google, before any workspace',
    'auth.google.confirm.store' => 'sign-in with Google, before any workspace',
    'auth.google.adult' => 'sign-up with Google, before any workspace',
    'auth.google.adult.store' => 'sign-up with Google, before any workspace',
    'device.sign-in' => 'the apps\' browser sign-in: the signed-in person approves a device for their own account',
    'device.sign-in.approve' => 'the apps\' browser sign-in: the signed-in person approves a device for their own account',
    'invitations.show' => 'signed link of one invitation: the token and the invited address are the only keys',
    // Since v1.8 P6.3: an invite link's page; its secret token decides the team, and joining needs a signed-in account.
    'join.show' => 'invite link: the secret token decides the team, nothing of any workspace shows but its name',
    'join.resume' => 'invite link: the one this visitor opened, from their own session (encrypted)',
    'join.accept' => 'invite link: the one this visitor opened, from their own session; the signed-in account joins it',
    'invitations.accept' => 'signed link of one invitation: the token and the invited address are the only keys',
    'account.delete' => 'deleting one\'s own account: the signed-in person only, no workspace data',
    'account.delete.store' => 'deleting one\'s own account: the signed-in person only, no workspace data',
    'account.delete.code' => 'deleting one\'s own account: an email code sent to the signed-in person\'s own address, for their own account only',
    'account.email.restore' => 'signed, expiring link mailed to the old address of one person\'s own email change (since 2.0.0-l)',
    'account.email.restore.store' => 'signed, expiring link mailed to the old address of one person\'s own email change (since 2.0.0-l)',
    'account.export.download' => 'signed, expiring link of one person\'s own data export',
    'account.timezone' => 'the signed-in person\'s own time zone, kept once from their browser: no workspace data',
    'student.confirm' => 'signed, expiring link mailed to one person\'s own university address (since PR-H06): names that address, no workspace data',
    'student.confirm.store' => 'signed, expiring link mailed to one person\'s own university address (since PR-H06): confirms only that person\'s own address',
    'ai-exports.download' => 'signed, expiring link of one person\'s own For AI export (since 2.1)',
    'legal.terms' => 'public legal page: no workspace data',
    'sign-up' => 'a redirect to the sign-up or sign-in page, before any workspace',
    'legal.privacy' => 'public legal page: no workspace data',
    'mcp.oauth.protected-resource' => 'the connector\'s OAuth discovery: addresses and the scope, no workspace data',
    'mcp.oauth.protected-resource.nested' => 'the connector\'s OAuth discovery: addresses and the scope, no workspace data',
    'mcp.oauth.authorization-server' => 'the connector\'s OAuth discovery: addresses and the scope, no workspace data',
    'mcp.oauth.authorization-server.nested' => 'the connector\'s OAuth discovery: addresses and the scope, no workspace data',
    'mcp.oauth.register' => 'dynamic client registration: a name and redirect addresses, no account or workspace data',
    'passport.authorizations.authorize' => 'the connector\'s sign-in: the signed-in person is asked about their own account',
    'passport.authorizations.approve' => 'the connector\'s sign-in: the signed-in person approves an app for their own account',
    'passport.authorizations.deny' => 'the connector\'s sign-in: the signed-in person refuses an app for their own account',
    'connector.confirm' => 'the connector\'s sign-in: the signed-in person proves it is them, for their own account only',
    'connector.code' => 'the connector\'s sign-in: an email code sent to the signed-in person\'s own address, for their own account only',
    'passport.token' => 'the connector\'s sign-in: the one-time code and its verifier decide the person',
    'mcp' => 'the connector: a person\'s token, and its tools ask as the apps do (ConnectorToolsTest)',
];

const ISO_MISSING_EXPORT = '01ARZ3NDEKTSV4RRFFQ69G5FAV';

const ISO_SECRETS = ['BOB-SECRET-TITLE', 'BOBSECRETTRANSCRIPT', 'BOB-SECRET-CLIENT', 'BOB-SECRET-DEVICE', 'BOBSECRETTERM', 'bobsecretlabel', 'BOBSECRETNOTE',
    // What Bob's project knows (factsFill): its topics, its facts with their quotes, his own rule and its agreements.
    'MARKTOPICBOB', 'MARKFACTBOB', 'MARKRULEBOB', 'MARKDEALBOB'];

/**
 * Alice (a super admin, so every console page opens) and Bob with everything a person can have. Bob has his own workspace,
 * or with `$sameWorkspace` he is a member of Alice's (v1.5: private all the same).
 *
 * @return array<string, mixed>
 */
function isoWorld(bool $sameWorkspace = false): array
{
    $alice = Fx::superAdmin();
    $aliceDevice = Fx::device($alice, ['name' => 'Alice phone']);
    Fx::readyRecording(Fx::session($alice, $aliceDevice, ['title' => 'Alice call']), 'alice audio');

    $bob = Fx::user();
    if ($sameWorkspace) {
        $team = Workspace::query()->findOrFail($alice->current_workspace_id);
        app(Workspaces::class)->addMember($team, $bob);
        app(Workspaces::class)->switchTo($bob, $team);
        $bob->refresh();
    }
    $device = Fx::device($bob, ['name' => 'BOB-SECRET-DEVICE']);
    $client = Fx::client($bob, 'BOB-SECRET-CLIENT');
    $client->keyterms()->create(['term' => 'BOBSECRETTERM']);
    $session = Fx::session($bob, $device, ['title' => 'BOB-SECRET-TITLE', 'client_id' => $client->id]);
    $recording = Fx::readyRecording($session, Fixtures::audio(128, 'BOB-AUDIO-'));
    $transcript = Fx::transcript($session, 'BOBSECRETTRANSCRIPT spoken here');
    $marker = SessionMarker::query()->create(['capture_session_id' => $session->id, 'at_ms' => 1000, 'note' => 'BOBSECRETNOTE', 'source' => 'device']);
    SessionLabel::query()->create(['capture_session_id' => $session->id, 'label' => 'bobsecretlabel']);
    // Since 2.0.0-ce: labels v2 on for everyone, and a list Bob deleted a moment ago, his alone to bring back.
    app(InterfaceFlags::class)->set(InterfaceFlags::LABELS_V2, true, 0, [], []);
    $bobUndo = LabelListUndo::query()->create(['workspace_id' => $session->workspace_id, 'user_id' => $bob->id, 'label_key' => 'bobsecretlabel deleted',
        'name' => 'bobsecretlabel deleted', 'color' => '#e15f56', 'icon' => 'flame', 'position' => 0, 'labels' => ['bobsecretlabel deleted' => [$session->id]],
        'restore_until' => now()->addMinute()]);
    // Since 2.0.0-p: Bob's saved view, its name and search his own.
    $bobView = app(SavedViews::class)->create((int) $session->workspace_id, $bob->id, ['name' => 'BOB-SECRET-TITLE view', 'search' => 'BOBSECRETTRANSCRIPT',
        'filters' => ['labels' => ['op' => 'is', 'values' => ['bobsecretlabel']]]])['view'];
    $screen = Screen::query()->create(['workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id, 'at_ms' => 1000, 'width' => 1, 'height' => 1,
        'trigger' => 'manual', 'sha256' => str_repeat('b', 64), 'mime' => 'image/png', 'bytes' => 1, 'ocr_text' => 'BOBSECRETNOTE on the screen']);
    ['link' => $share, 'url' => $shareUrl] = app(ShareLinks::class)->create($session, 3600, null, false, 'Bob');
    $binned = Fx::session($bob, $device, ['title' => 'BOB-SECRET-TITLE binned']);
    $binned->delete();
    $uploading = Fx::session($bob, $device, ['title' => 'BOB-SECRET-TITLE uploading']);
    $upload = Fx::pendingRecording($uploading, str_repeat('b', 2048), 1024);
    ['link' => $requestLink] = app(RequestLinks::class)->create($client->workspace_id, $bob->id, $client, 'BOB-SECRET-TITLE request', null, 20, 100);
    // Since 2.0.0-cc: request messages on for everyone, and a message someone sent Bob with his link.
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, true, 0, [], []);
    $requestSubmission = RequestSubmission::acrossPeople()->create(['request_link_id' => $requestLink->id, 'workspace_id' => $requestLink->workspace_id, 'user_id' => $bob->id,
        'client_id' => $client->id, 'sender_name' => 'BOB-SECRET-CLIENT sender', 'message_html' => '<p>BOBSECRETNOTE</p>', 'message_text' => 'BOBSECRETNOTE', 'message_chars' => 13]);
    $sent = SentItem::query()->create(['workspace_id' => $session->workspace_id, 'from_user_id' => $bob->id, 'to_user_id' => Fx::user()->id, 'kind' => 'session', 'capture_session_id' => $session->id, 'title' => 'BOB-SECRET-TITLE sent', 'sent_at' => now()]);
    // Since v1.7: Bob's upgrade request with a receipt not sent yet.
    $upgrade = UpgradeRequest::query()->create(['user_id' => $bob->id, 'workspace_id' => $bob->current_workspace_id, 'plan' => 'pro', 'status' => UpgradeRequest::PENDING]);
    $proof = UpgradeRequestProof::query()->create(['upgrade_request_id' => $upgrade->id, 'user_id' => $bob->id, 'kind' => 'image', 'mime' => 'image/webp', 'name' => 'BOB-SECRET-RECEIPT.png',
        'bytes' => 1, 'sha256' => str_repeat('c', 64), 'path' => 'payment-proofs/bob.elr', 'thumb_path' => 'payment-proofs/bob-thumb.elr']);
    // Since 2.0.0-ap: a plan change approved to start in Bob's own workspace next month (in a shared workspace a
    // change belongs to the workspace, its owner's to see and cancel, so there is none).
    $bobWaiting = $sameWorkspace ? null : UpgradeRequest::query()->forceCreate(['user_id' => $bob->id, 'workspace_id' => $bob->current_workspace_id, 'plan' => 'free', 'approved_plan' => 'free',
        'status' => UpgradeRequest::APPROVED, 'direction' => UpgradeRequest::LOWER, 'starts_at' => now()->addMonth(), 'decided_at' => now()]);
    // Since v1.8: a call Bob's phone saw but did not record.
    $missed = MissedRecording::query()->create(['user_id' => $bob->id, 'device_id' => $device->id, 'workspace_id' => $device->workspace_id, 'client_ref' => '7d1e0c2a-5b3f-4e8d-9a61-0f2b4c6d8e10',
        'platform' => 'android', 'source_app' => 'whatsapp', 'call_started_at' => now()->subHour(), 'call_duration_s' => 60, 'reason' => 'permission']);
    // Since v1.9 (L1): Live Assist on for everyone, and Bob's prep and session with words of his.
    app(InterfaceFlags::class)->set('live_assist', true, 0, [], []);
    // Since 2.0.0-bb: Show on my phone on for everyone, so its token endpoint looks the session up.
    app(InterfaceFlags::class)->set(InterfaceFlags::CA_PHONE_VIEW, true, 0, [], []);
    $assistPrep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $bob->id, 'meeting_type' => 'boss', 'title' => 'BOB-SECRET-TITLE prep',
        'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
    // Since 1.9.0-t (Get ready): Bob's bubble and his saved CV.
    $assistPrepItem = AssistPrepItem::query()->create(['assist_prep_id' => $assistPrep->id, 'workspace_id' => $device->workspace_id, 'user_id' => $bob->id,
        'section' => 'job', 'kind' => 'text', 'text' => 'BOB-SECRET-JOB', 'status' => 'ready']);
    $assistLibraryFile = AssistLibraryFile::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $bob->id, 'name' => 'bob-cv.txt',
        'mime' => 'text/plain', 'size_bytes' => 10, 'text' => 'BOB-SECRET-CV', 'status' => 'ready']);
    $assistSession = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $bob->id, 'device_id' => $device->id, 'mode' => 'fast',
        'platform' => 'android', 'status' => 'active', 'started_at' => now(), 'last_token_at' => now(), 'summary' => 'BOBSECRETNOTE summary']);
    AssistTurn::query()->create(['assist_session_id' => $assistSession->id, 'client_ref' => 'bob-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 10, 'text' => 'BOBSECRETTRANSCRIPT asked']);
    // Since v1.8 P6.3: an invitation and an invite link of a team of Bob's (never Alice's workspace).
    $bobTeam = Workspace::query()->create(['name' => 'BOB-SECRET-TEAM', 'plan_id' => Workspace::query()->findOrFail($device->workspace_id)->plan_id]);
    $bobInvitation = WorkspaceInvitation::query()->create(['workspace_id' => $bobTeam->id, 'email' => 'bob-secret-invitee@example.test', 'role' => 'member',
        'token_hash' => hash('sha256', 'bob-invitation'), 'invited_by' => $bob->id, 'expires_at' => now()->addDay()]);
    $bobLink = WorkspaceInviteLink::query()->create(['workspace_id' => $bobTeam->id, 'role' => 'member', 'token_hash' => hash('sha256', 'bob-link'),
        'created_by' => $bob->id, 'expires_at' => now()->addDay()]);
    // Since 2.0.0-l: a passkey of Bob's (account and security from the apps).
    $bobPasskey = Passkey::query()->create(['user_id' => $bob->id, 'name' => 'BOB-SECRET-DEVICE passkey', 'credential_id' => 'bob-credential', 'credential' => '{}']);
    // Since 2.0.0-cg: the sidebar's own routes on for everyone, and Bob's layout (Help hidden), his alone.
    app(InterfaceFlags::class)->set(InterfaceFlags::SIDEBAR_CUSTOM, true, 0, [], []);
    $bob->forceFill(['sidebar' => json_encode(['hidden' => ['help']]), 'sidebar_version' => 1])->save();
    // Since 2.0.0-w: call rules on for everyone, and a rule of Bob's naming a person he calls.
    app(InterfaceFlags::class)->set(InterfaceFlags::CALL_RULES, true, 0, [], []);
    $bobRule = CallRule::query()->create(['user_id' => $bob->id, 'kind' => 'contact', 'match_key' => '+923009990001', 'number' => '+923009990001',
        'name' => 'BOB-SECRET-CLIENT contact', 'action' => 'dont_record']);
    // Since 2.0.0-x: an offer Bob turned down, naming the same person.
    CallDeclinedOffer::query()->create(['user_id' => $bob->id, 'kind' => 'contact', 'number' => '+923009990001', 'name' => 'BOB-SECRET-CLIENT declined',
        'match_key' => '+923009990001', 'declined_at' => now()]);
    // Since 2.1 (AIX-01): a For AI export of Bob's recording, made on the queue.
    $aiExport = AiExport::query()->create(['user_id' => $bob->id, 'workspace_id' => $session->workspace_id, 'capture_session_id' => $session->id,
        'transcript_id' => $transcript->id, 'format' => 'ai_zip', 'status' => 'ready', 'filename' => 'BOB-SECRET-TITLE (for AI).zip',
        'path' => 'exports/ai/bob.zip.elr', 'bytes' => 1, 'expires_at' => now()->addDay(), 'completed_at' => now()]);
    // Since the facts with proof: Bob's project knows topics, facts, his own rule, agreements and the sources read.
    $file = ClientFile::query()->create(['workspace_id' => $client->workspace_id, 'user_id' => $bob->id, 'client_id' => $client->id, 'name' => 'Quotation.pdf',
        'mime' => 'application/pdf', 'size_bytes' => 1200, 'status' => 'ready', 'pages' => 1, 'text' => "=== Page 1 ===\nBOBSECRETNOTE on paper"]);
    $facts = factsFill(['user' => $bob, 'client' => $client, 'session' => $session, 'transcript' => $transcript, 'file' => $file], 'BOB');
    app('auth')->forgetGuards();

    return compact('file', 'facts', 'aiExport', 'bobRule', 'bobView', 'bobPasskey', 'bobUndo', 'alice', 'aliceDevice', 'bob', 'device', 'client', 'session', 'recording', 'transcript', 'marker', 'share', 'binned', 'upload', 'requestLink', 'requestSubmission', 'shareUrl', 'screen', 'sent', 'upgrade', 'bobWaiting', 'proof', 'missed', 'assistPrep', 'assistPrepItem', 'assistLibraryFile', 'assistSession', 'bobInvitation', 'bobLink');
}

/** Every id of workspace B; none may appear in an answer to workspace A. */
function isoIds(array $b): array
{
    return [$b['device']->id, $b['client']->id, $b['session']->id, $b['recording']->id, $b['transcript']->id, $b['marker']->id, $b['share']->id, $b['binned']->id, $b['upload']->id, $b['requestLink']->id, $b['requestSubmission']->id, $b['screen']->id, $b['sent']->id, $b['upgrade']->id, ...($b['bobWaiting'] !== null ? [$b['bobWaiting']->id] : []), $b['proof']->id, $b['missed']->id, $b['bobPasskey']->id, $b['bobRule']->id,
        $b['file']->id, ...array_merge(...array_values($b['facts']))];
}

/**
 * API cases by route name: [method, uri, body, expectation]. `404` = the documented not-found answer; `list` = a
 * normal answer for A's own data; a closure decides for answers with a special shape.
 *
 * @return array<string, array{0: string, 1: string, 2: array<string, mixed>, 3: int|string|Closure(TestResponse): bool}>
 */
function isoApiCases(array $b): array
{
    $s = $b['session']->id;
    $t = $b['transcript']->id;

    return [
        'api.devices.rotate' => ['POST', '/api/devices/rotate-token', [], 'list'],
        // Writes only about the calling device: no id in the request, the device decides the workspace.
        'api.devices.report' => ['POST', '/api/devices/report', ['platform' => 'android', 'checks' => [['key' => 'voice_notes', 'state' => 'ok']]], 'list'],
        'api.config' => ['GET', '/api/config', [], 'list'],
        // Since v1.8.1: a Share Check result about the calling device only (ids in the body are never read; since the
        // audit's S3 its platform is the device's own), and the server-wide sharing-bar patterns. No route reads results back.
        'api.diagnostics.share-checks' => ['POST', '/api/diagnostics/share-checks', ['platform' => $b['aliceDevice']->platform->value, 'os_build' => '16', 'app_version' => '1.8.1', 'method' => 'recording_callback', 'result' => 'pass', 'device_id' => $b['device']->id, 'user_id' => $b['bob']->id],
            fn (TestResponse $r): bool => $r->status() === 201 && ShareCheckResult::query()->where('device_id', $b['device']->id)->doesntExist()],
        'api.config.share-bars' => ['GET', '/api/config/share-bars', [], 'list'],
        // CA-A6: the server-wide web calling sites; nobody's data.
        'api.config.call-sites' => ['GET', '/api/config/call-sites', [], 'list'],
        // Since v1.8: a call the calling device saw but did not record. Ids in the body are never read, and B's own
        // client_ref is a new event of A's device: never B's row, nor its id.
        'api.devices.missed-recordings' => ['POST', '/api/devices/missed-recordings', ['client_ref' => $b['missed']->client_ref, 'platform' => 'android', 'source_app' => 'whatsapp',
            'call_started_at' => now()->subMinutes(10)->toIso8601String(), 'call_duration_s' => 30, 'reason' => 'helper_not_armed',
            'id' => $b['missed']->id, 'device_id' => $b['device']->id, 'user_id' => $b['bob']->id, 'workspace_id' => $b['device']->workspace_id],
            fn (TestResponse $r): bool => $r->status() === 201 && $r->json('data.id') !== $b['missed']->id && unscoped(fn (): bool => MissedRecording::query()->where('device_id', $b['device']->id)->count() === 1
                && MissedRecording::query()->whereKey($b['missed']->id)->value('reason') === 'permission'
                && MissedRecording::query()->where('device_id', $b['aliceDevice']->id)->where('client_ref', $b['missed']->client_ref)->exists())],
        'api.security' => ['GET', '/api/security', [], 'list'],
        'api.clients' => ['GET', '/api/clients', [], 'list'],
        'api.stt.token' => ['POST', '/api/stt/token', ['use_case' => 'live_captions', 'session_id' => $s], 404],
        'api.usage.store' => ['POST', '/api/usage', ['report_id' => 'iso-report-1', 'use_case' => 'dictation', 'provider' => 'assemblyai', 'session_id' => $s, 'streamed_ms' => 1000, 'channels' => 1],
            fn (TestResponse $r): bool => $r->status() === 201 && $r->json('report.session_id') === null],
        'api.sessions.store' => ['POST', '/api/sessions', Fx::sessionPayload(['client_id' => $b['client']->id]), 404],
        'api.sessions.finish' => ['POST', "/api/sessions/{$s}/finish", ['ended_at' => '2026-10-24T09:10:00Z', 'duration_ms' => 1000, 'artifacts' => [Fx::artifact()]], 404],
        'api.sessions.recordings' => ['POST', "/api/sessions/{$s}/recordings", Fx::artifact(['role' => 'channel_1']), 404],
        'api.sessions.transcripts' => ['POST', "/api/sessions/{$s}/transcripts", ['kind' => 'live', 'provider' => 'x', 'segments' => Fx::segments('HIJACK')], 404],
        'api.sessions.destroy' => ['DELETE', "/api/sessions/{$s}", [], 404],
        'api.sessions.update' => ['PATCH', "/api/sessions/{$s}", ['title' => 'hijacked'], 404],
        'api.sessions.bulk' => ['POST', '/api/sessions/bulk', ['ids' => [$s], 'action' => 'delete'], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('changed') === 0],
        // Since 2.0.0-j: the other side's recording is none of this person's to transcribe or count.
        'api.sessions.transcribe' => ['POST', "/api/sessions/{$s}/transcribe", [], 404],
        // The answer names the ids it skipped, as the contract says: the caller's own input, with the same not_found an
        // unknown id gets. That echo (and nothing else of the other side) is allowed: the fifth item.
        'api.sessions.transcribe.many' => ['POST', '/api/sessions/transcribe', ['ids' => [$s]],
            fn (TestResponse $r): bool => $r->status() === 202 && $r->json('started') === [] && $r->json('skipped') === [['id' => $s, 'code' => 'not_found']],
            ['{"id":"'.$s.'","code":"not_found"}']],
        'api.sessions.transcribe.estimate' => ['POST', '/api/sessions/transcribe-estimate', ['ids' => [$s]],
            fn (TestResponse $r): bool => $r->status() === 200 && $r->json('items') === [] && $r->json('minutes') === 0],
        // Since 2.0.0-i: the other side's label is no label of this person's, so nothing is coloured or re-synced.
        'api.labels.color' => ['PUT', '/api/labels/color', ['label' => 'bobsecretlabel', 'color' => '#000000'], 404],
        // Since 2.0.0-m: the other side's label is no list of this person's: never listed, renamed, deleted or ordered.
        'api.lists' => ['GET', '/api/lists', [], 'list'],
        'api.lists.store' => ['POST', '/api/lists', ['name' => 'Alice list'], fn (TestResponse $r): bool => $r->status() === 201
            && unscoped(fn (): bool => SessionLabel::query()->where('capture_session_id', $b['session']->id)->pluck('label')->all() === ['bobsecretlabel'])],
        'api.lists.update' => ['PATCH', '/api/lists/bobsecretlabel', ['name' => 'hijacked'], 404],
        'api.lists.destroy' => ['DELETE', '/api/lists/bobsecretlabel', [], 404],
        'api.lists.order' => ['PUT', '/api/lists/order', ['keys' => ['bobsecretlabel']], fn (TestResponse $r): bool => $r->status() === 422
            && unscoped(fn (): bool => LabelList::query()->where('user_id', $b['bob']->id)->doesntExist() || LabelList::query()->where('user_id', $b['bob']->id)->pluck('position')->all() === [0])],
        // Since 2.0.0-ce: the default labels go to this person's own lists only, and the list Bob deleted is his alone to
        // bring back: to anybody else it is gone (410), and his recording, his lists and his Undo stay as they were.
        'api.lists.defaults' => ['POST', '/api/lists/defaults', [], fn (TestResponse $r): bool => $r->status() === 200 && count((array) $r->json('added')) === 5
            && unscoped(fn (): bool => LabelList::query()->where('user_id', $b['bob']->id)->whereIn('label_key', array_keys(LabelLists::DEFAULTS))->doesntExist())],
        'api.lists.restore' => ['POST', '/api/lists/'.rawurlencode('bobsecretlabel deleted').'/restore', [], fn (TestResponse $r): bool => $r->status() === 410
            && $r->json('code') === 'restore_expired' && unscoped(fn (): bool => LabelListUndo::query()->whereKey($b['bobUndo']->id)->exists()
                && LabelList::query()->where('label_key', 'bobsecretlabel deleted')->doesntExist()
                && SessionLabel::query()->where('capture_session_id', $b['session']->id)->pluck('label')->all() === ['bobsecretlabel'])],
        'api.clients.store' => ['POST', '/api/clients', ['name' => 'Alice new client'], fn (TestResponse $r): bool => $r->status() === 201],
        'api.clients.update' => ['PATCH', "/api/clients/{$b['client']->id}", ['name' => 'hijacked'], 404],
        'api.clients.destroy' => ['DELETE', "/api/clients/{$b['client']->id}", [], 404],
        'api.clients.archive' => ['POST', "/api/clients/{$b['client']->id}/archive", [], 404],
        'api.clients.unarchive' => ['POST', "/api/clients/{$b['client']->id}/unarchive", [], 404],
        'api.clients.rules' => ['GET', "/api/clients/{$b['client']->id}/rules", [], 404],
        'api.clients.members' => ['GET', "/api/clients/{$b['client']->id}/members", [], 404],
        'api.clients.rules.store' => ['POST', "/api/clients/{$b['client']->id}/rules", ['kind' => 'title', 'value' => 'hijack'], 404],
        'api.clients.rules.destroy' => ['DELETE', "/api/clients/{$b['client']->id}/rules/1", [], 404],
        'api.clients.workspace' => ['GET', "/api/clients/{$b['client']->id}/workspace", [], 404],
        'api.clients.overview' => ['GET', "/api/clients/{$b['client']->id}/overview", [], 404],
        'api.clients.bundle' => ['GET', "/api/clients/{$b['client']->id}/bundle", [], 404],
        'api.clients.brief.update' => ['PUT', "/api/clients/{$b['client']->id}/brief", ['sections' => ['goal' => 'hijacked']], 404],
        'api.clients.brief.refresh' => ['POST', "/api/clients/{$b['client']->id}/brief/refresh", [], 404],
        'api.clients.memory.store' => ['POST', "/api/clients/{$b['client']->id}/memory", ['kind' => 'decision', 'text' => 'hijacked'], 404],
        'api.clients.memory.update' => ['PATCH', "/api/clients/{$b['client']->id}/memory/{$b['client']->id}", ['text' => 'hijacked'], 404],
        'api.clients.memory.destroy' => ['DELETE', "/api/clients/{$b['client']->id}/memory/{$b['client']->id}", [], 404],
        'api.clients.files.store' => ['POST', "/api/clients/{$b['client']->id}/files", ['text' => 'hijacked'], 404],
        'api.clients.files.destroy' => ['DELETE', "/api/clients/{$b['client']->id}/files/{$b['client']->id}", [], 404],
        'api.clients.ask' => ['POST', "/api/clients/{$b['client']->id}/ask", ['question' => 'What was agreed?'], 404],
        // Since 2.0.0-o: the other side's recording is none of this person's to ask about. Ask across recordings has no
        // id to try: without an AI key here it answers 409 (or 403 on a plan without AI notes) and the leak check below
        // still reads the answer. What reaches the AI is covered by AskEverywhereTest ("never reads another workspace's,
        // a teammate's, the person's other workspace's or a binned recording"), with a fake AI that keeps every passage.
        'api.sessions.ask' => ['POST', "/api/sessions/{$s}/ask", ['question' => 'What was agreed?'], 404],
        'api.ask' => ['POST', '/api/ask', ['question' => 'What was agreed?'], fn (TestResponse $r): bool => in_array($r->status(), [403, 409], true)],
        'api.sessions.notes' => ['GET', "/api/sessions/{$s}/notes", [], 404],
        'api.sessions.notes.make' => ['POST', "/api/sessions/{$s}/notes", [], 404],
        'api.transcripts.suggestions' => ['POST', "/api/transcripts/{$t}/suggestions/0", ['accept' => true], 404],
        'api.devices.revoke' => ['DELETE', "/api/devices/{$b['device']->id}", [], 404],
        'api.devices.rename' => ['PATCH', "/api/devices/{$b['device']->id}", ['name' => 'hijacked'], 404],
        'api.sessions.restore' => ['POST', "/api/sessions/{$b['binned']->id}/restore", [], 404],
        'api.bin.destroy' => ['DELETE', "/api/bin/{$b['binned']->id}", [], 404],
        'api.sessions.markers.store' => ['POST', "/api/sessions/{$s}/markers", ['at_ms' => 10], 404],
        'api.sessions.retranscribe' => ['POST', "/api/sessions/{$s}/retranscribe", ['language' => 'ur'], 404],
        'api.sessions.improve.store' => ['POST', "/api/sessions/{$s}/improve", [], 404],
        'api.sessions.improve.destroy' => ['DELETE', "/api/sessions/{$s}/improve", [], 404],
        'api.sessions.versions.use' => ['POST', "/api/sessions/{$s}/versions/{$s}/use", [], 404],
        'api.sessions.markers.destroy' => ['DELETE', "/api/sessions/{$s}/markers/{$b['marker']->id}", [], 404],
        'api.sessions.speakers' => ['PUT', "/api/sessions/{$s}/speakers", ['names' => ['A' => 'X']], 404],
        'api.sessions.shares.store' => ['POST', "/api/sessions/{$s}/shares", ['expires_in' => 3600], 404],
        'api.shares.destroy' => ['DELETE', "/api/shares/{$b['share']->id}", [], 404],
        'api.clients.shares.store' => ['POST', "/api/clients/{$b['client']->id}/shares", ['audience' => 'public'], 404],
        'api.shares' => ['GET', '/api/shares', [], 'list'],
        'api.sessions.send' => ['POST', "/api/sessions/{$s}/send", ['to' => [$b['bob']->email]], 404],
        'api.clients.send' => ['POST', "/api/clients/{$b['client']->id}/send", ['to' => [$b['bob']->email]], 404],
        // What was sent is the sender's own list: Bob's to someone is not Alice's to read or take back.
        'api.sent' => ['GET', "/api/sent?session_id={$s}", [], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('data') === []],
        // Since 2.0.0-af: with neither, everything the caller sent in their workspace, and nothing Bob sent.
        'api.sent.all' => ['GET', '/api/sent', [], 'list'],
        'api.sent.destroy' => ['DELETE', "/api/sent/{$b['sent']->id}", [], 404],
        // Shared with me is the person's own list: nothing of B was sent to A.
        'api.shared' => ['GET', '/api/shared-with-me', [], 'list'],
        'api.shared.save' => ['POST', "/api/shared-with-me/{$s}/save", [], 404],
        'api.shared.destroy' => ['DELETE', "/api/shared-with-me/{$s}", [], 404],
        'api.request-links.store' => ['POST', '/api/request-links', ['client_id' => $b['client']->id], 404],
        'api.request-links' => ['GET', '/api/request-links', [], 'list'],
        'api.request-links.update' => ['PATCH', "/api/request-links/{$b['requestLink']->id}", ['name_required' => true], 404],
        'api.request-links.destroy' => ['DELETE', "/api/request-links/{$b['requestLink']->id}", [], 404],
        'api.request-submissions' => ['GET', '/api/request-submissions', [], 'list'],
        'api.request-submissions.show' => ['GET', "/api/request-submissions/{$b['requestSubmission']->id}", [], 404],
        'api.request-submissions.zip' => ['GET', "/api/request-submissions/{$b['requestSubmission']->id}/zip", [], 404],
        'api.request-submissions.destroy' => ['DELETE', "/api/request-submissions/{$b['requestSubmission']->id}", [], 404],
        'api.request-submissions.move' => ['POST', "/api/request-submissions/{$b['requestSubmission']->id}/move", ['client_id' => null], 404],
        'api.request-submissions.parts.destroy' => ['DELETE', "/api/request-submissions/{$b['requestSubmission']->id}/parts/message", [], 404],
        'api.request-submissions.parts.restore' => ['POST', "/api/request-submissions/{$b['requestSubmission']->id}/parts/message/restore", [], 404],
        // B's own share link is not A's to open in the app: the same 404 as an unknown link.
        'api.links.resolve' => ['GET', '/api/links/resolve?url='.rawurlencode($b['shareUrl']), [], 404],
        'api.vocabulary.keyterms' => ['POST', '/api/vocabulary/keyterms', ['term' => 'Hijack', 'client_id' => $b['client']->id], 404],
        'api.vocabulary.replacements' => ['POST', '/api/vocabulary/replacements', ['from' => 'a', 'to' => 'b', 'client_id' => $b['client']->id], 404],
        'api.transcripts.update' => ['PATCH', "/api/transcripts/{$t}", ['edits' => [['index' => 0, 'text' => 'hijacked']]], 404],
        'api.transcripts.replace' => ['POST', "/api/transcripts/{$t}/replace", ['find' => 'BOB', 'replace' => 'X'], 404],
        'api.transcripts.restore' => ['POST', "/api/transcripts/{$t}/restore", ['revision_id' => 1], 404],
        'api.library' => ['GET', '/api/library?since=1970-01-01T00:00:00Z&limit=100&include_deleted=1', [], 'list'],
        'api.library.views' => ['GET', '/api/library/views', [], 'list'],
        // Since 2.0.0-p: the filter counts (never Bob's projects, labels or recordings) and saved views (never his).
        // The id Alice named comes back as she sent it (her filter, with no name and nothing counted), and nothing else of Bob's.
        'api.library.facets' => ['GET', '/api/library/facets?filters='.urlencode((string) json_encode(['project' => ['op' => 'is', 'values' => [$b['client']->id]]])), [],
            fn (TestResponse $r): bool => $r->status() === 200 && $r->json('total') === 0 && collect($r->json('sections.project'))->firstWhere('value', $b['client']->id) === ['value' => $b['client']->id, 'count' => 0, 'name' => null, 'color' => null, 'parent_id' => null],
            [$b['client']->id]],
        'api.views' => ['GET', '/api/views', [], 'list'],
        'api.views.store' => ['POST', '/api/views', ['name' => 'Alice view'], fn (TestResponse $r): bool => $r->status() === 201
            && unscoped(fn (): bool => SavedView::query()->withoutGlobalScopes()->where('user_id', $b['bob']->id)->pluck('name')->all() === ['BOB-SECRET-TITLE view'])],
        'api.views.update' => ['PATCH', "/api/views/{$b['bobView']['id']}", ['name' => 'hijacked'], 404],
        'api.views.destroy' => ['DELETE', "/api/views/{$b['bobView']['id']}", [], 404],
        'api.views.order' => ['PUT', '/api/views/order', ['ids' => [$b['bobView']['id']]], fn (TestResponse $r): bool => $r->status() === 422],
        'api.bin' => ['GET', '/api/bin', [], 'list'],
        'api.storage' => ['GET', '/api/storage', [], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('recordings_count') === 1],
        // Since STO-B: always the device's own person's storage, and freeing up only ever touches their own recordings.
        'api.v1.storage' => ['GET', '/api/v1/storage', [], fn (TestResponse $r): bool => $r->status() === 200
            && $r->json('data.used_bytes') === app(StorageMeter::class)->count($b['alice']->id)['total']],
        'api.storage.free-up' => ['POST', '/api/v1/storage/free-up', ['preview' => false, 'old_audio_days' => 0, 'large_imports' => true, 'large_min_mb' => 1, 'empty_trash' => true,
            'user_id' => $b['bob']->id, 'session_id' => $s], fn (TestResponse $r): bool => $r->status() === 200
            && unscoped(fn (): bool => CaptureSession::query()->withTrashed()->whereKey($b['binned']->id)->exists()
                && CaptureSession::query()->whereKey($s)->whereNull('audio_deleted_at')->exists())],
        // Since STO-B: only the person's own audio comes back from Trash; anyone else's recording is not found.
        'api.sessions.audio.restore' => ['POST', "/api/sessions/{$s}/audio/restore", [], 404],
        'api.activity' => ['GET', '/api/activity', [], 'list'],
        'api.activity.read' => ['POST', '/api/activity/read', [], 'list'],
        // Since 2.0.0-r: the badge counts the person's own only (tests/Feature/Api/BadgeTest.php).
        'api.badge' => ['GET', '/api/badge', [], 'list'],
        // Since 2.0.0-r: the Activity's groups, the person's own (tests/Feature/Api/ActivityDedupeTest.php).
        'api.activity.groups' => ['GET', '/api/activity/groups', [], 'list'],
        // Since 2.0.0-r: Retry all sets the person's own time only (tests/Feature/Api/UploadRetriesTest.php).
        'api.activity.retry-all' => ['POST', '/api/activity/retry-all', ['group' => 'upload_failed'], fn (TestResponse $r): bool => $r->status() === 202
            && unscoped(fn (): bool => User::query()->whereKey($b['bob']->id)->value('retry_requested_at') === null)],
        'api.sessions.export' => ['POST', '/api/sessions/export', ['ids' => [$s], 'format' => 'txt'],
            // Same answer as for unknown ids: nothing of the workspace matched.
            fn (TestResponse $r): bool => $r->status() === 409 && $r->json('code') === 'nothing_to_export'],
        'api.search' => ['GET', '/api/search?q=BOBSECRETTRANSCRIPT', [], 'list'],
        'api.sessions.show' => ['GET', "/api/sessions/{$s}", [], 404],
        'api.sessions.improve.show' => ['GET', "/api/sessions/{$s}/improve", [], 404],
        'api.sessions.versions' => ['GET', "/api/sessions/{$s}/versions", [], 404],
        'api.sessions.opened' => ['POST', "/api/sessions/{$s}/opened", [], 404],
        'api.sessions.unopened' => ['DELETE', "/api/sessions/{$s}/opened", [], 404],
        // Since 2.0.0-y: B's recording among many is listed back as not found, never marked, never an error.
        'api.sessions.opened.many' => ['POST', '/api/sessions/opened', ['ids' => [$s]],
            fn (TestResponse $r): bool => $r->status() === 200 && $r->json('done') === [] && $r->json('not_found') === [$s],
            ['"not_found":["'.$s.'"]']],
        'api.sessions.unopened.many' => ['DELETE', '/api/sessions/opened', ['ids' => [$s]],
            fn (TestResponse $r): bool => $r->status() === 200 && $r->json('done') === [] && $r->json('not_found') === [$s],
            ['"not_found":["'.$s.'"]']],
        // Since 2.0.0-ad (ADM-01): a refusal is counted server-wide, with nothing of anyone; the answer has no body.
        'api.stt.refusals' => ['POST', '/api/v1/stt/refusals', ['kind' => 'no_credit', 'source' => 'captions'],
            fn (TestResponse $r): bool => $r->status() === 204 && $r->getContent() === ''],
        // PR-H08: a rating or report is always the token's person's own, whatever ids the body carries; Bob gets none.
        'api.v1.ai-feedback' => ['POST', '/api/v1/ai-feedback', ['surface' => 'ask', 'rating' => 'down', 'reason' => 'wrong', 'client' => 'android',
            'user_id' => $b['bob']->id, 'workspace_id' => $b['device']->workspace_id],
            fn (TestResponse $r): bool => $r->status() === 201 && AiFeedback::query()->whereKey((string) $r->json('id'))->value('user_id') === $b['aliceDevice']->user_id
                && ! AiFeedback::query()->where('user_id', $b['bob']->id)->exists()],
        // PR-H09: feedback is always the token's person's own, from their device, whatever ids the body carries; Bob gets none.
        'api.v1.feedback' => ['POST', '/api/v1/feedback', ['message' => 'A note', 'user_id' => $b['bob']->id, 'workspace_id' => $b['device']->workspace_id, 'device_id' => $b['device']->id],
            fn (TestResponse $r): bool => $r->status() === 201
                && AppFeedback::query()->whereKey((string) $r->json('id'))->where('user_id', $b['aliceDevice']->user_id)->where('device_id', $b['aliceDevice']->id)->exists()
                && ! AppFeedback::query()->where('user_id', $b['bob']->id)->exists()],
        // Live Translate holds no workspace data; without a Soniox key it says so and leaks nothing of the other one.
        'api.live-translate.token' => ['POST', '/api/live-translate/token', ['mode' => 'game', 'target_language' => 'en'],
            fn (TestResponse $r): bool => $r->status() === 503 && $r->json('code') === 'provider_not_configured'],
        'api.transcripts.show' => ['GET', "/api/transcripts/{$t}", [], 404],
        'api.transcripts.revisions' => ['GET', "/api/transcripts/{$t}/revisions", [], 404],
        'api.transcripts.export' => ['GET', "/api/transcripts/{$t}/export?format=txt", [], 404],
        // Since 2.1 (AIX-01): For AI, with screens, and a For AI export of Bob's made on the queue.
        'api.transcripts.export.ai_zip' => ['GET', "/api/transcripts/{$t}/export?format=ai_zip", [], 404],
        'api.transcripts.export.ai_pdf' => ['GET', "/api/transcripts/{$t}/export?format=ai_pdf", [], 404],
        'api.ai-exports.show' => ['GET', "/api/ai-exports/{$b['aiExport']->id}", [], 404],
        'api.transcripts.views' => ['GET', "/api/transcripts/{$t}/views", [], 404],
        'api.transcripts.views.make' => ['POST', "/api/transcripts/{$t}/views", [], 404],
        'api.sessions.shares' => ['GET', "/api/sessions/{$s}/shares", [], 404],
        'api.vocabulary' => ['GET', '/api/vocabulary?client_id='.$b['client']->id, [], 404],
        'api.recordings.show' => ['GET', "/api/recordings/{$b['upload']->id}", [], 404],
        'api.recordings.chunks' => ['POST', "/api/recordings/{$b['upload']->id}/chunks", [], 404],
        'api.recordings.complete' => ['POST', "/api/recordings/{$b['upload']->id}/complete", [], 404],
        'api.sessions.screens.store' => ['POST', "/api/sessions/{$s}/screens", ['at_ms' => 0, 'width' => 1, 'height' => 1, 'trigger' => 'manual', 'sha256' => str_repeat('a', 64)], 404],
        'api.sessions.screens' => ['GET', "/api/sessions/{$s}/screens", [], 404],
        'api.sessions.screens.destroy' => ['DELETE', "/api/sessions/{$s}/screens/{$b['screen']->id}", [], 404],
        'api.clients.screens' => ['GET', "/api/clients/{$b['client']->id}/screens", [], 404],
        'api.sessions.pack' => ['GET', "/api/sessions/{$s}/pack?format=html", [], 404],
        // Your account (v1.5): only the device's own person, never workspace B. Signing out everywhere ends this
        // device's token too, so it comes last.
        'api.account' => ['GET', '/api/account', [], 'list'],
        // Since 2.0.0-a: "Switch back to classic" changes only the calling device's own person (no id in the request);
        // the answer is that person's flags. The test checks afterwards that Bob's setting did not move.
        'api.account.ui' => ['PUT', '/api/account/ui', ['classic' => true], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('ui_classic') === true],
        // Since 2.0.0-g: the calling person's own design switch.
        'api.account.ui.show' => ['GET', '/api/account/ui', [], 'list'],
        // Since 2.0.0-am (STO-A): the calling person's own retention; the preview counts only their own recordings.
        'api.settings.retention' => ['GET', '/api/settings/retention', [], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('days') === null],
        'api.settings.retention.preview' => ['GET', '/api/settings/retention/preview?days=1&scope=all', [], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('recordings') === 0],
        'api.settings.retention.update' => ['PUT', '/api/settings/retention', ['days' => 7], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('days') === 7],
        // Since 2.0.0-cg: the asking person's own sidebar, never Bob's (his hides Help).
        'api.settings.sidebar' => ['GET', '/api/settings/sidebar', [], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('hidden') === []],
        'api.settings.sidebar.update' => ['PUT', '/api/settings/sidebar', ['names' => false], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('names') === false && $r->json('hidden') === []],
        // Since 2.0.0-w: call rules are the calling person's own, account-wide. Bob's rule is never listed, changed or
        // removed; a rule for the same number is the caller's own new one.
        'api.call-rules' => ['GET', '/api/call-rules', [], 'list'],
        'api.call-rules.settings' => ['PUT', '/api/call-rules/settings', ['after_call' => 'always_audio'], 'list'],
        'api.call-rules.store' => ['POST', '/api/call-rules', ['kind' => 'contact', 'number' => '+923009990001', 'action' => 'always_audio'],
            fn (TestResponse $r): bool => $r->status() === 201 && $r->json('action') === 'always_audio'],
        'api.call-rules.update' => ['PATCH', "/api/call-rules/{$b['bobRule']->id}", ['action' => 'ask'], 404],
        'api.call-rules.destroy' => ['DELETE', "/api/call-rules/{$b['bobRule']->id}", [], 404],
        // Since 2.0.0-x: preferences and turned-down offers are the calling person's own; Bob's never show.
        'api.call-rules.preferences' => ['PATCH', '/api/call-rules/preferences', ['hint_seen' => true], 'list'],
        'api.call-rules.declined' => ['POST', '/api/call-rules/declined', ['kind' => 'source', 'source_app' => 'zoom'],
            fn (TestResponse $r): bool => $r->status() === 201],
        'api.call-rules.declined.forget' => ['DELETE', '/api/call-rules/declined', [], fn (TestResponse $r): bool => $r->status() === 204],
        // Entitlements (v1.6): only the device's own person in its own workspace, never B's numbers or names.
        'api.me.entitlements' => ['GET', '/api/me/entitlements', [], 'list'],
        // Since 2.0.0-ap: a plan change's preview counts only the device's own person and its workspace.
        'api.v1.plan-change' => ['GET', '/api/v1/plan-change?plan=pro', [], fn (TestResponse $r): bool => $r->status() === 200
            && $r->json('data.storage.used_bytes') === app(StorageMeter::class)->count($b['alice']->id)['total'] && $r->json('data.waiting') === null],
        // A person's own key: only ever their own (no id in the request); a wrong key says so and changes nothing of B.
        'api.me.transcription-key.put' => ['PUT', '/api/me/transcription-key', ['provider' => 'groq', 'key' => 'short'],
            fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'invalid_key'],
        'api.me.transcription-key.delete' => ['DELETE', '/api/me/transcription-key', [], fn (TestResponse $r): bool => $r->status() === 204],
        // B's upgrade request is never A's: A has none, whatever B asked for.
        'api.upgrade-requests.latest' => ['GET', '/api/upgrade-requests/latest', [], 404],
        // Since v1.6.2: another workspace's code is no different from an unknown one.
        'api.promo-codes.check' => ['POST', '/api/promo-codes/check', ['code' => 'NO-SUCH-CODE'], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'invalid_promo_code'],
        'api.upgrade-requests.store' => ['POST', '/api/upgrade-requests', ['plan' => 'no-such-plan'], fn (TestResponse $r): bool => $r->status() === 422],
        // Since v1.7: Bob's request and receipt are the same 404 as unknown ones.
        'api.upgrade-requests.proofs.show' => ['GET', "/api/upgrade-requests/{$b['upgrade']->id}/proofs/{$b['proof']->id}", [], 404],
        'api.upgrade-requests.proofs.store' => ['POST', "/api/upgrade-requests/{$b['upgrade']->id}/proofs", [], 404],
        'api.upgrade-requests.proofs.destroy' => ['DELETE', "/api/upgrade-requests/{$b['upgrade']->id}/proofs/{$b['proof']->id}", [], 404],
        'api.upgrade-requests.paid' => ['POST', "/api/upgrade-requests/{$b['upgrade']->id}/paid", ['payment_reference' => 'HIJACK'], 404],
        'api.upgrade-requests.cancel' => ['POST', "/api/upgrade-requests/{$b['upgrade']->id}/cancel", [], 404],
        // Since 2.0.0-ap: only the device's own workspace's waiting change; B's requests stay as they are.
        'api.v1.plan-change.cancel' => ['POST', '/api/v1/plan-change/cancel', [], fn (TestResponse $r): bool => $r->status() === 404
            && $r->json('code') === 'not_found' && unscoped(fn (): bool => UpgradeRequest::query()->whereKey($b['upgrade']->id)->value('status') === UpgradeRequest::PENDING
                && ($b['bobWaiting'] === null || UpgradeRequests::waitsToStart(UpgradeRequest::query()->findOrFail($b['bobWaiting']->id))))],
        // Since STO-D: the storage add-ons list shows A's own requests only (none), and asking never makes one for B.
        'api.v1.storage.addons' => ['GET', '/api/v1/storage/addons', [], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('data.request') === null],
        'api.v1.storage.addon-requests.store' => ['POST', '/api/v1/storage/addon-requests', ['addon_id' => 999999, 'user_id' => $b['bob']->id],
            fn (TestResponse $r): bool => in_array($r->status(), [403, 404], true)
                && unscoped(fn (): bool => UpgradeRequest::query()->where('kind', UpgradeRequest::KIND_STORAGE)->doesntExist())],
        'api.account.destroy' => ['DELETE', '/api/account', [], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'validation_failed'],
        'api.account.export' => ['POST', '/api/account/export', [], fn (TestResponse $r): bool => $r->status() === 202],
        'api.account.export.show' => ['GET', '/api/account/export/'.ISO_MISSING_EXPORT, [], 404],
        // Since 2.0.0-l (account and security from the apps): only the calling device's own person; Bob's device and
        // passkey are the same 404 as unknown ids, and nothing here signs this device out.
        'api.account.security' => ['GET', '/api/account/security', [], 'list'],
        'api.account.update' => ['PATCH', '/api/account', ['name' => 'Alice Renamed'], fn (TestResponse $r): bool => $r->status() === 200 && $r->json('name') === 'Alice Renamed'],
        'api.account.proof-code' => ['POST', '/api/account/proof-code', [], fn (TestResponse $r): bool => $r->status() === 409 && $r->json('code') === 'proof_code_not_needed'],
        'api.account.avatar.store' => ['POST', '/api/account/avatar', [], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'validation_failed'],
        'api.account.avatar.destroy' => ['DELETE', '/api/account/avatar', [], fn (TestResponse $r): bool => $r->status() === 204],
        'api.account.email' => ['POST', '/api/account/email', ['email' => 'alice-new@example.test'], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'proof_required'],
        'api.account.email.confirm' => ['POST', '/api/account/email/confirm', ['code' => '000000'], fn (TestResponse $r): bool => $r->status() === 410 && $r->json('code') === 'expired'],
        'api.account.email.cancel' => ['DELETE', '/api/account/email', [], fn (TestResponse $r): bool => $r->status() === 204],
        'api.account.password' => ['PUT', '/api/account/password', ['current' => 'password', 'new' => 'short'], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('error_codes.new.0.code') === 'too_short'],
        'api.account.devices.rename' => ['PATCH', "/api/account/devices/{$b['device']->id}", ['name' => 'hijacked'], 404],
        'api.account.devices.revoke' => ['DELETE', "/api/account/devices/{$b['device']->id}", [], 404],
        'api.account.browsers.revoke' => ['DELETE', '/api/account/browsers/'.str_repeat('b', 32), [], 404],
        'api.account.google.unlink' => ['DELETE', '/api/account/google', [], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'proof_required'],
        // Adding a way in needs proof first (the ceremony it opens is bound to it): nothing of B either way.
        'api.account.passkeys.options' => ['POST', '/api/account/passkeys/options', [], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'proof_required'],
        'api.account.passkeys.store' => ['POST', '/api/account/passkeys', ['ceremony' => 'not-a-ceremony', 'credential' => ['id' => 'x']], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'invalid_passkey'],
        'api.account.passkeys.rename' => ['PATCH', "/api/account/passkeys/{$b['bobPasskey']->id}", ['name' => 'hijacked'], 404],
        'api.account.passkeys.remove' => ['DELETE', "/api/account/passkeys/{$b['bobPasskey']->id}", ['password' => 'password'], 404],
        'api.account.two-factor.begin' => ['POST', '/api/account/two-factor', [], fn (TestResponse $r): bool => $r->status() === 409 && $r->json('code') === 'already_enabled'],
        'api.account.two-factor.confirm' => ['POST', '/api/account/two-factor/confirm', ['ceremony' => 'x', 'code' => '123456'], fn (TestResponse $r): bool => $r->status() === 409 && $r->json('code') === 'already_enabled'],
        'api.account.two-factor.recovery-codes' => ['POST', '/api/account/two-factor/recovery-codes', [], fn (TestResponse $r): bool => $r->status() === 422 && $r->json('code') === 'proof_required'],
        'api.account.two-factor.disable' => ['DELETE', '/api/account/two-factor', [], fn (TestResponse $r): bool => $r->status() === 409 && $r->json('code') === 'required_for_staff'],
        'api.account.sign-out-everywhere' => ['POST', '/api/account/sign-out-everywhere', [], fn (TestResponse $r): bool => $r->status() === 204],
        // Since v1.8 P6.3: inviting people; another workspace's invitation and link are the same 404 as unknown ids.
        'api.workspace.invitations' => ['GET', '/api/workspace/invitations', [], 'list'],
        'api.workspace.invitations.store' => ['POST', '/api/workspace/invitations', ['email' => 'iso-new@example.test', 'role' => 'member'], fn (TestResponse $r): bool => in_array($r->status(), [201, 403], true)],
        'api.workspace.invitations.destroy' => ['DELETE', "/api/workspace/invitations/{$b['bobInvitation']->id}", [], 404],
        'api.workspace.invite-links.store' => ['POST', '/api/workspace/invite-links', ['role' => 'viewer'], fn (TestResponse $r): bool => in_array($r->status(), [201, 403], true)],
        'api.workspace.invite-links.destroy' => ['DELETE', "/api/workspace/invite-links/{$b['bobLink']->id}", [], 404],
        // Since v1.8 P6.4: the guide and the release notes are the server's, the same for everyone; support writes A's own.
        'api.help.guides' => ['GET', '/api/help/guides?q=call', [], 'list'],
        'api.help.guides.show' => ['GET', '/api/help/guides/after-a-call', [], 'list'],
        'api.help.whats-new' => ['GET', '/api/help/whats-new', [], 'list'],
        'api.support.messages' => ['POST', '/api/support/messages', ['subject' => 'Hi', 'message' => 'A question', 'include_device_report' => true], fn (TestResponse $r): bool => $r->status() === 202],
        // Since v1.9 (L1): Live Assist. Lists hold only Alice's own; Bob's prep and session are the same 404 as unknown ids.
        'api.assist.preps' => ['GET', '/api/assist/preps', [], 'list'],
        'api.assist.preps.store' => ['POST', '/api/assist/preps', ['meeting_type' => 'general'], fn (TestResponse $r): bool => $r->status() === 201],
        'api.assist.preps.show' => ['GET', "/api/assist/preps/{$b['assistPrep']->id}", [], 404],
        'api.assist.preps.update' => ['PATCH', "/api/assist/preps/{$b['assistPrep']->id}", ['title' => 'HIJACK'], 404],
        'api.assist.preps.destroy' => ['DELETE', "/api/assist/preps/{$b['assistPrep']->id}", [], 404],
        'api.assist.preps.documents' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/documents", ['file_ids' => ['01ARZ3NDEKTSV4RRFFQ69G5FAV']], 404],
        'api.assist.preps.documents.destroy' => ['DELETE', "/api/assist/preps/{$b['assistPrep']->id}/documents/01ARZ3NDEKTSV4RRFFQ69G5FAV", [], 404],
        'api.assist.preps.arm' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/arm", [], 404],
        // Since 1.9.0-t (Get ready): Bob's bubbles, his prep's Get ready and his saved CV are the same 404; the library lists Alice's only.
        'api.assist.preps.items.store' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/items", ['section' => 'job', 'text' => 'HIJACK'], 404],
        'api.assist.preps.items.file' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/items/file", ['section' => 'job'], fn (TestResponse $r): bool => in_array($r->status(), [404, 422], true)],
        'api.assist.preps.items.voice' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/items/voice", ['section' => 'job'], fn (TestResponse $r): bool => in_array($r->status(), [404, 422], true)],
        // Since 1.10.2: words spoken into a field of Bob's prep.
        'api.assist.preps.voice_words' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/voice-words", [], 404],
        'api.assist.preps.items.saved' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/items/saved", ['section' => 'cv', 'library_file_id' => $b['assistLibraryFile']->id], 404],
        'api.assist.preps.items.update' => ['PATCH', "/api/assist/preps/{$b['assistPrep']->id}/items/{$b['assistPrepItem']->id}", ['text' => 'HIJACK'], 404],
        'api.assist.preps.items.destroy' => ['DELETE', "/api/assist/preps/{$b['assistPrep']->id}/items/{$b['assistPrepItem']->id}", [], 404],
        'api.assist.preps.prepare' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/prepare", [], 404],
        'api.assist.preps.correct' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/correct", ['text' => 'HIJACK'], 404],
        'api.assist.preps.answers' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/answers/0", ['text' => 'HIJACK'], 404],
        'api.assist.preps.copy' => ['POST', "/api/assist/preps/{$b['assistPrep']->id}/copy", [], 404],
        'api.assist.library' => ['GET', '/api/assist/library', [], 'list'],
        'api.assist.library.store' => ['POST', '/api/assist/library', [], fn (TestResponse $r): bool => $r->status() === 422],
        'api.assist.library.destroy' => ['DELETE', "/api/assist/library/{$b['assistLibraryFile']->id}", [], 404],
        'api.assist.sessions' => ['GET', '/api/assist/sessions', [], 'list'],
        'api.assist.sessions.store' => ['POST', '/api/assist/sessions', ['platform' => 'desktop', 'prep_id' => $b['assistPrep']->id], 404],
        'api.assist.sessions.show' => ['GET', "/api/assist/sessions/{$b['assistSession']->id}", [], 404],
        'api.assist.sessions.report' => ['GET', "/api/assist/sessions/{$b['assistSession']->id}/report", [], 404],
        'api.assist.sessions.token' => ['POST', "/api/assist/sessions/{$b['assistSession']->id}/token", [], 404],
        // Since 1.10.5: a phone token for Bob's running session is refused as anyone's but Alice's own; without an id,
        // Alice has no running session of her own.
        'api.assist.companion' => ['POST', '/api/assist/companion', ['session_id' => $b['assistSession']->id],
            fn (TestResponse $r): bool => $r->status() === 403 && $r->json('code') === 'wrong_session'],
        'api.assist.sessions.turns' => ['POST', "/api/assist/sessions/{$b['assistSession']->id}/turns", ['turns' => [['client_ref' => 'x', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'HIJACK']]], 404],
        'api.assist.sessions.end' => ['POST', "/api/assist/sessions/{$b['assistSession']->id}/end", [], 404],
        'api.assist.sessions.destroy' => ['DELETE', "/api/assist/sessions/{$b['assistSession']->id}", [], 404],
        'api.assist.sessions.suggestions.action' => ['POST', "/api/assist/sessions/{$b['assistSession']->id}/suggestions/s1/action", ['action' => 'used'], 404],
        'api.assist.sessions.ask' => ['POST', "/api/assist/sessions/{$b['assistSession']->id}/ask", ['question' => 'What did they say?'], 404],
        'api.assist.sessions.live' => ['POST', "/api/assist/sessions/{$b['assistSession']->id}/live", ['type' => 'turn_final', 'turn_id' => 'x', 'channel' => 'other', 'text' => 'HIJACK'], 404],
        // Since 2.0.0-dj: only the key that asks ends; an id in the body is never read, and B's device stays signed in with its key.
        // Last of all: after it A's own device is signed out.
        'api.devices.sign-out' => ['POST', '/api/devices/sign-out', ['id' => $b['device']->id, 'device_id' => $b['device']->id],
            fn (TestResponse $r): bool => $r->status() === 204 && $b['aliceDevice']->fresh()->signed_out_at !== null
                && Device::query()->withoutGlobalScopes()->find($b['device']->id)?->signed_out_at === null],
    ];
}

/**
 * What of the other side [$body] shows, after taking out exactly the echoes a case allows (the fifth item of its row in
 * isoApiCases: answers that name the caller's own input back, as a bulk call's `skipped`).
 *
 * @param  list<string>  $echoes
 */
function isoLeaksBut(string $body, array $b, array $echoes): array
{
    return isoLeaks(str_replace($echoes, '', $body), $b);
}

function isoLeaks(string $body, array $b): array
{
    return array_values(array_filter([...ISO_SECRETS, ...isoIds($b)], fn (string $needle): bool => str_contains($body, $needle)));
}

/** @return list<RouteDefinition> */
function isoRoutes(string $prefix): array
{
    return array_values(array_filter(Route::getRoutes()->getRoutes(), fn (RouteDefinition $r): bool => str_starts_with($r->uri(), $prefix)));
}
