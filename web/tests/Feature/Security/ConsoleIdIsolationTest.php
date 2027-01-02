<?php

declare(strict_types=1);

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SourceDevice;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Enums\UploadStatus;
use App\Filament\Auth\EditProfile;
use App\Filament\Pages\Activity;
use App\Filament\Pages\Help;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\RecentlyDeleted;
use App\Filament\Pages\Storage\GetMoreStorage;
use App\Filament\Pages\Upgrade\SendReceipt;
use App\Filament\Pages\Upload;
use App\Filament\Pages\WorkspaceSettings;
use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Resources\Clients\Pages\ListClients;
use App\Filament\Resources\Clients\Pages\ViewClient;
use App\Filament\Resources\Devices\Pages\ListDevices;
use App\Jobs\TranscribeFinalJob;
use App\Livewire\ActivityBell;
use App\Livewire\Madad\OwnRules;
use App\Livewire\Shell\Sidebar;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\CallRule;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFile;
use App\Models\ClientMemoryItem;
use App\Models\ClientRule;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\FilingRule;
use App\Models\Passkey;
use App\Models\Recording;
use App\Models\SentItem;
use App\Models\Transcript;
use App\Models\UpgradeRequest;
use App\Models\UpgradeRequestProof;
use App\Models\User;
use App\Models\WorkspaceInvitation;
use App\Models\WorkspaceInviteLink;
use App\Services\Accounts\WebProof;
use App\Services\ActivityFeed;
use App\Services\Entitlements\UpgradeRequests;
use App\Services\InterfaceFlags;
use App\Services\Library\SavedViews;
use Filament\Facades\Filament;
use Illuminate\Contracts\Routing\UrlRoutable;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Livewire\Component;
use Livewire\Livewire;
use Symfony\Component\Finder\Finder;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
| The console's own Livewire methods and action arguments that name a record by its id: a browser can call any public
| method with any value, so each one must find the record in the person's own workspace and among their own items, as
| the routes do. Person A calls each with person B's ids, in two worlds: B in another workspace, and B a member of A's
| own team (A owns it). Nothing of B's may change or show. A reflection check keeps the list complete: a new public
| method that takes an id fails this file until it has a case here.
*/

beforeEach(fn () => Fx::fakeRecordingsDisk());
afterEach(fn () => Fx::cleanupDisks());

require_once dirname(__DIR__).'/Workspaces/Support/isolation_cases.php';

/** Public methods of our console components that take an id, with the case below that calls them with B's ids. */
const SEC_CONSOLE_ID_METHODS = [
    EditProfile::class.'::revokeDevice' => 'account',
    EditProfile::class.'::removeDevice' => 'account',
    EditProfile::class.'::removePasskey' => 'account',
    EditProfile::class.'::signOutBrowser' => 'account',
    EditProfile::class.'::setCallRuleAction' => 'account',
    EditProfile::class.'::removeCallRule' => 'account',
    EditProfile::class.'::sidebarMove' => 'the name of an item of the person\'s own sidebar (a fixed list), nobody\'s record',
    EditProfile::class.'::sidebarShow' => 'the name of an item of the person\'s own sidebar (a fixed list), nobody\'s record',
    EditProfile::class.'::disconnectApp' => 'tests/Feature/Connector/ConnectedAppsTest.php: disconnects one app only, and only the person\'s own',
    Activity::class.'::markRead' => 'activity',
    Help::class.'::open' => 'a guide of the server-wide help catalogue (Guides::find), nobody\'s data',
    GetMoreStorage::class.'::choose' => 'a storage pack of the server-wide catalogue, only one of packs() is taken',
    Activity::class.'::open' => 'activity',
    Activity::class.'::objectAction' => 'activity',
    AssistPrepPage::class.'::useSavedCv' => 'prep',
    RecentlyDeleted::class.'::keepRestoredForever' => 'trash',
    RecentlyDeleted::class.'::objectAction' => 'trash',
    SendReceipt::class.'::removeProof' => 'receipt',
    WorkspaceSettings::class.'::resendInvitation' => 'team',
    WorkspaceSettings::class.'::revokeInvitation' => 'team',
    WorkspaceSettings::class.'::revokeLink' => 'team',
    ListCaptureSessions::class.'::dropRecordings' => 'library',
    ListCaptureSessions::class.'::menuAction' => 'library',
    ListCaptureSessions::class.'::retryViews' => 'library',
    ListCaptureSessions::class.'::selectRecording' => 'library',
    ListCaptureSessions::class.'::togglePin' => 'library',
    ListCaptureSessions::class.'::transcribeAgain' => 'library',
    ListCaptureSessions::class.'::wayStopped' => 'library',
    ListCaptureSessions::class.'::whatsAppLink' => 'library',
    ListCaptureSessions::class.'::undoDelete' => 'a server-made random token of the person\'s own delete (Cache, 30 minutes), never an id',
    ViewCaptureSession::class.'::stopSharing' => 'recording',
    ViewCaptureSession::class.'::pickEngine' => 'recording',
    ViewCaptureSession::class.'::useEngineRun' => 'recording',
    ViewCaptureSession::class.'::useTranscriptVersion' => 'recording',
    ViewCaptureSession::class.'::whatsAppLink' => 'recording',
    ViewClient::class.'::dropRecordings' => 'project',
    ViewClient::class.'::removeMemory' => 'project',
    ViewClient::class.'::togglePinMemory' => 'project',
    ViewClient::class.'::removeRule' => 'project',
    ViewClient::class.'::retryViews' => 'project',
    ViewClient::class.'::saveLook' => 'a colour\'s name of a fixed list (Looks::COLOR_TOKENS), for the project the page shows',
    ViewClient::class.'::stopSharing' => 'project',
    ViewClient::class.'::togglePin' => 'project',
    ViewClient::class.'::transcribeAgain' => 'project',
    Upload::class.'::wayStopped' => 'library',
    ListClients::class.'::objectAction' => 'projects',
    Sidebar::class.'::dropRecordings' => 'sidebar',
    Sidebar::class.'::moveView' => 'sidebar',
    Sidebar::class.'::orderViews' => 'sidebar',
    Sidebar::class.'::objectAction' => 'sidebar',
    ActivityBell::class.'::getNotification' => 'bell',
    ListDevices::class.'::signInAgainForm' => 'devices',
    OwnRules::class.'::mount' => 'own rules',
];

/** A parameter named like one of these takes a record's id (or a list of them). */
const SEC_ID_PARAMETER = '/^(id|ids|[a-z]+Ids?|token)$/';

/** A parameter takes a record when it is named like an id, or typed as a model Livewire looks up from the browser's value. */
function secTakesRecord(ReflectionParameter $parameter): bool
{
    if (preg_match(SEC_ID_PARAMETER, $parameter->getName()) === 1) {
        return true;
    }
    $type = $parameter->getType();
    $types = $type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType ? $type->getTypes() : [$type];
    foreach ($types as $one) {
        if ($one instanceof ReflectionNamedType && ! $one->isBuiltin() && (is_a($one->getName(), Model::class, true) || is_a($one->getName(), UrlRoutable::class, true))) {
            return true;
        }
    }

    return false;
}

/**
 * isoWorld() and what the console pages need on top: A's own project, prep and upgrade request to open the pages on,
 * B's project memory, filing rule, file, notice, browser session, signed-out device, earlier version of a transcript and
 * a sent item of B's, and what A calls the same methods with: a signed-out device, a call rule and an earlier version of
 * A's own. A has just proved who they are, so no call stops at "Confirm it's you".
 *
 * @return array<string, mixed>
 */
function secConsoleWorld(bool $sameWorkspace): array
{
    $b = isoWorld($sameWorkspace);
    $alice = $b['alice'];
    $aliceWs = (int) $alice->current_workspace_id;
    $bobWs = (int) $b['session']->workspace_id;

    $b['aliceSession'] = unscoped(fn () => CaptureSession::query()->where('user_id', $alice->id)->firstOrFail());
    $b['aliceClient'] = unscoped(fn () => Client::query()->create(['workspace_id' => $aliceWs, 'user_id' => $alice->id, 'name' => 'Alice project', 'color' => '#8B5CF6']));
    $b['alicePrep'] = unscoped(fn () => AssistPrep::query()->create(['workspace_id' => $aliceWs, 'user_id' => $alice->id, 'meeting_type' => 'interview', 'title' => 'Alice prep',
        'hint_level' => 'full', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']));
    $b['aliceUpgrade'] = $sameWorkspace ? null : app(UpgradeRequests::class)->create($alice, $aliceWs, 'pro', null);

    $b['bobMemory'] = unscoped(fn () => ClientMemoryItem::query()->create(['workspace_id' => $bobWs, 'client_id' => $b['client']->id, 'kind' => 'decision',
        'text' => 'BOBSECRETNOTE memory', 'happened_on' => now()->toDateString(), 'source_type' => 'user']));
    $b['bobFilingRule'] = unscoped(fn () => FilingRule::query()->create(['workspace_id' => $bobWs, 'user_id' => $b['bob']->id, 'client_id' => $b['client']->id,
        'kind' => 'title', 'value' => 'bobsecretlabel', 'match_value' => 'bobsecretlabel']));
    $b['bobFile'] = unscoped(fn () => ClientFile::query()->create(['workspace_id' => $bobWs, 'user_id' => $b['bob']->id, 'client_id' => $b['client']->id,
        'name' => 'BOB-SECRET-TITLE scope.txt', 'mime' => 'text/plain', 'size_bytes' => 10, 'path' => 'client-files/bob.elr', 'status' => 'ready', 'text' => 'BOBSECRETNOTE file']));
    $b['bobSent'] = unscoped(fn () => SentItem::query()->create(['workspace_id' => $bobWs, 'from_user_id' => $b['bob']->id, 'to_user_id' => $alice->id, 'kind' => 'session',
        'capture_session_id' => $b['session']->id, 'title' => 'BOB-SECRET-TITLE sent to A', 'sent_at' => now()]));
    $b['bobViewId'] = (string) $b['bobView']['id'];
    $b['bobOldDevice'] = Fx::device($b['bob'], ['name' => 'BOB-SECRET-DEVICE old', 'signed_out_at' => now()->subDay(), 'signed_out_by' => 'self']);
    $b['bobEarlier'] = Fx::transcript($b['session'], 'BOBSECRETTRANSCRIPT earlier', TranscriptKind::Previous);

    $b['aliceOldDevice'] = Fx::device($alice, ['name' => 'Alice old phone', 'signed_out_at' => now()->subDay(), 'signed_out_by' => 'self']);
    $b['aliceRule'] = CallRule::query()->create(['user_id' => $alice->id, 'kind' => 'source', 'match_key' => 'zoom', 'source_app' => 'zoom', 'action' => 'ask']);
    Fx::transcript($b['aliceSession'], 'Alice said this');
    $b['aliceEarlier'] = Fx::transcript($b['aliceSession'], 'Alice said this earlier', TranscriptKind::Previous);
    // The redesigned Projects on for everyone: the cards of All projects have their menu only there.
    foreach ([...InterfaceFlags::UI_V2, InterfaceFlags::PROJECTS_V2] as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }

    app(ActivityFeed::class)->post($b['bob'], 'transcript_ready', 'BOB-SECRET-TITLE is ready', 'BOBSECRETNOTE', $b['session'], 'heroicon-o-check-circle');
    $b['bobNotice'] = (string) $b['bob']->notifications()->latest()->value('id');

    config(['session.driver' => 'database']);
    if (! Schema::hasTable('sessions')) {
        Schema::create('sessions', function ($table): void {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }
    $b['bobBrowser'] = 'bob-browser-'.bin2hex(random_bytes(8));
    DB::table('sessions')->insert(['id' => $b['bobBrowser'], 'user_id' => $b['bob']->id, 'ip_address' => '192.0.2.7', 'user_agent' => 'BOB-SECRET-DEVICE browser',
        'payload' => '', 'last_activity' => now()->timestamp]);

    test()->actingAs($alice, 'web');
    Filament::setCurrentPanel('app');
    WebProof::remember();

    return $b;
}

/**
 * A recording of [$person]'s that could not be transcribed and could be tried again, and an upload of theirs from a browser
 * that is not finished.
 *
 * @return array{failed: CaptureSession, upload: CaptureSession, part: Recording}
 */
function secOnTheWay(User $person, int $workspaceId, string $title): array
{
    return unscoped(function () use ($person, $workspaceId, $title): array {
        $failed = Fx::session($person, null, ['workspace_id' => $workspaceId, 'title' => $title.' failed', 'status' => SessionStatus::Failed]);
        Fx::readyRecording($failed, $title.' audio');
        $failed->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'language' => 'en', 'status' => TranscriptStatus::Failed, 'error_code' => 'provider_timeout']);
        $upload = Fx::session($person, null, ['workspace_id' => $workspaceId, 'title' => $title.' upload', 'file_name' => $title.'.ogg', 'origin' => CaptureSession::ORIGIN_IMPORTED,
            'source_device' => SourceDevice::Web, 'status' => SessionStatus::Uploading]);
        $part = new Recording;
        $part->forceFill(['capture_session_id' => $upload->id, 'role' => RecordingRole::Primary, 'mime' => 'audio/ogg', 'channels' => 1, 'declared_size_bytes' => 1000, 'sha256' => hash('sha256', $title),
            'chunk_size_bytes' => 100, 'total_chunks' => 10, 'received_chunks' => [0, 1], 'upload_status' => UploadStatus::Uploading])->save();

        return ['failed' => $failed, 'upload' => $upload, 'part' => $part];
    });
}

/** The uploads the pages of [$person] said stopped (OnTheWay::stopped), by their recordings. */
function secSaidStopped(User $person, int $workspaceId): array
{
    return array_keys((array) Cache::get('on-the-way-stopped:'.$workspaceId.':'.$person->id, []));
}

/**
 * Calls [$method] on a fresh copy of [$component]; a refusal (403/404 or a thrown not-found) is as good as nothing done.
 *
 * @param  array<string, mixed>  $params
 * @param  list<mixed>  $arguments
 * @return string the page's HTML after the call and what the method returned to the browser ('' when it refused)
 */
function secCall(string $component, array $params, string $method, array $arguments): string
{
    try {
        // After a refusal the page keeps its last render (A's own); its HTML is checked for B's words all the same.
        $page = Livewire::test($component, $params)->call($method, ...$arguments);
        $returns = array_map(fn (mixed $r): mixed => $r instanceof Arrayable ? $r->toArray() : $r, $page->effects['returns'] ?? []);

        return $page->html().json_encode($returns, JSON_PARTIAL_OUTPUT_ON_ERROR);
    } catch (HttpException|ModelNotFoundException) {
        return '';
    }
}

/**
 * Mounts and runs a console action with [$arguments] as a browser could send them.
 *
 * @param  array<string, mixed>  $params
 * @param  array<string, mixed>  $arguments
 * @param  array<string, mixed>  $data
 */
function secRunAction(string $component, array $params, string $action, array $arguments, array $data = []): string
{
    try {
        $page = Livewire::test($component, $params)->mountAction($action, $arguments);
        if ($data !== []) {
            $page->fillForm($data);
        }

        return (string) $page->callMountedAction()->html();
    } catch (HttpException|ModelNotFoundException) {
        return '';
    }
}

/** What must still hold for B after A's calls; each failed line names what changed. */
function secBobUntouched(array $b): array
{
    return unscoped(function () use ($b): array {
        $checks = [
            'device signed out' => Device::query()->find($b['device']->id)?->signed_out_at === null,
            'pairing code for a device' => DevicePairingCode::query()->whereIn('bound_device_id', [$b['device']->id, $b['bobOldDevice']->id])->doesntExist(),
            'call rule' => CallRule::query()->find($b['bobRule']->id)?->action === 'dont_record',
            'passkey' => Passkey::query()->find($b['bobPasskey']->id) !== null,
            'browser session' => DB::table('sessions')->where('id', $b['bobBrowser'])->exists(),
            'notice read' => $b['bob']->notifications()->whereKey($b['bobNotice'])->value('read_at') === null,
            'binned recording restored' => CaptureSession::onlyTrashed()->whereKey($b['binned']->id)->exists(),
            'binned recording kept' => ! (bool) CaptureSession::withTrashed()->whereKey($b['binned']->id)->value('keep_forever'),
            'receipt' => UpgradeRequestProof::query()->find($b['proof']->id) !== null,
            'invitation' => WorkspaceInvitation::query()->find($b['bobInvitation']->id) !== null,
            'invite link' => WorkspaceInviteLink::query()->find($b['bobLink']->id)?->revoked_at === null,
            'recording pinned' => ! (bool) CaptureSession::query()->find($b['session']->id)?->pinned,
            'recording moved' => CaptureSession::query()->find($b['session']->id)?->client_id === $b['client']->id,
            'recording title' => CaptureSession::query()->find($b['session']->id)?->title === 'BOB-SECRET-TITLE',
            'transcript' => str_contains((string) $b['transcript']->fresh()?->text, 'BOBSECRETTRANSCRIPT') && $b['transcript']->fresh()?->kind === TranscriptKind::Final,
            'earlier version' => $b['bobEarlier']->fresh()?->kind === TranscriptKind::Previous,
            'project' => Client::query()->find($b['client']->id)?->name === 'BOB-SECRET-CLIENT',
            'project pinned' => ! (bool) Client::query()->find($b['client']->id)?->pinned,
            'project archived' => Client::query()->find($b['client']->id)?->archived_at === null,
            'memory' => ClientMemoryItem::query()->find($b['bobMemory']->id) !== null,
            'memory pinned' => ! (bool) ClientMemoryItem::query()->find($b['bobMemory']->id)?->pinned,
            'filing rule' => FilingRule::query()->find($b['bobFilingRule']->id) !== null,
            'project file' => ClientFile::query()->find($b['bobFile']->id) !== null,
            'own rules' => ClientRule::query()->where('client_id', $b['client']->id)->get()->map(fn (ClientRule $r): bool => str_contains($r->text, 'MARKRULEBOB'))->all() === [true],
            'sent item' => SentItem::query()->find($b['sent']->id)?->revoked_at === null,
            'sent to A' => SentItem::query()->find($b['bobSent']->id)?->revoked_at === null,
            'prep item' => AssistPrepItem::query()->find($b['assistPrepItem']->id)?->text === 'BOB-SECRET-JOB',
            'saved view' => collect(app(SavedViews::class)->index((int) $b['session']->workspace_id, $b['bob']->id))->firstWhere('id', $b['bobViewId'])['name'] === 'BOB-SECRET-TITLE view',
        ];

        return array_keys(array_filter($checks, fn (bool $ok): bool => ! $ok));
    });
}

it('has a case for every public console method that takes an id', function () {
    $found = [];
    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        $class = 'App\\'.str_replace(['/', '.php'], ['\\', ''], $file->getRelativePathname());
        if (! class_exists($class) || ! is_subclass_of($class, Component::class) || str_contains($class, '\\Admin\\')) {
            continue; // the staff panel sees every workspace by design; AdminAccessTest keeps it to staff
        }
        foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if ($method->isStatic() || ! str_starts_with((string) $method->getFileName(), app_path().DIRECTORY_SEPARATOR)) {
                continue; // Filament's and Livewire's own methods resolve records through the page's scoped query
            }
            foreach ($method->getParameters() as $parameter) {
                if (secTakesRecord($parameter)) {
                    $found[] = $class.'::'.$method->getName();

                    break;
                }
            }
        }
    }

    expect(array_values(array_diff(array_unique($found), array_keys(SEC_CONSOLE_ID_METHODS))))->toBe([])
        ->and(array_values(array_diff(array_keys(SEC_CONSOLE_ID_METHODS), $found)))->toBe([]);
});

it('never lets a person change or see another person\'s items through a console method or action argument', function (bool $sameWorkspace) {
    $b = secConsoleWorld($sameWorkspace);
    $s = $b['session']->id;
    $mine = ['record' => $b['aliceSession']->id];
    $myProject = ['record' => $b['aliceClient']->id];
    $html = [];

    // Settings › Devices, Security: B's device, passkey and browser.
    foreach (['revokeDevice' => $b['device']->id, 'removeDevice' => $b['device']->id, 'removePasskey' => $b['bobPasskey']->id, 'signOutBrowser' => $b['bobBrowser']] as $method => $id) {
        $html["account {$method}"] = secCall(EditProfile::class, ['subpage' => $method === 'removePasskey' || $method === 'signOutBrowser' ? 'security' : 'devices'], $method, [$id]);
    }
    $html['account removePasskey action'] = secRunAction(EditProfile::class, ['subpage' => 'security'], 'removePasskey', ['passkey' => $b['bobPasskey']->id]);
    $html['account signOutBrowser action'] = secRunAction(EditProfile::class, ['subpage' => 'security'], 'signOutBrowser', ['browser' => $b['bobBrowser']]);

    // Settings › Calls: B's rule about a person B calls.
    $html['account setCallRuleAction'] = secCall(EditProfile::class, ['subpage' => 'calls'], 'setCallRuleAction', [(string) $b['bobRule']->id, 'always_audio']);
    $html['account removeCallRule'] = secCall(EditProfile::class, ['subpage' => 'calls'], 'removeCallRule', [(string) $b['bobRule']->id]);

    // Devices: a sign-in code for B's signed-out device (and B's signed-in one). An owner's list shows the whole team's
    // devices by design, so in A's own team only what the call adds to the page or returns counts.
    $listed = $sameWorkspace ? isoLeaks(Livewire::test(ListDevices::class)->html(), $b) : [];
    foreach (['signed out' => $b['bobOldDevice']->id, 'signed in' => $b['device']->id] as $which => $id) {
        $html["devices signInAgainForm {$which}"] = secCall(ListDevices::class, [], 'signInAgainForm', [$id]);
    }

    // The bell and Activity: B's notice.
    $html['bell getNotification'] = secCall(ActivityBell::class, [], 'getNotification', [$b['bobNotice']]);
    $html['activity markRead'] = secCall(Activity::class, [], 'markRead', [$b['bobNotice']]);
    $html['activity open'] = secCall(Activity::class, [], 'open', [$b['bobNotice']]);
    $html['activity objectAction'] = secCall(Activity::class, [], 'objectAction', ['activity', 'activity.markRead', $b['bobNotice'], null]);

    // Get ready: B's saved CV into A's prep, and B's bubble edited or removed from A's prep page.
    $prep = ['prep' => $b['alicePrep']->id];
    $html['prep useSavedCv'] = secCall(AssistPrepPage::class, $prep, 'useSavedCv', [$b['assistLibraryFile']->id]);
    $html['prep editItem'] = secRunAction(AssistPrepPage::class, $prep, 'editItem', ['item' => $b['assistPrepItem']->id], ['text' => 'Alice wrote this']);
    $html['prep deleteItem'] = secRunAction(AssistPrepPage::class, $prep, 'deleteItem', ['item' => $b['assistPrepItem']->id]);

    // Recently deleted: B's binned recording.
    $html['trash keepRestoredForever'] = secCall(RecentlyDeleted::class, [], 'keepRestoredForever', [$b['binned']->id]);
    $html['trash restore'] = secCall(RecentlyDeleted::class, [], 'objectAction', ['trashItem', 'trash.restore', $b['binned']->id, null]);

    // Send receipt: B's receipt on A's own request.
    if ($b['aliceUpgrade'] instanceof UpgradeRequest) {
        $html['receipt removeProof'] = secCall(SendReceipt::class, ['request' => $b['aliceUpgrade']->id], 'removeProof', [$b['proof']->id]);
    }

    // Team: B's team's invitation and link from A's team page.
    foreach (['resendInvitation' => $b['bobInvitation']->id, 'revokeInvitation' => $b['bobInvitation']->id, 'revokeLink' => $b['bobLink']->id] as $method => $id) {
        $html["team {$method}"] = secCall(WorkspaceSettings::class, [], $method, [$id]);
    }

    // Library: B's recording through every menu, pin, drawer and WhatsApp path; A's recording into B's project.
    $html['library dropRecordings'] = secCall(ListCaptureSessions::class, [], 'dropRecordings', ['pinned', [$s]]);
    $html['library dropRecordings project'] = secCall(ListCaptureSessions::class, [], 'dropRecordings', ['project:'.$b['client']->id, [$b['aliceSession']->id]]);
    foreach (['recording.pin', 'recording.important', 'recording.unread', 'file.rename', 'file.copyLink', 'file.shareWithPeople', 'recording.moveToTrash'] as $action) {
        $html["library menuAction {$action}"] = secCall(ListCaptureSessions::class, [], 'menuAction', [$action, [$s], null, false]);
    }
    $html['library menuAction labels'] = secCall(ListCaptureSessions::class, [], 'menuAction', ['recording.labels', [$s], 'alice-label', false]);
    $html['library menuAction moveToProject'] = secCall(ListCaptureSessions::class, [], 'menuAction', ['recording.moveToProject', [$b['aliceSession']->id], (string) $b['client']->id, false]);
    $html['library retryViews'] = secCall(ListCaptureSessions::class, [], 'retryViews', [$s]);
    $html['library selectRecording'] = secCall(ListCaptureSessions::class, [], 'selectRecording', [$s]);
    $html['library togglePin'] = secCall(ListCaptureSessions::class, [], 'togglePin', [$s]);

    // B's recording that could be tried again, and B's upload, said to have stopped by a page of A's.
    $theirsNow = secOnTheWay($b['bob'], (int) $b['session']->workspace_id, 'BOB-SECRET-TITLE');
    Queue::fake();
    $html['library transcribeAgain'] = secCall(ListCaptureSessions::class, [], 'transcribeAgain', [(string) $theirsNow['failed']->id]);
    $html['project transcribeAgain'] = secCall(ViewClient::class, $myProject, 'transcribeAgain', [(string) $theirsNow['failed']->id]);
    $html['library wayStopped'] = secCall(ListCaptureSessions::class, [], 'wayStopped', [[(string) $theirsNow['upload']->id]]);
    $html['upload wayStopped'] = secCall(Upload::class, [], 'wayStopped', [[(string) $theirsNow['upload']->id]]);
    Queue::assertNothingPushed();
    expect(unscoped(fn () => $theirsNow['failed']->finalTranscript()->first()?->status))->toBe(TranscriptStatus::Failed)
        ->and(secSaidStopped($b['bob'], (int) $b['session']->workspace_id))->toBe([])
        ->and(secSaidStopped($b['alice'], (int) $b['alice']->current_workspace_id))->toBe([]);
    $html['library whatsAppLink'] = secCall(ListCaptureSessions::class, [], 'whatsAppLink', [$s, null]);

    // A's own recording page, with B's ids.
    $html['recording stopSharing'] = secCall(ViewCaptureSession::class, $mine, 'stopSharing', [$b['sent']->id]);
    $html['recording pickEngine'] = secCall(ViewCaptureSession::class, $mine, 'pickEngine', [$b['transcript']->id]);
    $html['recording useEngineRun'] = secCall(ViewCaptureSession::class, $mine, 'useEngineRun', [$b['transcript']->id]);
    $html['recording useTranscriptVersion'] = secCall(ViewCaptureSession::class, $mine, 'useTranscriptVersion', [$b['bobEarlier']->id]);
    $html['recording whatsAppLink'] = secCall(ViewCaptureSession::class, $mine, 'whatsAppLink', [$s, null]);

    // A's own project page, with B's ids.
    $html['project dropRecordings'] = secCall(ViewClient::class, $myProject, 'dropRecordings', ['pinned', [$s]]);
    $html['project removeMemory'] = secCall(ViewClient::class, $myProject, 'removeMemory', [$b['bobMemory']->id]);
    $html['project togglePinMemory'] = secCall(ViewClient::class, $myProject, 'togglePinMemory', [$b['bobMemory']->id]);
    $html['project removeRule'] = secCall(ViewClient::class, $myProject, 'removeRule', [$b['bobFilingRule']->id]);
    $html['project stopSharing'] = secCall(ViewClient::class, $myProject, 'stopSharing', [$b['sent']->id]);
    $html['project togglePin'] = secCall(ViewClient::class, $myProject, 'togglePin', [$s]);
    $html['project retryViews'] = secCall(ViewClient::class, $myProject, 'retryViews', [$s]);
    $html['project removeFile action'] = secRunAction(ViewClient::class, $myProject, 'removeFile', ['file' => $b['bobFile']->id]);

    // The person's own rules in a file of People & projects: B's file, on a door that is open for A.
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    $theirs = Livewire::test(OwnRules::class, ['projectId' => (string) $b['client']->id])->assertStatus(404);
    $html['own rules mount'] = (string) $theirs->html();
    $html['own rules add'] = secCall(OwnRules::class, ['projectId' => (string) $b['client']->id], 'add', ['Never below 100 dollars', 'at_least', 'price']);

    // All projects: B's project through each pick of a card's menu.
    foreach (ListClients::OBJECT_ACTIONS['project'] as $action) {
        $html["projects {$action}"] = secCall(ListClients::class, [], 'objectAction', ['project', $action, (string) $b['client']->id, null]);
    }

    // The sidebar: B's project, view and label, through the menu and straight through the actions' arguments.
    foreach (['project.pin', 'project.archive', 'project.rename', 'project.delete'] as $action) {
        $html["sidebar project {$action}"] = secCall(Sidebar::class, [], 'objectAction', ['project', $action, (string) $b['client']->id, null]);
    }
    foreach (['file.rename', 'view.duplicate', 'view.moveUp', 'view.moveDown', 'view.delete'] as $action) {
        $html["sidebar view {$action}"] = secCall(Sidebar::class, [], 'objectAction', ['view', $action, $b['bobViewId'], null]);
    }
    $html['sidebar moveView'] = secCall(Sidebar::class, [], 'moveView', [$b['bobViewId'], 1]);
    $html['sidebar orderViews'] = secCall(Sidebar::class, [], 'orderViews', [[$b['bobViewId']]]);
    $html['sidebar dropRecordings'] = secCall(Sidebar::class, [], 'dropRecordings', ['pinned', [$s]]);
    $html['sidebar renameProject'] = secRunAction(Sidebar::class, [], 'renameProject', ['id' => (string) $b['client']->id], ['name' => 'Alice renamed it']);
    $html['sidebar deleteProject'] = secRunAction(Sidebar::class, [], 'deleteProject', ['id' => (string) $b['client']->id]);
    $html['sidebar renameView'] = secRunAction(Sidebar::class, [], 'renameView', ['id' => $b['bobViewId']], ['name' => 'Alice renamed it']);
    $html['sidebar deleteView'] = secRunAction(Sidebar::class, [], 'deleteView', ['id' => $b['bobViewId']]);
    $html['sidebar renameLabel'] = secRunAction(Sidebar::class, [], 'renameLabel', ['key' => 'bobsecretlabel'], ['name' => 'alice-renamed']);
    $html['sidebar deleteLabel'] = secRunAction(Sidebar::class, [], 'deleteLabel', ['key' => 'bobsecretlabel']);

    $leaks = [];
    foreach ($html as $case => $page) {
        $found = array_diff(isoLeaks($page, $b), str_starts_with($case, 'devices ') ? $listed : []);
        if ($found !== []) {
            $leaks[] = $case.': '.implode(', ', $found);
        }
    }

    expect(secBobUntouched($b))->toBe([])
        ->and($leaks)->toBe([])
        // Refused before a code is made, not only without words of B's: neither a page nor an answer comes back.
        ->and(array_diff([$html['devices signInAgainForm signed out'], $html['devices signInAgainForm signed in']], ['', '[]']))->toBe([])
        ->and(unscoped(fn () => CaptureSession::query()->find($b['aliceSession']->id)?->client_id))->toBeNull()
        ->and(unscoped(fn () => AssistPrepItem::query()->where('assist_prep_id', $b['alicePrep']->id)->where('text', 'like', '%BOB-SECRET%')->exists()))->toBeFalse()
        ->and(unscoped(fn () => DB::table('session_labels')->where('capture_session_id', $b['session']->id)->pluck('label')->all()))->toBe(['bobsecretlabel']);
})->with([
    'B in another workspace' => [false],
    'B a member of A\'s own team' => [true],
]);

it('does what the same calls ask for with the person\'s own ids, so that the cases above reach what they test', function () {
    $b = secConsoleWorld(false);
    $s = $b['aliceSession'];

    $code = secCall(ListDevices::class, [], 'signInAgainForm', [$b['aliceOldDevice']->id]);
    secCall(EditProfile::class, ['subpage' => 'calls'], 'setCallRuleAction', [(string) $b['aliceRule']->id, 'always_audio']);
    $rule = $b['aliceRule']->fresh()?->action;
    secCall(EditProfile::class, ['subpage' => 'calls'], 'removeCallRule', [(string) $b['aliceRule']->id]);
    secCall(ViewCaptureSession::class, ['record' => $s->id], 'useTranscriptVersion', [$b['aliceEarlier']->id]);
    secCall(ViewClient::class, ['record' => $b['aliceClient']->id], 'togglePin', [$s->id]);
    secCall(ListClients::class, [], 'objectAction', ['project', 'project.pin', (string) $b['aliceClient']->id, null]);
    $own = secOnTheWay($b['alice'], (int) $b['alice']->current_workspace_id, 'Alice');
    Queue::fake();
    secCall(ListCaptureSessions::class, [], 'transcribeAgain', [(string) $own['failed']->id]);
    secCall(ListCaptureSessions::class, [], 'wayStopped', [[(string) $own['upload']->id]]);
    Queue::assertPushed(TranscribeFinalJob::class);
    expect(secSaidStopped($b['alice'], (int) $b['alice']->current_workspace_id))->toBe([(string) $own['part']->id]);
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    secCall(OwnRules::class, ['projectId' => (string) $b['aliceClient']->id], 'add', ['Never below 100 dollars', 'at_least', 'price']);

    expect($code)->toContain('"pairing"')
        ->and(unscoped(fn () => DevicePairingCode::query()->where('bound_device_id', $b['aliceOldDevice']->id)->count()))->toBe(1)
        ->and($rule)->toBe('always_audio')
        ->and($b['aliceRule']->fresh())->toBeNull()
        ->and(unscoped(fn () => Transcript::query()->find($b['aliceEarlier']->id)?->kind))->toBe(TranscriptKind::Final)
        ->and((bool) unscoped(fn () => CaptureSession::query()->find($s->id)?->pinned))->toBeTrue()
        ->and((bool) unscoped(fn () => Client::query()->find($b['aliceClient']->id)?->pinned))->toBeTrue()
        ->and(unscoped(fn () => ClientRule::query()->where('client_id', $b['aliceClient']->id)->count()))->toBe(1);
});
