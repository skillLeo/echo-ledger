<?php

declare(strict_types=1);

use App\Http\Controllers\Api\Account\AccountProfileController;
use App\Http\Controllers\Api\Account\AccountSecurityController;
use App\Http\Controllers\Api\Account\AvatarController;
use App\Http\Controllers\Api\Account\RetentionController;
use App\Http\Controllers\Api\Account\SidebarController;
use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\ActivityController;
use App\Http\Controllers\Api\AiFeedbackController;
use App\Http\Controllers\Api\AppFeedbackController;
use App\Http\Controllers\Api\AskController;
use App\Http\Controllers\Api\Assist\AssistCompanionController;
use App\Http\Controllers\Api\Assist\AssistLibraryController;
use App\Http\Controllers\Api\Assist\AssistLiveController;
use App\Http\Controllers\Api\Assist\AssistPrepController;
use App\Http\Controllers\Api\Assist\AssistPrepItemController;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Http\Controllers\Api\Assist\InternalAssistController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BadgeController;
use App\Http\Controllers\Api\BinController;
use App\Http\Controllers\Api\CallRulesController;
use App\Http\Controllers\Api\CallSitesController;
use App\Http\Controllers\Api\ClientWorkspaceController;
use App\Http\Controllers\Api\ConfigController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\DeviceReportController;
use App\Http\Controllers\Api\EntitlementsController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\FilingRuleController;
use App\Http\Controllers\Api\FreemiusWebhookController;
use App\Http\Controllers\Api\HelpController;
use App\Http\Controllers\Api\ImproveController;
use App\Http\Controllers\Api\LibraryController;
use App\Http\Controllers\Api\LinkController;
use App\Http\Controllers\Api\ListController;
use App\Http\Controllers\Api\LiveTranslateTokenController;
use App\Http\Controllers\Api\MissedRecordingController;
use App\Http\Controllers\Api\OrganiseController;
use App\Http\Controllers\Api\PackController;
use App\Http\Controllers\Api\PlanChangeController;
use App\Http\Controllers\Api\ProjectMembersController;
use App\Http\Controllers\Api\PromoCodeController;
use App\Http\Controllers\Api\RecordingController;
use App\Http\Controllers\Api\RequestLinkController;
use App\Http\Controllers\Api\RequestSubmissionController;
use App\Http\Controllers\Api\SavedViewController;
use App\Http\Controllers\Api\ScreenController;
use App\Http\Controllers\Api\SearchController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\SessionController;
use App\Http\Controllers\Api\ShareBarsController;
use App\Http\Controllers\Api\ShareCheckController;
use App\Http\Controllers\Api\ShareController;
use App\Http\Controllers\Api\StorageAddonController;
use App\Http\Controllers\Api\StorageController;
use App\Http\Controllers\Api\SttRefusalController;
use App\Http\Controllers\Api\SttTokenController;
use App\Http\Controllers\Api\SttWebhookController;
use App\Http\Controllers\Api\TeammateController;
use App\Http\Controllers\Api\TranscribeLaterController;
use App\Http\Controllers\Api\TranscriptEditController;
use App\Http\Controllers\Api\TranscriptViewsController;
use App\Http\Controllers\Api\UpgradeRequestController;
use App\Http\Controllers\Api\UsageController;
use App\Http\Controllers\Api\VocabularyController;
use App\Http\Controllers\Api\WorkspaceInvitesController;
use App\Http\Middleware\EnsureCallRules;
use App\Http\Middleware\EnsureCanRecord;
use App\Http\Middleware\EnsureLiveAssist;
use App\Http\Middleware\EnsureNotSuspended;
use App\Http\Middleware\EnsurePlatformAvailable;
use App\Http\Middleware\EnsureSidebarCustom;
use App\Http\Middleware\LogLiveTokenAnswer;
use App\Http\Middleware\RecordAppVersion;
use App\Http\Middleware\RefuseUnsavedCalls;
use App\Http\Middleware\TouchDevice;
use App\Http\Middleware\VerifyAssistRelay;
use App\Services\Usage\SttGrants;
use Illuminate\Support\Facades\Route;

/*
| EchoLedger REST API v1.1 — contract: docs/API.md.
| Every route except pairing, signed audio and provider webhooks requires a device bearer token + ability.
*/

Route::post('devices/register', [DeviceController::class, 'register'])
    ->middleware('throttle:pairing')->name('api.devices.register');

// Signing in with an account (v1.5): the email and password, or the browser sign-in's one-time code and PKCE verifier.
// Since v1.5 (Phase 1C): what the sign-in screen offers (password, Google, sign-up), public like the site pages.
Route::get('auth/options', [AuthController::class, 'options'])
    ->middleware('throttle:site')->name('api.auth.options');
Route::post('auth/password', [AuthController::class, 'password'])
    ->middleware('throttle:auth-password')->name('api.auth.password');
Route::post('auth/device/token', [AuthController::class, 'deviceToken'])
    ->middleware('throttle:auth-token')->name('api.auth.device.token');
// Since v1.6 (P1): the email first, then a 6-digit code by email; a new address then makes its account.
Route::post('auth/start', [AuthController::class, 'start'])
    ->middleware('throttle:auth-start')->name('api.auth.start');
Route::post('auth/code', [AuthController::class, 'code'])
    ->middleware('throttle:auth-code')->name('api.auth.code');
Route::post('auth/code/verify', [AuthController::class, 'verifyCode'])
    ->middleware('throttle:auth-code-verify')->name('api.auth.code.verify');
Route::post('auth/sign-up', [AuthController::class, 'signUp'])
    ->middleware('throttle:auth-sign-up')->name('api.auth.sign-up');

Route::post('webhooks/stt/{provider}', SttWebhookController::class)
    ->middleware('throttle:webhooks')->name('api.webhooks.stt');
// Card payments: Freemius's signed events (FreemiusWebhookController).
Route::post('webhooks/freemius', FreemiusWebhookController::class)
    ->middleware('throttle:webhooks')->name('api.webhooks.freemius');

Route::get('recordings/{recording}/audio', [RecordingController::class, 'audio'])
    ->middleware(['signed', 'throttle:device'])->name('api.recordings.audio');

// Since 2.0.0-l: a person's profile picture, from the signed, versioned `avatar_url` the API gives where it shows them.
// The signature is checked in the controller, so an expired or wrong one answers 403 with an empty body.
Route::get('avatars/{user}/{version}', [AvatarController::class, 'show'])
    ->middleware('throttle:device')->whereNumber(['user', 'version'])->name('api.avatars.show');

// "Sign out" on the device itself: also for a suspended account, in maintenance and for an app that is too old, and it
// counts as no visit of the device.
Route::post('devices/sign-out', [DeviceController::class, 'signOut'])
    ->middleware(['auth:sanctum', 'throttle:device', 'abilities:config:read'])->name('api.devices.sign-out');

// Since v1.6 a suspended account's devices are refused on every call (403 account_suspended). Since 2.0.0-ao the app's
// X-App-Version header keeps the device's app version current before the version checks run.
Route::middleware(['auth:sanctum', EnsureNotSuspended::class, TouchDevice::class, RecordAppVersion::class, EnsurePlatformAvailable::class, RefuseUnsavedCalls::class])->group(function (): void {
    // Every authenticated route except the upload routes counts against the general per-device limit.
    Route::middleware('throttle:device')->group(function (): void {
        Route::post('devices/rotate-token', [DeviceController::class, 'rotateToken'])->name('api.devices.rotate');
        Route::post('devices/report', DeviceReportController::class)->middleware(['abilities:config:read', 'throttle:device-report'])->name('api.devices.report');
        // Missed recordings (v1.8): a call this device saw but did not record; the token decides the device and its person.
        Route::post('devices/missed-recordings', MissedRecordingController::class)->middleware(['abilities:config:read', 'throttle:missed-recording'])->name('api.devices.missed-recordings');

        Route::get('config', [ConfigController::class, 'show'])->middleware('abilities:config:read')->name('api.config');
        // Screen-share privacy (v1.8.1): a Share Check result about this device only, and the sharing-bar patterns.
        Route::post('diagnostics/share-checks', ShareCheckController::class)->middleware(['abilities:config:read', 'throttle:share-check'])->name('api.diagnostics.share-checks');
        Route::get('config/share-bars', ShareBarsController::class)->middleware('abilities:config:read')->name('api.config.share-bars');
        // CA-A6: the web calling sites the desktop's "Record?" prompt names, served as the sharing-bar patterns are.
        Route::get('config/call-sites', CallSitesController::class)->middleware('abilities:config:read')->name('api.config.call-sites');
        Route::get('account', [AccountController::class, 'show'])->middleware('abilities:config:read')->name('api.account');
        // Since 2.0.0-l (docs/API.md "Account and security from the apps"): sign-in methods, browsers, devices, events.
        Route::get('account/security', [AccountSecurityController::class, 'show'])->middleware('abilities:config:read')->name('api.account.security');
        // Interface flags (2.0.0-a): the person's "Switch back to classic".
        Route::put('account/ui', [AccountController::class, 'ui'])->middleware('abilities:config:read')->name('api.account.ui');
        // Since 2.0.0-g: the design switch, read on its own.
        Route::get('account/ui', [AccountController::class, 'showUi'])->middleware('abilities:config:read')->name('api.account.ui.show');
        // Since 2.0.0-am (STO-A, docs/API.md "Keeping recordings"): the person's "Keep recordings for" and "What to delete".
        Route::get('settings/retention', [RetentionController::class, 'show'])->middleware('abilities:config:read')->name('api.settings.retention');
        Route::get('settings/retention/preview', [RetentionController::class, 'preview'])->middleware('abilities:config:read')->name('api.settings.retention.preview');
        // Since 2.0.0-cg (docs/API.md "Customizing the sidebar"): the person's own sidebar, only while sidebar_custom is on.
        Route::get('settings/sidebar', [SidebarController::class, 'show'])->middleware(['abilities:config:read', EnsureSidebarCustom::class])->name('api.settings.sidebar');
        // Since 2.0.0-w (B5, docs/API.md "Call rules"): the person's call rules, only while the call_rules flag is on.
        Route::get('call-rules', [CallRulesController::class, 'index'])->middleware(['abilities:config:read', EnsureCallRules::class])->name('api.call-rules');
        // Entitlements (v1.6): the plan, features, limits and engines of this device's person; the apps show only this.
        Route::get('me/entitlements', [EntitlementsController::class, 'show'])->middleware('abilities:config:read')->name('api.me.entitlements');
        // Since 2.0.0-ap: what moving to another plan (higher or lower) would do, before asking for it.
        Route::get('v1/plan-change', [PlanChangeController::class, 'show'])->middleware('abilities:config:read')->name('api.v1.plan-change');
        // Since v1.8 P6.3 (docs/API.md 2.0.0-d): inviting people, for owners and admins.
        Route::get('workspace/invitations', [WorkspaceInvitesController::class, 'index'])->middleware('abilities:config:read')->name('api.workspace.invitations');
        Route::post('workspace/invitations', [WorkspaceInvitesController::class, 'store'])->middleware(['abilities:sessions:write', 'throttle:invites'])->name('api.workspace.invitations.store');
        Route::delete('workspace/invitations/{id}', [WorkspaceInvitesController::class, 'destroy'])->middleware('abilities:sessions:write')->name('api.workspace.invitations.destroy');
        Route::post('workspace/invite-links', [WorkspaceInvitesController::class, 'storeLink'])->middleware(['abilities:sessions:write', 'throttle:invites'])->name('api.workspace.invite-links.store');
        Route::delete('workspace/invite-links/{id}', [WorkspaceInvitesController::class, 'destroyLink'])->middleware('abilities:sessions:write')->name('api.workspace.invite-links.destroy');
        // Since v1.8 P6.4 (docs/API.md 2.0.0-d): help and Contact support.
        Route::get('help/guides', [HelpController::class, 'guides'])->middleware('abilities:config:read')->name('api.help.guides');
        Route::get('help/guides/{id}', [HelpController::class, 'guide'])->middleware('abilities:config:read')->name('api.help.guides.show');
        Route::get('help/whats-new', [HelpController::class, 'whatsNew'])->middleware('abilities:config:read')->name('api.help.whats-new');
        Route::post('support/messages', [HelpController::class, 'support'])->middleware('abilities:sessions:write')->name('api.support.messages');
        // PR-H08: a thumbs up or down on an AI answer, or "Report this answer"; any role, 30 a minute per person.
        Route::post('v1/ai-feedback', AiFeedbackController::class)->middleware(['abilities:sessions:write', 'throttle:ai-feedback'])->name('api.v1.ai-feedback');
        // PR-H09: Send feedback (an idea, a problem or anything else); any role, 10 an hour per person (counted in AppFeedbacks).
        Route::post('v1/feedback', AppFeedbackController::class)->middleware('abilities:sessions:write')->name('api.v1.feedback');
        // Since 2.0.0-r (BE-03): Retry all, which the devices act on; a write, 6 a minute.
        Route::post('activity/retry-all', [ActivityController::class, 'retryAll'])->middleware(['abilities:sessions:write', 'throttle:retry-all'])->name('api.activity.retry-all');
        // Upgrade requests (v1.6): the newest one of this device's person.
        Route::get('upgrade-requests/latest', [UpgradeRequestController::class, 'latest'])->middleware('abilities:config:read')->name('api.upgrade-requests.latest');
        // Payment receipts (v1.7): a receipt of the person's own request, decrypted for this answer only.
        Route::get('upgrade-requests/{id}/proofs/{proof}', [UpgradeRequestController::class, 'showProof'])->middleware('abilities:config:read')->name('api.upgrade-requests.proofs.show');
        // Promo codes (v1.6.2): one code checked for this device's person; codes are never listed.
        Route::post('promo-codes/check', [PromoCodeController::class, 'check'])->middleware(['abilities:config:read', 'throttle:promo-check'])->name('api.promo-codes.check');
        Route::get('security', [SecurityController::class, 'index'])->middleware('abilities:config:read')->name('api.security');
        Route::get('clients', [ConfigController::class, 'clients'])->middleware('abilities:library:read')->name('api.clients');
        // Since 2.0.0-m: the person's lists (labels with a colour and a place in the row).
        Route::get('lists', [ListController::class, 'index'])->middleware('abilities:config:read')->name('api.lists');

        Route::post('stt/token', SttTokenController::class)->middleware([LogLiveTokenAnswer::class, 'abilities:stt:token', 'throttle:stt-token', EnsureCanRecord::class])->name('api.stt.token');
        // Since 2.0.0-ad (ADM-01): a live session AssemblyAI refused (no credit, a bad key…), counted for the admin's alert.
        Route::post('v1/stt/refusals', SttRefusalController::class)->middleware(['abilities:stt:token', 'throttle:stt-refusals', EnsureCanRecord::class])->name('api.stt.refusals');
        Route::post('live-translate/token', LiveTranslateTokenController::class)->middleware([LogLiveTokenAnswer::class.':'.SttGrants::KIND_TRANSLATE, 'abilities:stt:token', 'throttle:stt-token', EnsureCanRecord::class])->name('api.live-translate.token');
        Route::post('usage', [UsageController::class, 'store'])->middleware(['abilities:stt:token', EnsureCanRecord::class])->name('api.usage.store');

        // Since 2.0.0-y: Mark as read / unread for many recordings, before every sessions/{id} route (which only takes a
        // recording's ULID anyway), so DELETE sessions/opened can never be read as moving a recording to the bin.
        Route::post('sessions/opened', [SessionController::class, 'openedMany'])->middleware('abilities:library:read')->name('api.sessions.opened.many');
        Route::delete('sessions/opened', [SessionController::class, 'unopenedMany'])->middleware('abilities:library:read')->name('api.sessions.unopened.many');

        Route::middleware('abilities:sessions:write')->group(function (): void {
            // Since v1.5 a viewer's device records, uploads and changes nothing (403 not_allowed): `record` on recording
            // and upload routes, `ownContent` where a person makes or changes their own recordings and projects. Taking
            // back a link stays open to everyone, as it only narrows who sees a recording.
            $own = EnsureCanRecord::class.':ownContent';
            Route::post('sessions', [SessionController::class, 'store'])->middleware(EnsureCanRecord::class)->name('api.sessions.store');
            Route::post('sessions/{id}/finish', [SessionController::class, 'finish'])->whereUlid('id')->name('api.sessions.finish');
            Route::post('sessions/{id}/recordings', [SessionController::class, 'addRecording'])->whereUlid('id')->middleware(EnsureCanRecord::class)->name('api.sessions.recordings');
            Route::post('sessions/{id}/transcripts', [SessionController::class, 'storeTranscript'])->whereUlid('id')->middleware(EnsureCanRecord::class)->name('api.sessions.transcripts');
            Route::delete('sessions/{id}', [SessionController::class, 'destroy'])->whereUlid('id')->middleware($own)->name('api.sessions.destroy');
            Route::patch('sessions/{id}', [OrganiseController::class, 'update'])->whereUlid('id')->middleware($own)->name('api.sessions.update');
            Route::post('sessions/bulk', [OrganiseController::class, 'bulk'])->middleware($own)->name('api.sessions.bulk');
            // Since 2.0.0-i: a label's colour in the workspace.
            Route::put('labels/color', [OrganiseController::class, 'labelColor'])->middleware($own)->name('api.labels.color');
            // Since 2.0.0-m: lists. A rename or delete changes every recording of the person in it, in one transaction.
            Route::post('lists', [ListController::class, 'store'])->middleware($own)->name('api.lists.store');
            Route::put('lists/order', [ListController::class, 'order'])->middleware($own)->name('api.lists.order');
            // Since 2.0.0-ce, while labels_v2 is on for the person (else 404): the default labels, and Undo of a delete.
            Route::post('lists/defaults', [ListController::class, 'defaults'])->middleware($own)->name('api.lists.defaults');
            Route::post('lists/{key}/restore', [ListController::class, 'restore'])->middleware($own)->where('key', '.+')->name('api.lists.restore');
            Route::patch('lists/{key}', [ListController::class, 'update'])->middleware($own)->where('key', '.+')->name('api.lists.update');
            Route::delete('lists/{key}', [ListController::class, 'destroy'])->middleware($own)->where('key', '.+')->name('api.lists.destroy');
            // Since 2.0.0-p: saved views (My views). Any role keeps their own: a view changes nothing of the workspace.
            Route::post('views', [SavedViewController::class, 'store'])->name('api.views.store');
            Route::put('views/order', [SavedViewController::class, 'order'])->name('api.views.order');
            Route::patch('views/{id}', [SavedViewController::class, 'update'])->name('api.views.update');
            Route::delete('views/{id}', [SavedViewController::class, 'destroy'])->name('api.views.destroy');
            Route::post('clients', [OrganiseController::class, 'storeClient'])->middleware($own)->name('api.clients.store');
            Route::patch('clients/{id}', [OrganiseController::class, 'updateClient'])->middleware($own)->name('api.clients.update');
            // Since 2.0.0-ai (UX-09): archive a project with its subprojects, and bring it back.
            Route::post('clients/{id}/archive', [OrganiseController::class, 'archiveClient'])->middleware($own)->name('api.clients.archive');
            Route::post('clients/{id}/unarchive', [OrganiseController::class, 'unarchiveClient'])->middleware($own)->name('api.clients.unarchive');
            // Projects (v1.5): deleting one sends its recordings to the Inbox and its subfolders up a level.
            Route::delete('clients/{id}', [OrganiseController::class, 'destroyClient'])->middleware($own)->name('api.clients.destroy');
            // Filing rules (v1.5): title, app and contact rules that file a recording ending without a project.
            Route::post('clients/{id}/rules', [FilingRuleController::class, 'store'])->middleware($own)->name('api.clients.rules.store');
            Route::delete('clients/{id}/rules/{rule}', [FilingRuleController::class, 'destroy'])->middleware($own)->name('api.clients.rules.destroy');
            // Client workspaces (v1.4): brief, memory, files, notes and Ask.
            Route::put('clients/{id}/brief', [ClientWorkspaceController::class, 'updateBrief'])->middleware($own)->name('api.clients.brief.update');
            Route::post('clients/{id}/brief/refresh', [ClientWorkspaceController::class, 'refreshBrief'])->middleware($own)->name('api.clients.brief.refresh');
            Route::post('clients/{id}/memory', [ClientWorkspaceController::class, 'storeMemory'])->middleware($own)->name('api.clients.memory.store');
            Route::patch('clients/{id}/memory/{item}', [ClientWorkspaceController::class, 'updateMemory'])->middleware($own)->name('api.clients.memory.update');
            Route::delete('clients/{id}/memory/{item}', [ClientWorkspaceController::class, 'destroyMemory'])->middleware($own)->name('api.clients.memory.destroy');
            Route::post('clients/{id}/files', [ClientWorkspaceController::class, 'storeFile'])->middleware($own)->name('api.clients.files.store');
            Route::delete('clients/{id}/files/{file}', [ClientWorkspaceController::class, 'destroyFile'])->middleware($own)->name('api.clients.files.destroy');
            Route::post('clients/{id}/ask', [ClientWorkspaceController::class, 'ask'])->middleware([$own, 'throttle:ask'])->name('api.clients.ask');
            // Since 2.0.0-o: Ask about one recording, and across the person's own recordings, as a project's Ask.
            Route::post('sessions/{id}/ask', [AskController::class, 'recording'])->whereUlid('id')->middleware([$own, 'throttle:ask'])->name('api.sessions.ask');
            Route::post('ask', [AskController::class, 'all'])->middleware([$own, 'throttle:ask'])->name('api.ask');
            Route::post('sessions/{id}/notes', [ClientWorkspaceController::class, 'makeNotes'])->whereUlid('id')->middleware($own)->name('api.sessions.notes.make');
            Route::post('transcripts/{id}/suggestions/{suggestion}', [TranscriptEditController::class, 'suggestion'])->middleware($own)->name('api.transcripts.suggestions');
            Route::delete('devices/{id}', [SecurityController::class, 'revokeDevice'])->name('api.devices.revoke');
            // Since v1.6 (P3): a readable name of the person's own choosing.
            Route::patch('devices/{id}', [SecurityController::class, 'renameDevice'])->name('api.devices.rename');
            // Your account (v1.5): sign out every device and console session; delete the account after 7 days.
            // Your own transcription key (v1.6, the Free plan): checked with Groq once, kept encrypted, never sent back.
            Route::put('me/transcription-key', [EntitlementsController::class, 'putKey'])->middleware('throttle:transcription-key')->name('api.me.transcription-key.put');
            Route::delete('me/transcription-key', [EntitlementsController::class, 'deleteKey'])->name('api.me.transcription-key.delete');
            // Upgrade requests (v1.6): ask for a plan, one waiting at a time.
            Route::post('upgrade-requests', [UpgradeRequestController::class, 'store'])->middleware('throttle:upgrade-request')->name('api.upgrade-requests.store');
            // Since STO-D: ask for a storage add-on, paid and decided as an upgrade request; one waiting at a time.
            Route::post('v1/storage/addon-requests', [StorageAddonController::class, 'store'])->middleware('throttle:upgrade-request')->name('api.v1.storage.addon-requests.store');
            // Payment receipts (v1.7): send a receipt, take one back, say it is paid, or cancel; 20 an hour, 60 a day per person.
            Route::middleware('throttle:upgrade-payment')->group(function (): void {
                Route::post('upgrade-requests/{id}/proofs', [UpgradeRequestController::class, 'storeProof'])->name('api.upgrade-requests.proofs.store');
                Route::delete('upgrade-requests/{id}/proofs/{proof}', [UpgradeRequestController::class, 'destroyProof'])->name('api.upgrade-requests.proofs.destroy');
                Route::post('upgrade-requests/{id}/paid', [UpgradeRequestController::class, 'paid'])->name('api.upgrade-requests.paid');
                Route::post('upgrade-requests/{id}/cancel', [UpgradeRequestController::class, 'cancel'])->name('api.upgrade-requests.cancel');
                // Since 2.0.0-ap: the owner or an admin cancels the plan change waiting to start in the workspace.
                Route::post('v1/plan-change/cancel', [PlanChangeController::class, 'cancel'])->name('api.v1.plan-change.cancel');
            });
            Route::post('account/sign-out-everywhere', [AccountController::class, 'signOutEverywhere'])->name('api.account.sign-out-everywhere');
            // Since 2.0.0-w (B5): changing the call rules, only while the call_rules flag is on; 60 a minute per person.
            Route::middleware([EnsureCallRules::class, 'throttle:call-rules'])->group(function (): void {
                Route::put('call-rules/settings', [CallRulesController::class, 'settings'])->name('api.call-rules.settings');
                // Since 2.0.0-x (CC5): before call-rules/{id}, which only takes a rule's ULID.
                Route::patch('call-rules/preferences', [CallRulesController::class, 'preferences'])->name('api.call-rules.preferences');
                Route::post('call-rules/declined', [CallRulesController::class, 'decline'])->name('api.call-rules.declined');
                Route::delete('call-rules/declined', [CallRulesController::class, 'forgetDeclined'])->name('api.call-rules.declined.forget');
                Route::post('call-rules', [CallRulesController::class, 'store'])->name('api.call-rules.store');
                Route::patch('call-rules/{id}', [CallRulesController::class, 'update'])->whereUlid('id')->name('api.call-rules.update');
                Route::delete('call-rules/{id}', [CallRulesController::class, 'destroy'])->whereUlid('id')->name('api.call-rules.destroy');
            });
            // Since 2.0.0-l (docs/API.md "Account and security from the apps"): the person's own account only.
            Route::post('account/proof-code', [AccountProfileController::class, 'proofCode'])->middleware('throttle:account-proof-code')->name('api.account.proof-code');
            Route::put('settings/retention', [RetentionController::class, 'update'])->name('api.settings.retention.update');
            // Since 2.0.0-cg: changing it, only while sidebar_custom is on; 60 a minute per person.
            Route::put('settings/sidebar', [SidebarController::class, 'update'])->middleware([EnsureSidebarCustom::class, 'throttle:sidebar'])->name('api.settings.sidebar.update');
            Route::patch('account', [AccountProfileController::class, 'update'])->middleware('throttle:account-name')->name('api.account.update');
            Route::post('account/avatar', [AvatarController::class, 'store'])->middleware('throttle:account-avatar')->name('api.account.avatar.store');
            Route::delete('account/avatar', [AvatarController::class, 'destroy'])->middleware('throttle:account-avatar')->name('api.account.avatar.destroy');
            Route::post('account/email', [AccountProfileController::class, 'email'])->middleware('throttle:account-email')->name('api.account.email');
            Route::post('account/email/confirm', [AccountProfileController::class, 'confirmEmail'])->middleware('throttle:account-email-code')->name('api.account.email.confirm');
            Route::delete('account/email', [AccountProfileController::class, 'cancelEmail'])->name('api.account.email.cancel');
            Route::put('account/password', [AccountProfileController::class, 'password'])->middleware('throttle:account-password')->name('api.account.password');
            Route::patch('account/devices/{id}', [AccountSecurityController::class, 'renameDevice'])->name('api.account.devices.rename');
            Route::delete('account/devices/{id}', [AccountSecurityController::class, 'revokeDevice'])->name('api.account.devices.revoke');
            Route::delete('account/browsers/{id}', [AccountSecurityController::class, 'revokeBrowser'])->name('api.account.browsers.revoke');
            Route::delete('account/google', [AccountSecurityController::class, 'unlinkGoogle'])->middleware('throttle:account-passkeys')->name('api.account.google.unlink');
            Route::post('account/passkeys/options', [AccountSecurityController::class, 'passkeyOptions'])->middleware('throttle:account-passkeys')->name('api.account.passkeys.options');
            Route::post('account/passkeys', [AccountSecurityController::class, 'storePasskey'])->name('api.account.passkeys.store');
            Route::patch('account/passkeys/{id}', [AccountSecurityController::class, 'renamePasskey'])->name('api.account.passkeys.rename');
            Route::delete('account/passkeys/{id}', [AccountSecurityController::class, 'removePasskey'])->middleware('throttle:account-passkeys')->name('api.account.passkeys.remove');
            Route::post('account/two-factor', [AccountSecurityController::class, 'beginTwoFactor'])->middleware('throttle:account-two-factor')->name('api.account.two-factor.begin');
            Route::post('account/two-factor/confirm', [AccountSecurityController::class, 'confirmTwoFactor'])->name('api.account.two-factor.confirm');
            Route::post('account/two-factor/recovery-codes', [AccountSecurityController::class, 'recoveryCodes'])->middleware('throttle:account-two-factor')->name('api.account.two-factor.recovery-codes');
            Route::delete('account/two-factor', [AccountSecurityController::class, 'disableTwoFactor'])->middleware('throttle:account-two-factor')->name('api.account.two-factor.disable');
            Route::delete('account', [AccountController::class, 'destroy'])->name('api.account.destroy');
            Route::post('sessions/{id}/restore', [BinController::class, 'restore'])->whereUlid('id')->middleware($own)->name('api.sessions.restore');
            Route::delete('bin/{id}', [BinController::class, 'destroy'])->middleware($own)->name('api.bin.destroy');
            // Since 2.0.0-al (STO-B): Free up space, counted first (preview) then done; the person's own recordings only.
            Route::post('v1/storage/free-up', [StorageController::class, 'freeUp'])->middleware([$own, 'throttle:60,1'])->name('api.storage.free-up');
            Route::post('sessions/{id}/audio/restore', [StorageController::class, 'restoreAudio'])->whereUlid('id')->middleware($own)->name('api.sessions.audio.restore');
            Route::post('sessions/{id}/markers', [SessionController::class, 'storeMarker'])->whereUlid('id')->middleware($own)->name('api.sessions.markers.store');
            // Since 2.0.0-j throttled like "Transcribe": on an audio-only recording it starts the first transcript.
            Route::post('sessions/{id}/retranscribe', [SessionController::class, 'retranscribe'])->whereUlid('id')->middleware([$own, 'throttle:transcribe'])->name('api.sessions.retranscribe');
            // Since 2.1 (RTX-01): Improve a transcript (one job per recording; stop it) and switch back to a version.
            Route::post('sessions/{id}/improve', [ImproveController::class, 'store'])->whereUlid('id')->middleware([$own, 'throttle:transcribe'])->name('api.sessions.improve.store');
            Route::delete('sessions/{id}/improve', [ImproveController::class, 'destroy'])->whereUlid('id')->middleware($own)->name('api.sessions.improve.destroy');
            Route::post('sessions/{id}/versions/{transcript}/use', [ImproveController::class, 'useVersion'])->whereUlid('id')->whereUlid('transcript')->middleware($own)->name('api.sessions.versions.use');
            // Since v1.8 (contract 1.8.0-e): audio only and "Transcribe later", one recording or many.
            Route::post('sessions/transcribe', [TranscribeLaterController::class, 'many'])->middleware([$own, 'throttle:transcribe'])->name('api.sessions.transcribe.many');
            Route::post('sessions/{id}/transcribe', [TranscribeLaterController::class, 'one'])->whereUlid('id')->middleware([$own, 'throttle:transcribe'])->name('api.sessions.transcribe');
            Route::delete('sessions/{id}/markers/{marker}', [SessionController::class, 'destroyMarker'])->whereUlid('id')->middleware($own)->name('api.sessions.markers.destroy');
            // Screen moments (v1.5): a screen comes off the recording's timeline (sending one is an upload route below).
            Route::delete('sessions/{id}/screens/{screen}', [ScreenController::class, 'destroy'])->whereUlid('id')->middleware($own)->name('api.sessions.screens.destroy');
            Route::put('sessions/{id}/speakers', [TranscriptEditController::class, 'speakers'])->whereUlid('id')->middleware($own)->name('api.sessions.speakers');
            Route::post('sessions/{id}/shares', [ShareController::class, 'store'])->whereUlid('id')->middleware($own)->name('api.sessions.shares.store');
            Route::delete('shares/{id}', [ShareController::class, 'destroy'])->name('api.shares.destroy');
            // Share links for a project (v1.5): its recordings behind one link.
            Route::post('clients/{id}/shares', [ShareController::class, 'storeForProject'])->middleware($own)->name('api.clients.shares.store');
            // Sending to a teammate (v1.5): a recording or project to accounts on this server; save a copy of one sent to you.
            Route::post('sessions/{id}/send', [TeammateController::class, 'sendSession'])->whereUlid('id')->middleware([$own, 'throttle:send'])->name('api.sessions.send');
            Route::post('clients/{id}/send', [TeammateController::class, 'sendProject'])->middleware([$own, 'throttle:send'])->name('api.clients.send');
            // Stop sharing stays open to everyone, like taking back a link: it only narrows who sees a recording.
            Route::delete('sent/{id}', [TeammateController::class, 'stopSharing'])->name('api.sent.destroy');
            Route::post('shared-with-me/{id}/save', [TeammateController::class, 'save'])->middleware(EnsureCanRecord::class.':saveShared')->name('api.shared.save');
            Route::delete('shared-with-me/{id}', [TeammateController::class, 'destroy'])->name('api.shared.destroy');
            // Request links (v1.5): a public page others send files through.
            Route::post('request-links', [RequestLinkController::class, 'store'])->middleware(EnsureCanRecord::class)->name('api.request-links.store');
            // Changing what a link takes is like making one: a viewer may do neither.
            Route::patch('request-links/{id}', [RequestLinkController::class, 'update'])->middleware(EnsureCanRecord::class)->name('api.request-links.update');
            Route::delete('request-links/{id}', [RequestLinkController::class, 'destroy'])->name('api.request-links.destroy');
            // Since 2.0.0-cc ("Request messages"): a submission deleted, its recordings to Trash.
            Route::delete('request-submissions/{id}', [RequestSubmissionController::class, 'destroy'])->whereUlid('id')->middleware($own)->name('api.request-submissions.destroy');
            // A part is an upload's id, or `message`.
            Route::post('request-submissions/{id}/move', [RequestSubmissionController::class, 'move'])->whereUlid('id')->middleware($own)->name('api.request-submissions.move');
            Route::delete('request-submissions/{id}/parts/{part}', [RequestSubmissionController::class, 'removePart'])->whereUlid('id')
                ->where('part', '[0-9A-Za-z]{26}|message')->middleware($own)->name('api.request-submissions.parts.destroy');
            Route::post('request-submissions/{id}/parts/{part}/restore', [RequestSubmissionController::class, 'restorePart'])->whereUlid('id')
                ->where('part', '[0-9A-Za-z]{26}|message')->middleware($own)->name('api.request-submissions.parts.restore');
            Route::post('vocabulary/keyterms', [VocabularyController::class, 'addKeyterm'])->middleware($own)->name('api.vocabulary.keyterms');
            Route::post('vocabulary/replacements', [VocabularyController::class, 'addReplacement'])->middleware($own)->name('api.vocabulary.replacements');
            Route::patch('transcripts/{id}', [TranscriptEditController::class, 'update'])->middleware($own)->name('api.transcripts.update');
            Route::post('transcripts/{id}/replace', [TranscriptEditController::class, 'replace'])->middleware($own)->name('api.transcripts.replace');
            Route::post('transcripts/{id}/views', [TranscriptViewsController::class, 'store'])->middleware($own)->name('api.transcripts.views.make');
            Route::post('transcripts/{id}/restore', [TranscriptEditController::class, 'restore'])->middleware($own)->name('api.transcripts.restore');
        });

        Route::middleware('abilities:library:read')->group(function (): void {
            Route::get('library', [LibraryController::class, 'index'])->name('api.library');
            Route::get('library/views', [OrganiseController::class, 'views'])->name('api.library.views');
            // Since 2.0.0-p: the filter panel's counts, and the person's saved views.
            Route::get('library/facets', [LibraryController::class, 'facets'])->name('api.library.facets');
            Route::get('views', [SavedViewController::class, 'index'])->name('api.views');
            Route::post('sessions/transcribe-estimate', [TranscribeLaterController::class, 'estimate'])->name('api.sessions.transcribe.estimate');
            Route::get('bin', [BinController::class, 'index'])->name('api.bin');
            Route::get('storage', [BinController::class, 'storage'])->name('api.storage');
            // Since 2.0.0-al (STO-B): the person's storage: used, total, breakdown, level and hours left.
            Route::get('v1/storage', [StorageController::class, 'show'])->name('api.v1.storage');
            // Since STO-D: the storage add-ons the person may buy, theirs, and their newest storage request.
            Route::get('v1/storage/addons', [StorageAddonController::class, 'index'])->name('api.v1.storage.addons');
            Route::get('activity', [ActivityController::class, 'index'])->name('api.activity');
            Route::post('activity/read', [ActivityController::class, 'read'])->name('api.activity.read');
            // Since 2.0.0-r (BE-04): the one number on the Activity icon.
            Route::get('badge', BadgeController::class)->name('api.badge');
            // Since 2.0.0-r (BE-02): the groups, as "3 recordings didn't finish uploading · Retry all".
            Route::get('activity/groups', [ActivityController::class, 'groups'])->name('api.activity.groups');
            Route::post('sessions/export', [OrganiseController::class, 'export'])->name('api.sessions.export');
            Route::get('search', [SearchController::class, 'index'])->middleware('throttle:search')->name('api.search');
            Route::get('sessions/{id}', [SessionController::class, 'show'])->whereUlid('id')->name('api.sessions.show');
            // Since 2.1 (RTX-01): the newest Improve of the person's own recording, and its transcript's versions.
            Route::get('sessions/{id}/improve', [ImproveController::class, 'show'])->whereUlid('id')->name('api.sessions.improve.show');
            Route::get('sessions/{id}/versions', [ImproveController::class, 'versions'])->whereUlid('id')->name('api.sessions.versions');
            Route::post('sessions/{id}/opened', [SessionController::class, 'opened'])->whereUlid('id')->name('api.sessions.opened');
            // Since 2.0.0-t (UX-22): Mark as unread, the asking person's open taken back.
            Route::delete('sessions/{id}/opened', [SessionController::class, 'unopened'])->whereUlid('id')->name('api.sessions.unopened');
            Route::get('transcripts/{id}', [LibraryController::class, 'transcript'])->name('api.transcripts.show');
            Route::get('transcripts/{id}/revisions', [TranscriptEditController::class, 'revisions'])->name('api.transcripts.revisions');
            Route::get('transcripts/{id}/export', [ExportController::class, 'show'])->name('api.transcripts.export');
            // Since 2.1 (AIX-01): a For AI export of a large recording, made on the queue.
            Route::get('ai-exports/{id}', [ExportController::class, 'aiExport'])->whereUlid('id')->name('api.ai-exports.show');
            Route::get('transcripts/{id}/views', [TranscriptViewsController::class, 'show'])->name('api.transcripts.views');
            Route::get('sessions/{id}/shares', [ShareController::class, 'index'])->whereUlid('id')->name('api.sessions.shares');
            Route::get('shares', [ShareController::class, 'all'])->name('api.shares');
            Route::get('sent', [TeammateController::class, 'sent'])->name('api.sent');
            Route::get('shared-with-me', [TeammateController::class, 'index'])->name('api.shared');
            Route::get('request-links', [RequestLinkController::class, 'index'])->name('api.request-links');
            // Since 2.0.0-cc ("Request messages"): the maker's submissions, while the flag is on for them.
            Route::get('request-submissions', [RequestSubmissionController::class, 'index'])->name('api.request-submissions');
            Route::get('request-submissions/{id}', [RequestSubmissionController::class, 'show'])->whereUlid('id')->name('api.request-submissions.show');
            Route::get('request-submissions/{id}/zip', [RequestSubmissionController::class, 'zip'])->whereUlid('id')->name('api.request-submissions.zip');
            // Links in the apps (v1.5): what a /s/, /p/ or /r/ link is for this device, to open it in place.
            Route::get('links/resolve', [LinkController::class, 'resolve'])->name('api.links.resolve');
            Route::get('vocabulary', [VocabularyController::class, 'show'])->name('api.vocabulary');
            Route::get('clients/{id}/workspace', [ClientWorkspaceController::class, 'show'])->name('api.clients.workspace');
            // Since 2.0.0-cd: a project's Overview tab (a first brief only for a token that may also write).
            Route::get('clients/{id}/overview', [ClientWorkspaceController::class, 'overview'])->name('api.clients.overview');
            Route::get('clients/{id}/bundle', [ClientWorkspaceController::class, 'bundle'])->name('api.clients.bundle');
            Route::get('clients/{id}/rules', [FilingRuleController::class, 'index'])->name('api.clients.rules');
            // Since 2.0.0-bp: who can open the project, its folders' sends and links included (ProjectMembers).
            Route::get('clients/{id}/members', ProjectMembersController::class)->name('api.clients.members');
            Route::get('sessions/{id}/notes', [ClientWorkspaceController::class, 'notes'])->whereUlid('id')->name('api.sessions.notes');
            // Screen moments (v1.5): a recording's screens in time order, and a project's Screens tab.
            Route::get('sessions/{id}/screens', [ScreenController::class, 'index'])->whereUlid('id')->name('api.sessions.screens');
            Route::get('clients/{id}/screens', [ScreenController::class, 'project'])->name('api.clients.screens');
            // Meeting pack (v1.5): the transcript with its screens, a page to print or a ZIP.
            Route::get('sessions/{id}/pack', [PackController::class, 'show'])->whereUlid('id')->name('api.sessions.pack');
            // Your account (v1.5): "Export my data", one ZIP made in the background.
            Route::post('account/export', [AccountController::class, 'export'])->name('api.account.export');
            Route::get('account/export/{id}', [AccountController::class, 'exportStatus'])->name('api.account.export.show');
        });
    });

    // Live Assist (v1.9 L1, docs/API_ASSIST.md): only for a person the live_assist flag is on for, 404 otherwise (after
    // the ability check, which answers 403 as on every other route).
    Route::middleware('throttle:device')->prefix('assist')->group(function (): void {
        Route::middleware(['abilities:library:read', EnsureLiveAssist::class])->group(function (): void {
            Route::get('preps', [AssistPrepController::class, 'index'])->name('api.assist.preps');
            Route::get('preps/{id}', [AssistPrepController::class, 'show'])->name('api.assist.preps.show');
            Route::get('library', [AssistLibraryController::class, 'index'])->name('api.assist.library');
            Route::get('sessions', [AssistSessionController::class, 'index'])->name('api.assist.sessions');
            Route::get('sessions/{id}', [AssistSessionController::class, 'show'])->name('api.assist.sessions.show');
            Route::get('sessions/{id}/report', [AssistSessionController::class, 'report'])->name('api.assist.sessions.report');
        });
        Route::middleware(['abilities:sessions:write', EnsureLiveAssist::class])->group(function (): void {
            Route::post('preps', [AssistPrepController::class, 'store'])->name('api.assist.preps.store');
            Route::patch('preps/{id}', [AssistPrepController::class, 'update'])->name('api.assist.preps.update');
            Route::delete('preps/{id}', [AssistPrepController::class, 'destroy'])->name('api.assist.preps.destroy');
            Route::post('preps/{id}/documents', [AssistPrepController::class, 'attach'])->name('api.assist.preps.documents');
            Route::delete('preps/{id}/documents/{fileId}', [AssistPrepController::class, 'detach'])->name('api.assist.preps.documents.destroy');
            Route::post('preps/{id}/arm', [AssistPrepController::class, 'arm'])->name('api.assist.preps.arm');
            // Get ready (1.9.0-t, V23-14): bubbles, preparing, corrections, own answers, copies, and My documents.
            Route::post('preps/{id}/items', [AssistPrepItemController::class, 'store'])->name('api.assist.preps.items.store');
            Route::post('preps/{id}/items/file', [AssistPrepItemController::class, 'file'])->middleware('throttle:assist-prep-upload')->name('api.assist.preps.items.file');
            Route::post('preps/{id}/items/voice', [AssistPrepItemController::class, 'voice'])->middleware('throttle:assist-prep-upload')->name('api.assist.preps.items.voice');
            // Since 1.10.2: words spoken into a field, given back and never added (docs/API_ASSIST.md "Get ready").
            Route::post('preps/{id}/voice-words', [AssistPrepItemController::class, 'voiceWords'])->middleware('throttle:assist-prep-upload')->name('api.assist.preps.voice_words');
            Route::post('preps/{id}/items/saved', [AssistPrepItemController::class, 'saved'])->name('api.assist.preps.items.saved');
            Route::patch('preps/{id}/items/{item}', [AssistPrepItemController::class, 'update'])->name('api.assist.preps.items.update');
            Route::delete('preps/{id}/items/{item}', [AssistPrepItemController::class, 'destroy'])->name('api.assist.preps.items.destroy');
            Route::post('preps/{id}/prepare', [AssistPrepItemController::class, 'prepare'])->middleware('throttle:assist-prep-build')->name('api.assist.preps.prepare');
            Route::post('preps/{id}/correct', [AssistPrepItemController::class, 'correct'])->middleware('throttle:assist-prep-build')->name('api.assist.preps.correct');
            Route::post('preps/{id}/answers/{index}', [AssistPrepItemController::class, 'answer'])->name('api.assist.preps.answers');
            Route::post('preps/{id}/copy', [AssistPrepItemController::class, 'copy'])->name('api.assist.preps.copy');
            Route::post('library', [AssistLibraryController::class, 'store'])->middleware('throttle:assist-prep-upload')->name('api.assist.library.store');
            Route::delete('library/{id}', [AssistLibraryController::class, 'destroy'])->name('api.assist.library.destroy');
            Route::post('sessions/{id}/turns', [AssistSessionController::class, 'turns'])->name('api.assist.sessions.turns');
            Route::post('sessions/{id}/end', [AssistSessionController::class, 'end'])->name('api.assist.sessions.end');
            // HTTP mode (1.9.0-q): one app message in, its answer streamed back as server-sent events.
            Route::post('sessions/{id}/live', [AssistLiveController::class, 'live'])->name('api.assist.sessions.live');
            Route::delete('sessions/{id}', [AssistSessionController::class, 'destroy'])->name('api.assist.sessions.destroy');
            Route::post('sessions/{id}/suggestions/{suggestionId}/action', [AssistSessionController::class, 'action'])->name('api.assist.sessions.suggestions.action');
            // Ask over the session (L7): a model call billed to the session's allowance, so the Ask limit too.
            Route::post('sessions/{id}/ask', [AssistSessionController::class, 'ask'])->middleware('throttle:ask')->name('api.assist.sessions.ask');
        });
        Route::middleware(['abilities:stt:token', EnsureLiveAssist::class])->group(function (): void {
            Route::post('sessions', [AssistSessionController::class, 'store'])->name('api.assist.sessions.store');
            Route::post('sessions/{id}/token', [AssistSessionController::class, 'token'])->name('api.assist.sessions.token');
            // Show on my phone (1.10.5, V23-33): the person's phone follows their running session read-only.
            Route::post('companion', [AssistCompanionController::class, 'store'])->middleware('throttle:assist-companion')->name('api.assist.companion');
        });
    });

    // Screen moments (v1.5): pictures sent during a meeting count against the upload limit, not the general one.
    Route::post('sessions/{id}/screens', [ScreenController::class, 'store'])->whereUlid('id')
        ->middleware(['abilities:sessions:write', 'throttle:uploads', EnsureCanRecord::class])->name('api.sessions.screens.store');

    // Upload routes have their own, larger limit (a stricter limiter in front would make it unreachable).
    Route::middleware(['abilities:recordings:upload', 'throttle:uploads'])->group(function (): void {
        Route::get('recordings/{id}', [RecordingController::class, 'show'])->name('api.recordings.show');
        Route::post('recordings/{id}/chunks', [RecordingController::class, 'chunk'])->middleware(EnsureCanRecord::class)->name('api.recordings.chunks');
        Route::post('recordings/{id}/complete', [RecordingController::class, 'complete'])->middleware(EnsureCanRecord::class)->name('api.recordings.complete');
    });
});

// Live Assist's internal API (relay → server, docs/API_ASSIST.md "Internal"): HMAC-signed by the relay, never a device
// token. The limit comes first, so a flood of bad signatures is turned away before any HMAC is worked out.
Route::middleware(['throttle:assist-relay', VerifyAssistRelay::class])->prefix('internal/assist')->group(function (): void {
    Route::get('providers', [InternalAssistController::class, 'providers'])->name('api.internal.assist.providers');
    Route::post('usage', [InternalAssistController::class, 'usage'])->name('api.internal.assist.usage');
    Route::post('suggestions', [InternalAssistController::class, 'suggestions'])->name('api.internal.assist.suggestions');
    Route::post('facts', [InternalAssistController::class, 'facts'])->name('api.internal.assist.facts');
    Route::post('summary', [InternalAssistController::class, 'summary'])->name('api.internal.assist.summary');
    // Since V23-15: seconds lost to our own failures, which the month's time leaves out.
    Route::post('uncharged', [InternalAssistController::class, 'uncharged'])->name('api.internal.assist.uncharged');
    // The AI company takes no request of our account (AiRest), as the relay heard it.
    Route::post('refused', [InternalAssistController::class, 'refused'])->name('api.internal.assist.refused');
});
