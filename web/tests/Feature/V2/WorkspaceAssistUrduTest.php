<?php

declare(strict_types=1);

use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Pages\WorkspaceSettings;
use App\Filament\Support\SettingsContext;
use App\Models\AssistPrep;
use App\Models\Workspace;
use App\Models\WorkspaceInvitation;
use App\Services\Accounts\WebProof;
use App\Services\Assist\AssistRecords;
use App\Services\InterfaceFlags;
use App\Services\Workspaces\Workspaces;
use Filament\Actions\Action;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * The Workspace page (people, invitations, invite links) and Live Assist (preps, sessions, a session's report, its
 * settings, the super admin's Live Assist now, the workspaces overview) in the console's language: in the new frame in
 * Urdu their words read Urdu, and English reads exactly as before (ClassicGoldenTest and AdminClassicGoldenTest keep
 * their goldens).
 */

const WORKSPACE_ASSIST_FILES = [
    'app/Filament/Pages/WorkspaceSettings.php',
    'app/Filament/Pages/LiveAssist/AssistPreps.php',
    'app/Filament/Pages/LiveAssist/AssistPrepPage.php',
    'app/Filament/Pages/LiveAssist/AssistReportPage.php',
    'app/Filament/Pages/LiveAssist/AssistSessions.php',
    'app/Filament/Pages/LiveAssist/AssistSettings.php',
    'resources/views/filament/pages/workspace-invitations.blade.php',
    'resources/views/filament/pages/live-assist-now.blade.php',
    'resources/views/filament/pages/assist-report.blade.php',
    'resources/views/filament/pages/assist-prep.blade.php',
    'resources/views/filament/pages/workspaces-overview.blade.php',
];

beforeEach(function () {
    Filament::setCurrentPanel('app');
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    app(InterfaceFlags::class)->set('live_assist', true, 0, [], []);
    $this->owner = Fx::user(['name' => 'Bilal Qureshi', 'email' => 'bilal@qureshi-textiles.example']);
    $workspaceId = (int) $this->owner->current_workspace_id;
    // A second workspace of the person (Switch workspace), a teammate and an invitation waiting in the first.
    app(Workspaces::class)->createFor($this->owner, 'Qureshi Textiles team');
    $this->owner->forceFill(['current_workspace_id' => $workspaceId])->save();
    $this->mate = Fx::user(['name' => 'Sana Malik', 'email' => 'sana@qureshi-textiles.example']);
    app(Workspaces::class)->addMember(Workspace::query()->findOrFail($workspaceId), $this->mate);
    WorkspaceInvitation::query()->create(['workspace_id' => $workspaceId, 'email' => 'omar@qureshi-textiles.example', 'role' => 'member',
        'token_hash' => hash('sha256', 'invite'), 'invited_by' => $this->owner->id, 'expires_at' => now()->addDays(7)]);
    AssistPrep::query()->create(['workspace_id' => $workspaceId, 'user_id' => $this->owner->id, 'meeting_type' => 'interview', 'title' => 'Flutter role',
        'counterpart' => 'Sara', 'mode' => 'fast', 'hint_level' => 'outline', 'language_help' => 'urdu', 'status' => 'draft']);
});

/** Signs the owner in with the console in [$language] (Settings › Account & plan › Profile › Language). */
function workspaceAssistAs(object $test, string $language): void
{
    $prefs = is_array($test->owner->console_preferences) ? $test->owner->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->owner->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($test->owner->fresh(), 'web');
    app()->setLocale($language);
}

/**
 * What a page says, without its markup, and without the isolates Urdu puts around a name or a number in a sentence
 * (App\Support\Translation\IsolatingTranslator): they are invisible, and the words around them are what is checked.
 */
function workspaceAssistWords(string $html): string
{
    $text = html_entity_decode(strip_tags(preg_replace('#<(script|style)\b.*?</\1>#is', '', $html) ?? ''), ENT_QUOTES);

    return preg_replace('/\s+/u', ' ', str_replace(["\u{2068}", "\u{2069}"], '', $text)) ?? '';
}

/** The page as drawn, in [$language]. */
function workspaceAssistPage(object $test, string $url, string $language): string
{
    workspaceAssistAs($test, $language);

    return workspaceAssistWords((string) $test->get($url)->assertOk()->getContent());
}

it('has an Urdu line for every word of the Workspace and Live Assist pages', function () {
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true, 512, JSON_THROW_ON_ERROR);
    $keys = [];
    foreach (WORKSPACE_ASSIST_FILES as $file) {
        preg_match_all('/__\(\s*(?:\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")/', (string) file_get_contents(base_path($file)), $found, PREG_SET_ORDER);
        foreach ($found as $match) {
            $keys[] = stripslashes(($match[2] ?? '') !== '' ? $match[2] : $match[1]);
        }
    }
    // The labels the pages translate from their lists (a prep's meeting type, mode, hints and language help, a verdict,
    // a prep's status, a report's state, how long an invitation works).
    $lists = [AssistRecords::MEETING_TYPES, AssistRecords::MODES, AssistRecords::HINT_LEVELS, AssistRecords::LANGUAGE_HELP, AssistRecords::VERDICTS,
        AssistPreps::STATUS_LABELS, array_diff(AssistSessions::REPORT_LABELS, ['—']), WorkspaceSettings::DAY_OPTIONS, AssistPrepPage::TIERS, [AssistPrepPage::NOTES_HEADING]];
    // The Get ready page's boxes: each one's heading and hint.
    foreach (AssistPrepPage::BOXES as $boxes) {
        foreach ($boxes as $box) {
            array_push($keys, ...$box);
        }
    }
    foreach ($lists as $labels) {
        array_push($keys, ...array_values($labels));
    }

    expect(count(array_unique($keys)))->toBeGreaterThan(200);
    foreach (array_unique($keys) as $key) {
        // A key of a group file (assist_context.*, workspace_context.*: a word in its context) has its Urdu there, not in ur.json.
        if (preg_match('/^(assist|workspace)_context\.[a-z_]+$/', $key) === 1) {
            expect(__($key, [], 'ur'))->not->toBe($key, "No Urdu for: {$key}");

            continue;
        }
        expect($urdu[$key] ?? '')->not->toBe('', "No Urdu for: {$key}");
    }
});

it('keeps a short word\'s general meaning in ur.json and its narrower one in a group file, English unchanged', function () {
    // ur.json is global, so a one-word key means what a toggle or a plain list would; a page that means something
    // narrower reads a context key, whose English is the same word.
    $context = ['assist_context.relay_up' => 'Up', 'assist_context.relay_down' => 'Down', 'assist_context.suggestion_used' => 'Used',
        'assist_context.with_person' => 'With', 'assist_context.outage_from' => 'From', 'assist_context.outage_to' => 'To', 'assist_context.outage_why' => 'Why',
        'workspace_context.col_sent' => 'Sent'];
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true, 512, JSON_THROW_ON_ERROR);
    foreach ($context as $key => $english) {
        expect(__($key, [], 'en'))->toBe($english, $key)
            ->and(__($key, [], 'ur'))->not->toBe($key, $key)->not->toBe($english, $key)
            ->and(in_array($english, ['From', 'To'], true) || ($urdu[$english] ?? '') !== '')->toBeTrue("{$english} keeps a general meaning in ur.json");
    }
    expect($urdu['On'])->toBe('آن')->and($urdu['Off'])->toBe('آف')->and($urdu['Up'])->toBe('اوپر')->and($urdu['Down'])->toBe('نیچے')
        ->and($urdu['Why'])->toBe('کیوں');
});

it('never gives a one-word key a question word in ur.json', function () {
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true, 512, JSON_THROW_ON_ERROR);
    $questions = ['کس', 'کیا', 'کون', 'کب', 'کہاں', 'کیوں', 'کیسے', 'کتنا', 'کتنے', 'کتنی', 'کونسا', 'کونسی'];
    // English question words are questions in Urdu too. ('Inside', a project's folder, is client_context.field_inside
    // since W-221.)
    $allowed = ['who', 'what', 'when', 'where', 'why', 'how', 'which', 'whose', 'whom'];
    $found = [];
    foreach ($urdu as $key => $value) {
        $words = preg_split('/[\s،۔؟?!:]+/u', trim((string) $value), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        // کیا is also the past of "do" ("محفوظ کیا"): a question only as the first word, or when the line asks (؟).
        $asks = array_intersect($words, array_diff($questions, ['کیا'])) !== []
            || (in_array('کیا', $words, true) && (($words[0] ?? '') === 'کیا' || str_ends_with(trim((string) $value), '؟')));
        if (preg_match("/^[A-Za-z][A-Za-z'-]*$/", (string) $key) === 1 && ! in_array(strtolower((string) $key), $allowed, true) && $asks) {
            $found[] = "{$key} => {$value}";
        }
    }

    expect($found)->toBe([]);
});

it('keeps the English of the sentences built from names, numbers and roles exactly as before', function () {
    app()->setLocale('en');
    $minutes = ceil(130 / 60);
    $seats = ['used' => 2, 'limit' => 5];

    expect(__(':name is now :role', ['name' => 'Ayesha', 'role' => 'admin']))->toBe('Ayesha'.' is now '.'admin')
        ->and(__('You are an :role', ['role' => 'owner']))->toBe('You are '.'an '.'owner')
        ->and(__('You are a :role', ['role' => 'viewer']))->toBe('You are '.'a '.'viewer')
        ->and('Acme · '.__('You are an :role', ['role' => 'owner']).' · '.__('Plan :plan', ['plan' => 'Pro']))->toBe('Acme · You are an owner · Plan Pro')
        ->and(__('Try again in :minutes minutes.', ['minutes' => $minutes]))->toBe('Try again in '.$minutes.' minutes.')
        ->and(__(':used of :limit seats taken (open invitations count).', $seats))->toBe("{$seats['used']} of {$seats['limit']} seats taken (open invitations count).")
        ->and(e(__('Invitation for :email cancelled', ['email' => 'o\'brien&co@example.test'])))->toBe(e("Invitation for o'brien&co@example.test cancelled"))
        ->and(__('One-time password for :email', ['email' => e('a&b@example.test')]))->toBe('One-time password for '.e('a&b@example.test'))
        ->and(__(':type · with :name', ['type' => 'Interview', 'name' => 'Sara']))->toBe('Interview'.' · with '.'Sara')
        ->and(__(':level hints', ['level' => 'Outline']))->toBe('Outline'.' hints')
        ->and(__('This month · :live · Practice: :time left', ['live' => __('Live Assist: :time left', ['time' => AssistRecords::duration(5 * 3600)]),
            'time' => AssistRecords::duration(45 * 60)]))->toBe('This month · '.'Live Assist: '.'5 h'.' left'.' · Practice: '.'45 min'.' left')
        ->and(__('24 h (:checks checks) · 7 days :uptime', ['checks' => number_format(1234), 'uptime' => '99.5%']))->toBe('24 h (1,234 checks) · 7 days 99.5%');
});

it('shows the Workspace page in Urdu in the new frame, and in English otherwise', function () {
    $url = WorkspaceSettings::getUrl(panel: 'app');
    $ur = workspaceAssistPage($this, $url, 'ur');
    // The role reads in Urdu too (ur.json's Owner, Admin, Member, Viewer).
    expect($ur)->toContain('آپ مالک ہیں')
        ->toContain('ہر شخص کی ریکارڈنگز اور پروجیکٹس صرف اسی کے ہیں')
        ->toContain('ورک اسپیس بدلیں')
        ->toContain('دعوت دیں')
        ->toContain('زیرِ التوا دعوتیں')
        ->toContain('دعوت کا کوئی لنک کھلا نہیں۔')
        ->not->toContain('You are an owner')
        ->not->toContain("Each person's recordings and projects are theirs alone")
        ->not->toContain('Switch workspace')
        ->not->toContain('Pending invitations')
        ->not->toContain('No invite link is open.');

    $en = workspaceAssistPage($this, $url, 'en');
    expect($en)->toContain('You are an owner')
        ->toContain("Each person's recordings and projects are theirs alone, owners and admins included, until they share them.")
        ->toContain('Switch workspace')
        ->toContain('Pending invitations')
        ->toContain('No invite link is open.')
        ->not->toContain('زیرِ التوا دعوتیں');
});

it('words the Workspace page\'s windows and notices in Urdu, and keeps them in English', function () {
    workspaceAssistAs($this, 'ur');
    WebProof::remember(); // erasing and handing over ask Confirm it's you (Accounts/ConsoleFreshProofTest)
    Livewire::test(WorkspaceSettings::class)
        ->assertActionExists('transfer', fn (Action $a): bool => $a->getLabel() === 'حوالے کریں' && str_starts_with((string) $a->getModalDescription(), 'جسے آپ چنیں وہ مالک بن جاتا ہے'))
        ->callAction(TestAction::make('changeRole')->table($this->mate), ['role' => 'admin'])
        ->assertNotified("\u{2068}Sana Malik\u{2069} اب \u{2068}ایڈمن\u{2069} ہیں")
        ->callAction('rename', ['name' => 'Qureshi Textiles'])
        ->assertNotified('ورک اسپیس کا نام بدل گیا');

    workspaceAssistAs($this, 'en');
    WebProof::remember();
    Livewire::test(WorkspaceSettings::class)
        ->assertActionExists('transfer', fn (Action $a): bool => $a->getLabel() === 'Hand over'
            && $a->getModalDescription() === 'The person you pick becomes the owner; you stay as an admin. Only they can hand it back.')
        ->callAction(TestAction::make('changeRole')->table($this->mate), ['role' => 'member'])
        ->assertNotified('Sana Malik is now member')
        ->callAction('rename', ['name' => 'Qureshi Textiles'])
        ->assertNotified('Workspace renamed');
});

it('shows Live Assist preps in Urdu in the new frame, and in English otherwise', function () {
    $url = AssistPreps::getUrl(panel: 'app');
    $ur = workspaceAssistPage($this, $url, 'ur');
    expect($ur)->toContain(oldNameNow('لائیو اسسٹ کی تیاریاں'))
        ->toContain('یہاں میٹنگ کی تیاری کریں، پھر اسے کمپیوٹر یا فون ایپ سے شروع کریں۔')
        ->toContain('نئی تیاری')
        ->toContain('نوکری کا انٹرویو · Sara کے ساتھ')
        ->toContain('اشارے')->toContain('خاکہ')->not->toContain('اشارے: خاکہ')
        ->toContain('مسودہ')
        ->toContain('وقت طے نہیں')
        ->not->toContain(oldNameNow('Live Assist preps'))
        ->not->toContain('Get ready for a meeting here')
        ->not->toContain('New prep')
        ->not->toContain('Job interview · with Sara')
        ->not->toContain('Outline')
        ->not->toContain('Not scheduled');

    $en = workspaceAssistPage($this, $url, 'en');
    expect($en)->toContain(oldNameNow('Live Assist preps'))
        ->toContain('Get ready for a meeting here, then start it from the desktop or phone app.')
        ->toContain('New prep')
        ->toContain('Job interview · with Sara')
        ->toContain('Outline')
        ->toContain('Draft')
        ->toContain('Not scheduled')
        ->not->toContain('نئی تیاری');

    workspaceAssistAs($this, 'ur');
    Livewire::test(AssistPreps::class)
        ->callAction('create', ['meeting_type' => 'boss', 'title' => 'Review', 'mode' => 'balanced', 'hint_level' => 'keywords', 'language_help' => 'off'])
        ->assertHasNoActionErrors()->assertNotified('تیاری محفوظ ہو گئی');
});

it('shows the Get ready page in Urdu in the new frame, and in English otherwise', function () {
    $prep = AssistPrep::query()->withoutGlobalScopes()->where('user_id', $this->owner->id)->sole();
    $prep->items()->create(['workspace_id' => $prep->workspace_id, 'user_id' => $prep->user_id, 'section' => 'cv', 'kind' => 'text',
        'text' => 'میں نے دو سال Flutter میں کام کیا ہے۔', 'status' => 'ready', 'tokens' => 10]);
    $url = AssistPrepPage::getUrl(['prep' => $prep->id], panel: 'app');

    $ur = workspaceAssistPage($this, $url, 'ur');
    expect($ur)->toContain('نوکری (اختیاری)')->toContain('آپ کے بارے میں')->toContain('تیاری کریں')->toContain('فائل لگائیں')
        ->toContain('میں نے دو سال Flutter میں کام کیا ہے۔')
        ->not->toContain('The job (optional)')->not->toContain('About you')->not->toContain('Attach');

    $en = workspaceAssistPage($this, $url, 'en');
    expect($en)->toContain('The job (optional)')->toContain('About you')->toContain('Get ready')->toContain('Attach')
        ->not->toContain('نوکری (اختیاری)');
});

it('keeps a file\'s size and the size limit on the Get ready page in their own direction in Urdu, the English as before', function () {
    $prep = AssistPrep::query()->withoutGlobalScopes()->where('user_id', $this->owner->id)->sole();
    $prep->items()->create(['workspace_id' => $prep->workspace_id, 'user_id' => $prep->user_id, 'section' => 'cv', 'kind' => 'file',
        'name' => 'Sana-Malik-CV.pdf', 'mime' => 'application/pdf', 'pages' => 2, 'size_bytes' => 210_000, 'text' => 'Five years of PHP.',
        'status' => 'ready', 'tokens' => 10]);
    $url = AssistPrepPage::getUrl(['prep' => $prep->id], panel: 'app');

    // The whole "0.2 MB" and "20 MB" sit inside one isolate each, so the right-to-left line never shows "MB 0.2".
    workspaceAssistAs($this, 'ur');
    $ur = (string) $this->get($url)->assertOk()->getContent();
    expect($ur)->toContain("\u{2068}0.2 MB\u{2069}")->toMatch('/ہر ایک \x{2068}\d+ MB\x{2069} تک/u')->not->toMatch('/\x{2069} MB/u');

    workspaceAssistAs($this, 'en');
    $en = (string) $this->get($url)->assertOk()->getContent();
    expect($en)->toContain('PDF · 2 pages · 0.2 MB')->toMatch('/PDF, Word, text or a photo, up to \d+ MB each/')
        ->not->toContain("\u{2068}0.2 MB");
});

it('never leaves a size\'s unit outside its number in an Urdu line', function () {
    // "ہر ایک :mb MB تک" isolates the number alone, and the right-to-left line then reads "تک MB 20": the unit goes
    // inside the replacement ("up to :size each") so the translator isolates "20 MB" whole.
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($urdu as $english => $line) {
        expect($line)->not->toMatch('/:[a-z_]+\s*(KB|MB|GB|TB)\b/', "Unit after a number in: {$english}")
            ->not->toMatch('/\b(KB|MB|GB|TB)\s*:[a-z_]+/', "Unit before a number in: {$english}");
    }
});

it('never leaves a written percentage outside an isolate in an Urdu line', function () {
    // A right-to-left line reads a bare "70%" as "%70": a number with its percent sign goes in one isolate (U+2068 …
    // U+2069), as the translator puts a `:percent%` replacement. Placeholders are left to the translator.
    $urdu = json_decode((string) file_get_contents(lang_path('ur.json')), true, flags: JSON_THROW_ON_ERROR);
    foreach ($urdu as $english => $line) {
        $outside = (string) preg_replace('/\x{2068}[^\x{2069}]*\x{2069}/u', '', $line);
        expect($outside)->not->toMatch('/\d\s*%|%\s*\d/u', "A percentage outside an isolate in: {$english}");
    }
    expect(__('e.g. Login done. Payments 70%. Waiting for the API keys.', [], 'ur'))->toContain("\u{2068}70%\u{2069}")
        ->and(__('Owners get a notification at :warn% and at 100%. At the limit, live captions and new transcripts stop until the limit is raised or the month ends.', ['warn' => 80], 'ur'))
        ->toContain("\u{2068}80%\u{2069}")->toContain("\u{2068}100%\u{2069}");
});
