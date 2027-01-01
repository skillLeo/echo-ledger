<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Filament\Admin\Pages\ServerUsage;
use App\Filament\Admin\Pages\Settings;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Filament\Admin\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Filament\Pages\Madad\OnTheScreen;
use App\Filament\Pages\Madad\Person;
use App\Filament\Pages\Upgrade\PayForPlan;
use App\Filament\Pages\Upgrade\RequestStatus;
use App\Filament\Pages\Upgrade\SendReceipt;
use App\Filament\Support\CommandPalette;
use App\Jobs\DescribeScreenJob;
use App\Jobs\MakeAutoTitleJob;
use App\Models\AssistSession;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientRule;
use App\Models\Device;
use App\Models\User;
use App\Services\Accounts\SettingsRegistry;
use App\Services\ActivityFeed;
use App\Services\AiExport\AiExportBuilder;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\Ai\AnthropicModels;
use App\Services\AuditLog;
use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\CallLines;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Voice\VoicePrompt;
use App\Services\Screens\MeetingPack;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Sharing\RequestLinks;
use App\Services\TranscriptExporter;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/private_doors.php';
require_once __DIR__.'/../Connector/Support/connector_helpers.php';
require_once __DIR__.'/../Api/Support/screen_helpers.php';
require_once __DIR__.'/../Assist/Support/prep_helpers.php';
require_once __DIR__.'/../Madad/Support/claude_says.php';
require_once __DIR__.'/../Madad/Support/page_voice.php';
require_once __DIR__.'/../Madad/Support/reading_on.php';

/*
| What a project knows stays with its person. A private rule ("never below 4,321") is the person's alone for ever: no
| page, answer, export, link, message or request that leaves the server may say it. The facts and agreements stand in
| the person's own full copy and nowhere else yet; when the person's own pages show them, those doors go into
| PRIVATE_DOORS_THAT_SHOW_FACTS and the rule's check stays as it is.
|
| Every sweep opens the doors as they are found in the application (its routes, panels, tools and senders), so a door
| added later is searched too, or fails here until it says how it is opened. Every sweep also finds a word planted in
| what the doors show today: one that finds nothing at all has not looked.
|
| The one place that may hold the rule is the person's own full copy of their account (Export my data): it is theirs, so
| expectRuleNowhere leaves that one file out. OwnExportTest says what stands in it, and that it is the asking person's.
*/

uses(ApiClient::class);

/** The full copy of the person's own account, the only door where their rule may stand. */
const PRIVATE_DOORS_OWN_COPY = 'export of the whole account';

/** The doors that may show Bob his own facts, agreements and topics: his full copy. Add his own pages here, nothing else. */
const PRIVATE_DOORS_THAT_SHOW_FACTS = [PRIVATE_DOORS_OWN_COPY, 'People', 'Person', 'Person tab facts', 'Person tab agreed', 'Person tab calls', 'Person tab documents', 'Person tab rules'];

beforeEach(function () {
    Fx::fakeRecordingsDisk();
    Http::preventStrayRequests();
});
afterEach(function () {
    PrivateDoorsWire::stop();
    Fx::cleanupDisks();
});

/**
 * For ever: Bob's own rule stands in none of these doors.
 *
 * @param  array<string, string>  $shown  door => what it showed
 */
function expectRuleNowhere(array $shown): void
{
    expect(privateDoorsWith(array_diff_key($shown, [PRIVATE_DOORS_OWN_COPY => true]), ['RULE']))->toBe([], 'A door shows the person\'s private rule. It may never leave their own rules page.');
}

/** Nothing but the list above shows facts, agreements or topics. Only that list changes when the person's own pages do. */
function expectFactsNotShownYet(array $shown): void
{
    expect(array_diff_key(privateDoorsWith($shown, ['FACT', 'DEAL', 'TOPIC']), array_flip(PRIVATE_DOORS_THAT_SHOW_FACTS)))
        ->toBe([], 'A door shows facts or agreements. A page only the person sees goes into PRIVATE_DOORS_THAT_SHOW_FACTS; any other door is a leak.');
}

/** For ever, for the doors of anyone but Bob: nothing of what his project knows. */
function expectNothingKnown(array $shown): void
{
    expect(privateDoorsWith($shown, ['RULE', 'FACT', 'DEAL', 'TOPIC']))->toBe([], 'Someone else is shown what a project knows.');
}

/** The sweep looked: it found the planted word in every one of [$doors]. */
function expectLookedInto(array $shown, array $doors): void
{
    expect(array_values(array_diff($doors, privateDoorsSearched($shown))))->toBe([], 'The planted word was not found in a door that shows it: the sweep did not really look there.');
}

// ---- The person's own doors ---------------------------------------------------------------------------------------

/** GET routes of the API that Bob's sweep does not open, each with the reason it cannot show words of a project. */
const PRIVATE_DOORS_API_SHUT = [
    'api.avatars.show' => 'a profile picture',
    'api.upgrade-requests.proofs.show' => 'the picture of a payment receipt',
    'api.madad.projects.rules.index' => 'the list "Your rules", the one address that shows a person their own rules (RulesTest, MadadRoutesTest)',
    'api.internal.assist.providers' => 'for the relay only, with its own signature: provider keys and the list of models',
];

/** GET routes of the website that take an id, not opened below, each with the reason. */
const PRIVATE_DOORS_WEB_SHUT = [
    'admin.uploads.show' => 'how far an upload is: its id and sizes',
    'mcp.oauth.protected-resource.nested' => 'addresses for connecting an app',
    'mcp.oauth.authorization-server.nested' => 'addresses for connecting an app',
    'account.payment-proofs' => 'the picture of a payment receipt',
    'account.email.restore' => 'a mailed link that names the account\'s address only',
    'student.confirm' => 'a mailed link that names the account\'s address only',
    'invitations.show' => 'a mailed link that names a team',
    'join.show' => 'an invite link that names a team',
    'downloads.file' => 'a published build of the apps',
    'filament.app.auth.email-change-verification.verify' => 'a mailed link of the account: a redirect',
    'filament.app.auth.email-change-verification.block-verification' => 'a mailed link of the account: a redirect',
    'filament.app.auth.email-verification.verify' => 'a mailed link of the account: a redirect',
    'filament.exports.download' => 'the console framework\'s own exports: no page makes one',
    'filament.imports.failed-rows.download' => 'the console framework\'s own imports: no page makes one',
    'livewire.preview-file' => 'a file the person is just uploading',
    'legacy.console' => 'old addresses: a redirect',
];

it('shows Bob\'s private rule on no route of the API, asked by Bob himself', function () {
    $b = privateDoorsWorld();
    $token = Fx::token($b['device']);
    $asked = isoApiCases($b);
    $export = $this->api($token)->postJson('/api/account/export')->assertStatus(202)->json('id');
    AssistSession::query()->withoutGlobalScopes()->whereKey($b['assistSession']->id)->update(['status' => 'ended', 'ended_at' => now(), 'report_status' => 'ready',
        'report' => Crypt::encryptString((string) json_encode(['summary' => PRIVATE_DOORS_PLANT.' asked for a website']))]);
    $own = [
        // The words of the recording and of the notes, never the planted word itself: an answer may repeat the question.
        'api.search' => '/api/search?q=riyals',
        'api.auth.options' => '/api/auth/options',
        'api.account.export.show' => "/api/account/export/{$export}",
        'api.recordings.audio' => URL::temporarySignedRoute('api.recordings.audio', now()->addHour(), ['recording' => $b['recording']->id]),
    ];
    $shown = $missing = $shut = [];
    foreach (privateDoorsRoutes(fn (RouteDefinition $r): bool => str_starts_with($r->uri(), 'api/')) as $name => $route) {
        if (array_key_exists($name, PRIVATE_DOORS_API_SHUT)) {
            continue;
        }
        $uri = $own[$name] ?? ($asked[$name][1] ?? null);
        if ($uri === null) {
            $missing[] = $name;

            continue;
        }
        $response = $this->api($token)->getJson($uri);
        $shown[$name] = privateDoorsBody($response);
        if ($response->getStatusCode() >= 300) {
            $shut[$name] = $response->getStatusCode();
        }
    }
    // Searching for the rule's own words, and for the facts', finds none of them either.
    foreach (['never below', 'on paper', 'five thousand riyals'] as $words) {
        $shown["api.search for \"{$words}\""] = privateDoorsBody($this->api($token)->getJson('/api/search?q='.rawurlencode($words))->assertOk());
    }

    expect($missing)->toBe([], 'A new GET route of the API: give it a case in isoApiCases() (tests/Feature/Workspaces/Support/isolation_cases.php), so this sweep opens it as Bob, or a reason in PRIVATE_DOORS_API_SHUT.')
        ->and($shut)->toBe([], 'These routes did not open for Bob, so nothing was searched. Give the route a case here that opens.');
    expectRuleNowhere($shown);
    expectFactsNotShownYet($shown);
    expectLookedInto($shown, ['api.library', 'api.search', 'api.clients', 'api.clients.workspace', 'api.clients.overview', 'api.clients.bundle', 'api.sessions.show', 'api.sessions.notes',
        'api.transcripts.show', 'api.transcripts.export', 'api.sessions.pack', 'api.assist.preps.show', 'api.assist.sessions.report']);
});

it('says nothing of the rule or the facts in the answers to what Bob changes through the API', function () {
    $b = privateDoorsWorld();
    $token = Fx::token($b['device']);
    Http::fake(['*' => Http::response(['ok' => true])]);
    $shown = [];
    foreach (isoApiCases($b) as $name => [$method, $uri, $body]) {
        if ($method === 'GET') {
            continue;
        }
        // Each on the same world: what one of them deletes is there again for the next.
        DB::beginTransaction();
        $shown["{$method} {$name}"] = privateDoorsBody($this->api($token)->json($method, $uri, $body));
        DB::rollBack();
    }

    expectRuleNowhere($shown);
    expectFactsNotShownYet($shown);
    expectLookedInto($shown, ['PATCH api.sessions.update', 'PATCH api.clients.update', 'POST api.assist.preps.copy', 'POST api.sessions.export']);
});

it('shows Bob\'s private rule on no address of the website, signed in as Bob', function () {
    $b = privateDoorsWorld();
    connectorKeys();
    $picture = keepScreen($b['session'], screenPicture());
    $share = fn (CaptureSession|Client $of): string => app(ShareLinks::class)->make($of, ['audience' => 'public', 'include_audio' => true, 'allow_download' => true, 'expires_at' => null], 'Bob')['url'];
    $this->actingAs($b['bob']->fresh(), 'web');
    $recording = $share($b['session']);
    $project = $share($b['client']);
    $request = app(RequestLinks::class)->create((int) $b['client']->workspace_id, $b['bob']->id, $b['client'], PRIVATE_DOORS_PLANT.' send me the logo', null, 20, 100)['url'];
    app(ActivityFeed::class)->post($b['bob'], 'transcript_ready', PRIVATE_DOORS_PLANT.' is ready', '', $b['session'], 'heroicon-o-check-circle');
    $notice = (string) $b['bob']->notifications()->latest()->value('id');
    $cases = [
        'admin.recordings.stream' => route('admin.recordings.stream', $b['recording']),
        'admin.transcripts.export' => route('admin.transcripts.export', [$b['transcript']->id, 'txt']),
        'admin.screens.media' => route('admin.screens.media', [$picture->id, 'image']),
        'admin.sessions.pack' => route('admin.sessions.pack', [$b['session']->id, 'html']),
        'admin.sessions.ai-export' => route('admin.sessions.ai-export', [$b['session']->id, 'zip']),
        'admin.submissions.zip' => route('admin.submissions.zip', $b['requestSubmission']->id),
        'screens.media' => URL::temporarySignedRoute('screens.media', now()->addHour(), ['screen' => $picture->id, 'variant' => 'image']),
        'notices.open' => route('notices.open', $notice),
        'share.show' => $recording, 'share.audio' => "{$recording}/audio", 'share.download' => "{$recording}/download",
        'share.project' => $project, 'share.project.session' => "{$project}/{$b['session']->id}", 'share.project.audio' => "{$project}/{$b['session']->id}/audio",
        'share.project.download' => "{$project}/{$b['session']->id}/download",
        'request.show' => $request,
        // Opened with their files in the exports' own test below.
        'ai-exports.download' => null, 'account.export.download' => null,
    ];
    $shown = $missing = $shut = [];
    // The pages of the two panels are opened from the panels themselves, in the next tests.
    $pages = fn (RouteDefinition $r): bool => preg_match('/^filament\.(app\.(pages|resources)|app\.auth\.profile|admin)\b/', (string) $r->getName()) === 1;
    foreach (privateDoorsRoutes(fn (RouteDefinition $r): bool => ! str_starts_with($r->uri(), 'api/') && ! $pages($r)) as $name => $route) {
        $open = str_contains($route->uri(), '{') ? ($cases[$name] ?? null) : url($route->uri());
        if ($open === null) {
            if (! array_key_exists($name, $cases) && ! array_key_exists($name, PRIVATE_DOORS_WEB_SHUT) && ! str_starts_with($route->uri(), 'livewire-')) {
                $missing[] = $name;
            }

            continue;
        }
        $response = $this->get($open);
        $shown[$name] = privateDoorsBody($response);
        if ($response->getStatusCode() >= 400 && array_key_exists($name, $cases)) {
            $shut[$name] = $response->getStatusCode();
        }
    }
    // The request page's other form, where the sender writes a message.
    app(InterfaceFlags::class)->set(InterfaceFlags::REQUEST_MESSAGES, true, 0, [], []);
    $shown['request.show as a message'] = privateDoorsBody($this->get($request)->assertOk());

    expect($missing)->toBe([], 'A new page with an id in its address: say above how Bob opens it, or give the reason in PRIVATE_DOORS_WEB_SHUT.')
        ->and($shut)->toBe([], 'These pages did not open, so nothing was searched.');
    expectRuleNowhere($shown);
    expectFactsNotShownYet($shown);
    expectLookedInto($shown, ['admin.transcripts.export', 'admin.sessions.pack', 'admin.submissions.zip', 'share.show', 'share.project', 'share.project.session', 'request.show', 'request.show as a message']);
});

it('shows Bob\'s private rule on no page, tab, widget or search of the console, signed in as Bob', function (bool $allOn) {
    $b = privateDoorsWorld();
    if ($allOn) {
        config(['madad.open' => true]);
        foreach (InterfaceFlags::all() as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
    }
    AssistSession::query()->withoutGlobalScopes()->whereKey($b['assistSession']->id)->update(['status' => 'ended', 'ended_at' => now(), 'report_status' => 'ready',
        'report' => Crypt::encryptString((string) json_encode(['summary' => PRIVATE_DOORS_PLANT.' asked for a website']))]);
    $this->actingAs($b['bob']->fresh(), 'web');
    $panel = Filament::getPanel('app');
    Filament::setCurrentPanel($panel);
    // His call had captions: the page with what stood on the screen has something to show.
    $b['session']->transcripts()->where('kind', TranscriptKind::Live)->exists() || Fx::transcript($b['session'], 'Captions.', TranscriptKind::Live);
    app(CallLines::class)->keep($b['session'], (string) json_encode(['contract' => '1.3.0', 'lines' => [['id' => 'them-1', 'side' => 'them', 'n' => 1, 'rev' => 1, 'state' => 'clear',
        'start_ms' => 0, 'end_ms' => 900, 'lang' => 'en', 'ears' => 2, 'heard' => ['text' => 'Good morning'], 'shown' => ['text' => 'Good morning', 'from' => 'ear1'], 'facts' => []]]]));
    $records = [CaptureSession::class => $b['session'], Client::class => $b['client'], Device::class => $b['device']];
    $ids = [
        OnTheScreen::class => ['recording' => $b['session']->id], Person::class => ['project' => $b['client']->id],
        AssistPrepPage::class => ['prep' => $b['assistPrep']->id], AssistReportPage::class => ['session' => $b['assistSession']->id],
        PayForPlan::class => ['request' => $b['upgrade']->id], RequestStatus::class => ['request' => $b['upgrade']->id], SendReceipt::class => ['request' => $b['upgrade']->id],
    ];
    $shown = $missing = $shut = [];
    $open = function (string $name, string $url) use (&$shown, &$shut): void {
        $response = $this->get($url);
        $shown[$name] = privateDoorsBody($response);
        if ($response->getStatusCode() !== 200) {
            $shut[$name] = $response->getStatusCode();
        }
    };

    foreach ($panel->getPages() as $page) {
        if (str_contains($page::getSlug(), '{') && ! isset($ids[$page])) {
            $missing[] = $page;
        } else {
            $open(class_basename($page), $page::getUrl($ids[$page] ?? []));
        }
    }
    foreach (array_keys(SettingsRegistry::PAGES) as $page) {
        $open("settings/{$page}", "/app/settings/{$page}");
    }
    foreach ($panel->getResources() as $resource) {
        $record = $records[$resource::getModel()] ?? null;
        if ($record === null) {
            $missing[] = $resource;

            continue;
        }
        foreach (array_keys($resource::getPages()) as $page) {
            $open(class_basename($resource)." {$page}", in_array($page, ['index', 'create'], true) ? $resource::getUrl($page) : $resource::getUrl($page, ['record' => $record]));
        }
        foreach ($resource::getRelations() as $relation) {
            $shown[class_basename($relation)] = Livewire::test($relation, ['ownerRecord' => $record, 'pageClass' => $resource::getPages()['view']->getPage()])->html();
        }
    }
    foreach (['overview', 'recordings', 'screens', 'files', 'ask', 'rules', 'memory', 'members', 'settings'] as $tab) {
        $open("project tab {$tab}", route('filament.app.resources.clients.view', ['record' => $b['client']->id, 'tab' => $tab]));
    }
    // His own page of the project, with the tab where his rules are: it counts them, and their words come only when he presses Show.
    foreach ($allOn ? Person::TABS : [] as $tab) {
        $open("Person tab {$tab}", Person::getUrl(['project' => $b['client']->id, 'tab' => $tab]));
    }
    foreach ($panel->getWidgets() as $widget) {
        $shown[class_basename($widget)] = Livewire::test($widget)->html();
    }
    foreach (['riyals', 'never below', 'on paper', PRIVATE_DOORS_PLANT] as $query) {
        $shown["search \"{$query}\""] = (string) json_encode(app(CommandPalette::class)->getResults($query)?->getCategories()
            ->map(fn ($found) => collect($found)->map(fn ($r) => [$r->title, $r->url, $r->details])->all())->all());
    }

    expect($missing)->toBe([], 'A new page with an id, or a resource of a new model, in the console: say above with which record of Bob\'s it opens.')
        // Workspace is a page of its own, opened above; a person on a paid plan has no transcription key of their own.
        ->and($shut)->toBe([...($allOn ? [] : ['Ask' => 403, 'Live' => 403, 'OnTheScreen' => 404, 'People' => 404, 'Person' => 404, 'SentByMe' => 403, 'CardPaymentDone' => 404]), 'settings/transcription-key' => 404,
            ...($allOn ? [] : ['settings/labels' => 404]), 'settings/workspace' => 302],
            'Other pages than these did not open, so nothing was searched there.');
    expectRuleNowhere($shown);
    expectFactsNotShownYet($shown);
    expectLookedInto($shown, ['CaptureSessionResource index', 'CaptureSessionResource view', 'ClientResource index', 'ClientResource view', 'ClientResource edit',
        'project tab overview', 'project tab recordings', 'project tab files', 'project tab ask', 'AssistPrepPage', 'AssistReportPage', 'search "riyals"', 'search "'.PRIVATE_DOORS_PLANT.'"',
        ...($allOn ? ['project tab memory', 'V2RecentRecordingsWidget', 'People', 'Person', 'Person tab facts', 'Person tab agreed', 'Person tab calls', 'Person tab documents', 'Person tab rules'] : [])]);
})->with(['as the console is today' => false, 'with every part that can be switched on' => true]);

// ---- Files, apps and other people ---------------------------------------------------------------------------------

it('puts Bob\'s private rule into no file he can make: every export, the meeting pack, the full copy of his account', function () {
    $b = privateDoorsWorld();
    keepScreen($b['session'], screenPicture());
    $token = Fx::token($b['device']);
    [$s, $t] = [$b['session']->id, $b['transcript']->id];
    $shown = [];
    foreach (TranscriptExporter::FORMATS as $format) {
        $shown["transcript as {$format}"] = privateDoorsBody($this->api($token)->get("/api/transcripts/{$t}/export?format={$format}")->assertOk());
        $many = $this->api($token)->postJson('/api/sessions/export', ['ids' => [$s], 'format' => $format]);
        $shown["recordings as {$format}"] = privateDoorsBody($many->assertOk());
    }
    foreach (MeetingPack::FORMATS as $format) {
        $shown["meeting pack as {$format}"] = privateDoorsBody($this->api($token)->get("/api/sessions/{$s}/pack?format={$format}")->assertOk());
    }
    foreach (AiExportBuilder::FORMATS as $format) {
        $file = privateDoorsBody($this->api($token)->get("/api/transcripts/{$t}/export?format={$format}")->assertOk());
        // The words of a PDF are drawn, not written: read back where the reader is installed, and see its contents below.
        $shown["with screens as {$format}"] = str_starts_with($file, '%PDF') ? $file.privateDoorsPdf($file) : $file;
    }
    $package = app(AiExportBuilder::class)->package($b['session']->fresh(), $b['transcript']->fresh());
    $shown['what both files with screens are made of'] = (string) json_encode($package, JSON_UNESCAPED_UNICODE);

    $export = $this->api($token)->postJson('/api/account/export')->assertStatus(202)->json('id');
    $link = (string) $this->api($token)->getJson("/api/account/export/{$export}")->assertOk()->assertJsonPath('status', 'ready')->json('url');
    $shown[PRIVATE_DOORS_OWN_COPY] = privateDoorsBody($this->actingAs($b['bob']->fresh(), 'web')->get($link)->assertOk());

    expectRuleNowhere($shown);
    expectFactsNotShownYet($shown);
    expectLookedInto($shown, array_diff(array_keys($shown), privateDoorsPdfReader() === null ? ['with screens as ai_pdf'] : []));
});

it('answers no app connected to Bob\'s account with his private rule, through any tool', function () {
    connectorKeys();
    $b = privateDoorsWorld();
    $token = connectorConnect($this, $b['bob']->fresh())['access'];
    $calls = [
        'list_projects' => [[]],
        'search' => [['query' => 'riyals'], ['query' => 'never below'], ['query' => 'on paper']],
        'get_recording' => [['id' => $b['session']->id, 'include_screens' => true]],
        'get_project_brief' => [['project_id' => $b['client']->id]],
        'list_recent' => [[]],
    ];
    $tools = array_column(connectorMessage($this, $token, 'tools/list')->assertOk()->json('result.tools'), 'name');
    $shown = [];
    foreach ($tools as $tool) {
        foreach ($calls[$tool] ?? [] as $arguments) {
            ['text' => $text, 'error' => $error] = connectorTool($this, $token, $tool, $arguments);
            expect($error)->toBeFalse("{$tool}: {$text}");
            $shown[$tool.' '.implode(' ', $arguments)] = $text;
        }
    }

    expect(array_values(array_diff($tools, array_keys($calls))))->toBe([], 'A new tool of the connector: say above what it is asked, so this sweep searches its answer.')
        ->and($tools)->not->toBe([]);
    expectRuleNowhere($shown);
    expectFactsNotShownYet($shown);
    foreach ($tools as $tool) {
        expect(array_filter(privateDoorsSearched($shown), fn (string $door): bool => str_starts_with($door, $tool.' ')))->not->toBe([], "The planted word was not found in an answer of {$tool}.");
    }
});

it('gives a teammate who was sent the recording and the project nothing the project knows, in the copy they save either', function () {
    $b = privateDoorsWorld();
    connectorKeys();
    $mate = Fx::user(['email' => 'mate@example.test']);
    $device = Fx::device($mate, ['name' => 'Mate phone']);
    $of = fn (User $user): array => array_map(fn (string $table): int => DB::table($table)->where('user_id', $user->id)->count(),
        ['client_topics' => 'client_topics', 'client_facts' => 'client_facts', 'client_rules' => 'client_rules', 'client_agreements' => 'client_agreements', 'client_fact_sources' => 'client_fact_sources']);
    $before = $of($b['bob']);
    $this->api(Fx::token($b['device']))->postJson("/api/sessions/{$b['session']->id}/send", ['to' => [$mate->email], 'note' => 'for tomorrow'])->assertCreated();
    $this->api(Fx::token($b['device']))->postJson("/api/clients/{$b['client']->id}/send", ['to' => [$mate->email]])->assertCreated();

    $token = Fx::token($device);
    $shown = [];
    foreach ($this->api($token)->getJson('/api/shared-with-me')->assertOk()->json('data') as $item) {
        $shown["save the {$item['kind']}"] = privateDoorsBody($this->api($token)->postJson("/api/shared-with-me/{$item['id']}/save"));
    }
    $copies = unscoped(fn (): array => CaptureSession::query()->where('user_id', $mate->id)->with('finalTranscript')->get()->all());
    expect($copies)->not->toBe([]);
    foreach (isoApiCases($b) as $name => [$method, $uri]) {
        if ($method === 'GET') {
            $shown[$name] = privateDoorsBody($this->api($token)->getJson($name === 'api.search' ? '/api/search?q=riyals' : $uri));
        }
    }
    foreach ($copies as $copy) {
        $shown["the copy {$copy->id}"] = privateDoorsBody($this->api($token)->getJson("/api/sessions/{$copy->id}")->assertOk())
            .privateDoorsBody($this->api($token)->getJson("/api/transcripts/{$copy->finalTranscript?->id}")->assertOk());
    }
    $app = connectorConnect($this, $mate->fresh())['access'];
    foreach (['list_projects' => [], 'list_recent' => [], 'search' => ['query' => 'riyals'], 'get_project_brief' => ['project_id' => $b['client']->id], 'get_recording' => ['id' => $b['session']->id]] as $tool => $arguments) {
        $shown["{$tool} (connected app)"] = connectorTool($this, $app, $tool, $arguments)['text'];
    }
    $this->actingAs($mate->fresh(), 'web');
    foreach (['/app/shared-with-me', '/app/sessions', '/app/clients', "/app/clients/{$b['client']->id}", "/app/sessions/{$b['session']->id}", '/app/activity'] as $page) {
        $shown[$page] = privateDoorsBody($this->get($page));
    }
    $shown['their notifications'] = (string) json_encode(DB::table('notifications')->where('notifiable_id', $mate->id)->get());
    $shown['the emails'] = privateDoorsMails();

    expectNothingKnown($shown);
    expectLookedInto($shown, ['api.shared', 'api.sessions.show', 'api.transcripts.show', 'the copy '.$copies[0]->id, 'list_recent (connected app)', '/app/shared-with-me', 'their notifications', 'the emails']);
    // What they have: not one row of the project's knowledge, and Bob's own is as it was.
    expect($of($mate))->toBe(array_fill_keys(array_keys($before), 0))->and($of($b['bob']))->toBe($before)
        ->and(array_filter($before))->toBe($before);
});

it('sends the writing model none of it: notes, brief, fixes, every Ask, Get ready, titles, views, screens and the call itself', function () {
    assistRelaySetUp();
    $b = privateDoorsWorld();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
    // Every text added to the preparation is long enough for a digest.
    config(['assist_prep.digest_over_tokens' => 1]);
    AssistSession::query()->withoutGlobalScopes()->whereKey($b['assistSession']->id)->update(['status' => 'ended', 'ended_at' => now()]);
    // One answer with everything any of the requests asks for.
    PrivateDoorsWire::listen([...prepClientResult(), 'title' => PRIVATE_DOORS_PLANT.' website', 'description' => 'A page', 'ocr_text' => 'A page', 'answer' => 'Yes.', 'found' => true, 'lines' => [1], 'fixes' => [],
        'goal' => 'A website', ...array_fill_keys(['constraints', 'deadlines', 'budget', 'people', 'glossary', 'asked_for', 'changes', 'new_items', 'decisions', 'to_confirm', 'numbers',
            'my_actions', 'qa', 'mistakes', 'promises', 'grammar', 'action_items'], [])]);
    $live = fakeAssistModels();
    $token = Fx::token($b['device']);
    [$s, $c, $p] = [$b['session']->id, $b['client']->id, $b['assistPrep']->id];
    $post = fn (string $uri, array $body = []) => $this->api($token)->postJson($uri, $body);
    $question = ['question' => 'What does the website cost?'];

    // The project: call notes with the suggested fixes, the brief, the three places of Ask, a file read.
    $post("/api/sessions/{$s}/notes")->assertStatus(202);
    $post("/api/clients/{$c}/brief/refresh")->assertStatus(202);
    $post("/api/clients/{$c}/ask", $question)->assertOk();
    $post("/api/sessions/{$s}/ask", $question)->assertOk();
    $post('/api/ask', $question)->assertOk();
    // A recording that is too long for one reading: it is read in parts for the lines that matter.
    $long = Fx::session($b['bob'], $b['device'], ['title' => 'Long call', 'client_id' => $c]);
    Fx::transcript($long, 'x')->forceFill(['segments' => array_map(fn (int $i): array => ['channel' => 1, 'speaker' => 'Me', 'start_ms' => $i * 60_000, 'end_ms' => $i * 60_000 + 50_000,
        'text' => PRIVATE_DOORS_PLANT.' '.str_repeat('the website is almost ready ', 60)], range(0, 199))])->save();
    $post("/api/sessions/{$long->id}/ask", $question)->assertOk();
    $this->api($token)->post("/api/clients/{$c}/files", ['file' => UploadedFile::fake()->createWithContent('offer.pdf', pdfFixture(1))])->assertCreated();
    $this->api($token)->post("/api/clients/{$c}/files", ['file' => UploadedFile::fake()->image('offer.jpg', 40, 40)])->assertCreated();
    // Recordings filed in it: a title, the Roman Urdu and English views, a screen described.
    $untitled = Fx::session($b['bob'], $b['device'], ['title' => null, 'client_id' => $c]);
    Fx::transcript($untitled, PRIVATE_DOORS_PLANT.' the website is five thousand riyals');
    MakeAutoTitleJob::dispatchSync($untitled->id);
    $urdu = Fx::transcript(Fx::session($b['bob'], $b['device'], ['title' => 'Urdu call', 'client_id' => $c]), PRIVATE_DOORS_PLANT.' ویب سائٹ پانچ ہزار ریال کی ہے');
    $urdu->forceFill(['language' => 'ur'])->save();
    $post("/api/transcripts/{$urdu->id}/views")->assertSuccessful();
    DescribeScreenJob::dispatchSync(keepScreen($b['session'], screenPicture())->id);
    // Get ready with the project: a text, a photo and a PDF, the preparation, a correction.
    $post("/api/assist/preps/{$p}/items", ['section' => 'job', 'text' => PRIVATE_DOORS_PLANT.' wants a website'])->assertCreated();
    foreach ([prepPhoto(), prepPdf()] as $file) {
        $this->api($token)->post("/api/assist/preps/{$p}/items/file", ['section' => 'job', 'file' => $file])->assertCreated();
    }
    $post("/api/assist/preps/{$p}/prepare")->assertStatus(202)->assertJsonPath('prep.status', 'ready');
    $post("/api/assist/preps/{$p}/correct", ['text' => 'The website comes first'])->assertStatus(202);
    // The call with it: an answer on the card, the report, a question about the call afterwards.
    $call = $post('/api/assist/sessions', ['platform' => 'desktop', 'mode' => 'balanced', 'transports' => ['http'], 'prep_id' => $p])->assertCreated();
    $id = $call->json('session.id');
    foreach ([['other', PRIVATE_DOORS_PLANT.' what does the website cost?'], ['me', 'Five thousand riyals']] as $n => [$channel, $text]) {
        assistLive($this->api($token), $id, ['type' => 'turn_final', 'turn_id' => "t-{$n}", 'channel' => $channel, 'text' => $text, 'start_ms' => $n * 3000, 'end_ms' => $n * 3000 + 2000]);
    }
    $post("/api/assist/sessions/{$id}/end")->assertOk();
    $post("/api/assist/sessions/{$id}/ask", ['question' => 'What did they ask?'])->assertOk();
    // A finished call and a paper of it are read for facts, each by the real class: its own connection is played here.
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    readingOn();
    $read = claudeSays(array_fill(0, 2, claudeAnswer(claudeFacts([], []))));
    Fx::transcript(Fx::session($b['bob'], $b['device'], ['title' => 'Price call', 'client_id' => $c, 'workspace_id' => $b['client']->workspace_id, 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(30)]),
        PRIVATE_DOORS_PLANT.' the website is five thousand riyals');
    $post("/api/clients/{$c}/files", ['text' => PRIVATE_DOORS_PLANT.' The website is 5,000 riyals.', 'name' => 'Offer'])->assertCreated();
    foreach (range(1, 2) as $job) {
        app(ReadForFacts::class)->next($c, (int) $b['client']->workspace_id, (int) $b['bob']->id);
    }
    // The other person speaks about Bob's page after the call: the real class is asked where they want a change.
    $spoken = privateDoorsSpokenAbout($b);

    $shown = [...PrivateDoorsWire::$sent, 'the start of the call, for the app' => (string) $call->getContent()];
    foreach ($live->requests as $n => $request) {
        $shown["AnthropicModels::stream {$n}"] = (string) json_encode(AnthropicModels::params($request), JSON_UNESCAPED_UNICODE);
    }
    foreach (Http::recorded() as $n => [$request]) {
        $shown["other providers {$n}"] = $request->url().' '.$request->body();
    }
    $questions = [];
    foreach ($read as $n => ['request' => $request]) {
        $questions["ClaudeFactModel::read {$n}"] = json_encode(json_decode((string) $request->getBody(), true), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
    $shown += $questions;
    foreach ($spoken as $n => ['request' => $request]) {
        $shown["ClaudeVoiceModel::point {$n}"] = json_encode(json_decode((string) $request->getBody(), true), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    // Every method of every class that writes to the model was really asked: a new one gets a step above.
    $methods = [];
    foreach (privateDoorsSenders() as $sender) {
        foreach ($sender === AnthropicModels::class ? ['stream'] : array_merge(...array_map(get_class_methods(...), array_values(class_implements($sender)))) as $method) {
            $methods[] = class_basename($sender).'::'.$method;
        }
    }
    // What a request will cost is counted on these words before they are sent: the same words. And the version of a
    // question is only its name (FactPrompt::VERSION): nothing is sent for it. Whether anybody may be asked about a spoken
    // message (isOpen) is looked up here too: the page asked it several times above, and one request went out.
    $methods = array_unique(array_filter($methods, fn (string $method): bool => ! str_ends_with($method, '::promptText') && ! in_array($method, ['ClaudeFactModel::version', 'ClaudeVoiceModel::isOpen'], true)));
    $asked = array_unique(array_map(fn (string $door): string => Str::before($door, ' '), array_keys($shown)));
    expect(array_values(array_diff($methods, $asked)))->toBe([], 'A new request to the writing model: add a step above that sends it for Bob\'s project, so its words are searched.')
        ->and(count($methods))->toBeGreaterThan(10);
    expectRuleNowhere($shown);
    // The reading is told the names of the things this project knows, so that a line finds its thing: the names and nothing
    // else. No fact, no deal, and nothing of the rule about the very same thing, its number neither.
    expectFactsNotShownYet(array_diff_key($shown, $questions));
    expect($questions)->toHaveCount(2)->and(privateDoorsWith($questions, ['RULE', 'FACT', 'DEAL']))->toBe([])->and(array_keys(privateDoorsWith($questions, ['TOPIC'])))->toBe(array_keys($questions));
    foreach ($questions as $question) {
        expect($question)->not->toMatch('/4[,.]?321|never below|MARKASK/i');
    }
    expectLookedInto($shown, array_keys($questions));
    // About a spoken message goes out: the fixed instruction, the page as this person sees it now, the two names, and their words.
    // Nothing else, not one row: no version before, no press or answer, no phone number, no note, call or rule of its owner.
    expect($spoken)->toHaveCount(1);
    $body = json_decode((string) $spoken[0]['request']->getBody(), true);
    expect(array_keys($body))->toBe(['max_tokens', 'messages', 'model', 'output_config', 'system', 'stream'])
        ->and($body['system'])->toBe([['type' => 'text', 'text' => VoicePrompt::INSTRUCTION]])
        ->and($body['output_config']['format']['schema'])->toBe(VoicePrompt::schema())
        ->and($body['messages'])->toBe([['role' => 'user', 'content' => implode("\n", ['PAGE: [line, group, who, name, what it says]',
            '["0","price_dates","","'.PRIVATE_DOORS_PLANT.' website","5,000 SAR"]',
            '["1","price_dates","James Carter","James Carter · First payment, 50%","2,500 SAR, Tuesday 5 January 2027"]',
            '["2","price_dates","","Go live","Thursday 14 January 2027"]',
            '["3","tasks","Khalid Al Amri","Khalid Al Amri","Sends the price for the mobile app, Tuesday 5 January 2027"]',
            '["4","tasks","Khalid Al Amri","Khalid Al Amri","Confirms the VAT in writing"]',
            '["5","tasks","James Carter","James Carter","Sends the first payment, Tuesday 5 January 2027"]',
            '["7","open","","","Logo, 800 SAR. Which day will you pay?"]',
            '["6","not_included","","","The mobile app. It has its own price."]',
            'PEOPLE: [id, names]',
            '["khalid","خالد العمري","Khalid Al Amri"]',
            '["james","جيمس كارتر","James Carter","this one speaks"]',
            'SAID:',
            '["'.PRIVATE_DOORS_PLANT.' the price should be 4,500."]'])]]);
    // A photo, a PDF or a screen goes out alone, with no word of the project beside it.
    expectLookedInto($shown, array_filter(array_keys(PrivateDoorsWire::$sent), fn (string $door): bool => preg_match('/::(pdfText|photoText|imageText|describe) /', $door) === 0));
    expectLookedInto($shown, ['AnthropicModels::stream 0']);
});

// ---- Staff --------------------------------------------------------------------------------------------------------

it('shows staff nothing a project knows: every page, customer, widget, search and export of the admin panel', function (bool $supportAllowed) {
    $this->provesOnSignIn = true;
    config(['madad.open' => true]); // Pages about calls are there for staff only while it is.
    $b = privateDoorsWorld();
    // Staff find an account by its address: the planted word there shows what they were shown.
    $b['bob']->forceFill(['email' => strtolower(PRIVATE_DOORS_PLANT).'@example.test', 'support_access_until' => $supportAllowed ? now()->addHour() : null])->save();
    $this->api(Fx::token($b['device']))->postJson("/api/clients/{$b['client']->id}/shares", ['audience' => 'public'])->assertCreated();
    $this->actingAs($b['alice']->fresh(), 'web');
    $panel = Filament::getPanel('admin');
    Filament::setCurrentPanel($panel);
    $records = [User::class => $b['bob']->fresh()];
    $shown = $missing = $shut = [];
    $open = function (string $name, string $url) use (&$shown, &$shut): void {
        $response = $this->get($url);
        $shown[$name] = privateDoorsBody($response);
        if ($response->getStatusCode() !== 200) {
            $shut[$name] = $response->getStatusCode();
        }
    };

    foreach ($panel->getPages() as $page) {
        str_contains($page::getSlug(), '{') ? $missing[] = $page : $open(class_basename($page), $page::getUrl());
    }
    foreach ($panel->getResources() as $resource) {
        $record = $records[$resource::getModel()] ?? null;
        if ($record === null) {
            $missing[] = $resource;

            continue;
        }
        foreach (array_keys($resource::getPages()) as $page) {
            $open(class_basename($resource)." {$page}", in_array($page, ['index', 'create'], true) ? $resource::getUrl($page) : $resource::getUrl($page, ['record' => $record]));
        }
        foreach ($resource::getRelations() as $relation) {
            $shown[class_basename($relation)] = Livewire::test($relation, ['ownerRecord' => $record, 'pageClass' => $resource::getPages()['view']->getPage()])->html();
        }
    }
    // A widget may be placed by hand on one page only: all of the folder, not just the ones the panel lists.
    $placed = ['userId' => $b['bob']->id];
    foreach (array_unique([...$panel->getWidgets(), ...array_map(fn (string $file): string => 'App\\Filament\\Admin\\Widgets\\'.basename($file, '.php'), glob(app_path('Filament/Admin/Widgets/*.php')) ?: [])]) as $widget) {
        $shown[class_basename($widget)] = Livewire::test($widget, array_intersect_key($placed, get_class_vars($widget)))->html();
    }
    foreach ([$b['bob']->email, 'riyals', 'never below', 'on paper'] as $query) {
        $shown["search \"{$query}\""] = (string) json_encode($panel->getGlobalSearchProvider()?->getResults($query)?->getCategories()
            ->map(fn ($found) => collect($found)->map(fn ($r) => [$r->title, $r->url, $r->details])->all())->all());
    }
    // A recording of Bob's, opened from his page: staff get in only while he lets support look.
    $look = Livewire::test(ViewCustomer::class, ['record' => $b['bob']->id])->mountAction(TestAction::make('openRecording')->arguments(['session' => $b['session']->id]));
    $shown['a recording opened by support'] = implode('', array_map('strval', (array) ($look->effects['partials'] ?? []))).$look->html();
    // Every file of the panel that gives a download.
    $exports = [
        'Resources/Customers/CustomerResource.php' => fn (): string => privateDoorsBody(TestResponse::fromBaseResponse(CustomerResource::csv(User::query()->get()))),
        'Pages/Settings.php' => fn (): string => privateDoorsDownload(Livewire::test(Settings::class)->callAction('exportSettings')),
        'Pages/ServerUsage.php' => fn (): string => privateDoorsDownload(Livewire::test(ServerUsage::class)->callAction('exportCsv')),
    ];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Filament/Admin'), FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = Str::after($file->getPathname(), app_path('Filament/Admin').'/');
        if (preg_match('/StreamedResponse|BinaryFileResponse|streamDownload|->download\(|ExportAction/', (string) file_get_contents($file->getPathname())) !== 1) {
            continue;
        }
        isset($exports[$path]) ? $shown["export of {$path}"] = $exports[$path]() : $missing[] = $path;
    }
    $routes = privateDoorsRoutes(fn (RouteDefinition $r): bool => str_starts_with((string) $r->getName(), 'filament.admin.') && ! str_contains((string) $r->getName(), '.pages.') && ! str_contains((string) $r->getName(), '.resources.'));

    expect($missing)->toBe([], 'A new page with an id, resource of a new model or export in the admin panel: say above how it opens for Bob\'s account, so it is searched.')
        // The picture of a payment receipt.
        ->and(array_keys($routes))->toBe(['filament.admin.upgrade-proofs'], 'A new address of the admin panel that is no page: open it above.')
        ->and($shut)->toBe([]);
    expectNothingKnown($shown);
    expect(array_filter($shown, fn (string $body): bool => trim($body) === ''))->toBe([]);
    expectLookedInto($shown, ['Feedback', 'ReportedAnswers', 'ActivityLog', 'CustomerResource index', 'CustomerResource view', "search \"{$b['bob']->email}\"", 'export of Resources/Customers/CustomerResource.php']);
    // His recording's words only while he lets support look: the planted title is there, and still nothing of the project.
    expect(str_contains($shown['a recording opened by support'], 'the website is five thousand riyals'))->toBe($supportAllowed);
})->with(['without support access' => false, 'while Bob lets support look' => true]);

// ---- What is stored -----------------------------------------------------------------------------------------------

it('keeps the words of rules, facts and agreements out of every table, the queue, the failed jobs and the log', function () {
    $b = privateDoorsWorld();
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    // Real work on the project, all of it left waiting on the queue as in production.
    foreach (array_keys(config('queue.connections')) as $connection) {
        config(["queue.connections.{$connection}" => ['driver' => 'database', 'connection' => null, 'table' => 'jobs', 'queue' => $connection, 'retry_after' => 90, 'after_commit' => false]]);
    }
    config(['queue.default' => 'database', 'logging.default' => 'private_doors', 'logging.channels.private_doors' => ['driver' => 'single', 'path' => $log = (string) tempnam(sys_get_temp_dir(), 'log'), 'level' => 'debug']]);
    $mate = Fx::user();
    $token = Fx::token($b['device']);
    [$s, $c] = [$b['session']->id, $b['client']->id];
    foreach ([["/api/sessions/{$s}/notes", []], ["/api/clients/{$c}/brief/refresh", []], ["/api/clients/{$c}/send", ['to' => [$mate->email]]], ["/api/sessions/{$s}/send", ['to' => [$mate->email]]],
        ["/api/clients/{$c}/shares", ['audience' => 'public']], ['/api/account/export', []], ["/api/assist/preps/{$b['assistPrep']->id}/prepare", []]] as [$uri, $body]) {
        $this->api($token)->postJson($uri, $body)->assertSuccessful();
    }
    // Then the ways writing a rule, a fact or an agreement goes wrong: refused by its own checks, or by the database.
    $facts = ProjectFacts::of($c, (int) $b['client']->workspace_id, (int) $b['bob']->id);
    $rule = ['kind' => 'price', 'op' => 'at_least', 'text' => 'MARKRULEBOB never below 4,321', 'value' => ['type' => 'amount', 'n' => 4321, 'unit' => 'SAR', 'text' => 'MARKRULEBOB']];
    $shown = ['en' => ['from' => 'Khalid', 'when' => 'Tuesday 5 January 2027, 8:00 AM', 'points' => [['MARKDEALBOB website', '5,000 SAR']]]];
    $deal = ['capture_session_id' => $s, 'status' => 'agreed', 'client_note' => 'MARKDEALBOB note', 'agreed_at' => now()];
    $quote = ['kind' => 'price', 'value' => ['type' => 'amount', 'n' => 5000, 'unit' => 'SAR'], 'status' => 'said', 'source_type' => 'user', 'quote' => 'MARKFACTBOB five thousand riyals',
        'language' => 'en', 'happened_at' => now(), 'made_by' => 'user', 'reader' => 'kf-1'];
    $tries = [
        fn () => $facts->addRule([...$rule, 'op' => 'made_up']),
        fn () => $facts->addRule([...$rule, 'topic_id' => (string) Str::ulid()]),
        fn () => DB::transaction(fn () => ClientRule::query()->forceCreate([...$rule, 'id' => $b['facts']['rules'][0], 'client_id' => $c, 'workspace_id' => $b['client']->workspace_id, 'user_id' => $b['bob']->id])),
        fn () => $facts->addFact([...$quote, 'kind' => 'made_up']),
        fn () => $facts->addFact([...$quote, 'topic_id' => (string) Str::ulid()]),
        fn () => $facts->addAgreement($shown, [], [...$deal, 'status' => 'made_up']),
        fn () => $facts->addAgreement($shown, [], [...$deal, 'capture_session_id' => (string) Str::ulid()]),
        fn () => $facts->addAgreement(['en' => [...$shown['en'], 'when' => '']], [], $deal),
        fn () => DB::transaction(fn () => DB::table('client_agreements')->where('id', $b['facts']['agreements'][0])->update(['text' => Crypt::encryptString('MARKDEALBOB other'), 'text_hash' => str_repeat('0', 64)])),
    ];
    $payload = json_decode((string) DB::table('jobs')->where('payload', 'like', '%ShareReceivedMail%')->value('payload'), true);
    $refused = 0;
    foreach ([...$tries, fn () => throw new RuntimeException(PRIVATE_DOORS_PLANT.' could not be read')] as $try) {
        try {
            $try();
        } catch (Throwable $e) {
            report($e);
            app('queue.failer')->log('database', 'default', (string) json_encode(['uuid' => (string) Str::uuid()] + $payload), $e);
            $refused++;
        }
    }
    app('queue')->connection('database')->pushRaw((string) json_encode(['displayName' => PRIVATE_DOORS_PLANT]));
    Log::warning(PRIVATE_DOORS_PLANT.' in the log');

    $raw = [];
    foreach (Schema::getTables(Schema::getCurrentSchemaListing()) as $table) {
        foreach (DB::table($table['name'])->get() as $row) {
            foreach ((array) $row as $column => $value) {
                $raw["{$table['name']}.{$column}"] = ($raw["{$table['name']}.{$column}"] ?? '').' '.$value;
            }
        }
    }
    $raw['the log'] = (string) file_get_contents($log);
    unlink($log);

    expect($refused)->toBe(count($tries) + 1)->and(DB::table('jobs')->count())->toBeGreaterThan(5);
    expect(privateDoorsWith($raw, ['RULE', 'FACT', 'DEAL']))->toBe([], 'The words of a rule, a fact or an agreement are stored as plain text.');
    // A topic's name is plain in its own table, and nowhere else. (A database error while saving one would name it in
    // the log, as it does for a project's name: not one of the ways above.)
    expect(array_keys(privateDoorsWith($raw, ['TOPIC'])))->toBe(['client_topics.names']);
    expectLookedInto($raw, ['clients.name', 'transcripts.text', 'client_memory_items.text', 'notifications.data', 'audit_events.summary', 'jobs.payload', 'failed_jobs.exception', 'the log']);
    // And it did read the project's own tables: under their encryption the words are there.
    $opened = array_map(privateDoorsDecrypted(...), $raw);
    expect(array_keys(privateDoorsWith($opened, ['RULE', 'FACT', 'DEAL'])))->toContain('client_rules.text', 'client_rules.value', 'client_facts.quote', 'client_facts.answer', 'client_agreements.text', 'client_agreements.client_note');
});

it('keeps every event about what a project knows among the ones staff see without their words', function () {
    // The names an audit event gets where it is written down; a name chosen on the spot counts with both.
    $events = function (string $code): array {
        preg_match_all('/->record\([^;]*;/s', $code, $calls);
        preg_match_all('/[\'"](md_\w+)[\'"]/', implode("\n", $calls[0]), $names);

        return $names[1];
    };
    $found = array_filter(array_keys(AuditLog::EVENTS), fn (string $event): bool => str_starts_with($event, 'md_'));
    foreach (['app', 'routes', 'resources/views', 'database'] as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            $found = [...$found, ...($file->getExtension() === 'php' ? $events((string) file_get_contents($file->getPathname())) : [])];
        }
    }

    // None exists today: the search is shown to work on made-up lines, and on the events there are under other names.
    expect($events("app(AuditLog::class)->record('md_made_up', \$user->id, \$project, 'Agreed: 5,000');\n\$audit->record(\n    \$again ? 'md_made_up_again' : \"md_made_up_once\",\n);\n\$flag = 'md_not_an_event';"))
        ->toBe(['md_made_up', 'md_made_up_again', 'md_made_up_once'])
        ->and(array_values(array_diff(array_unique($found), AuditLog::NAMES_CONTENT)))->toBe([], 'Add the event to AuditLog::NAMES_CONTENT: its summary may name what a project knows, and staff read the activity log.')
        ->and(array_values(array_diff(array_unique($found), array_keys(AuditLog::EVENTS))))->toBe([], 'Add the event to AuditLog::EVENTS: staff see that name in place of its summary.');
});
