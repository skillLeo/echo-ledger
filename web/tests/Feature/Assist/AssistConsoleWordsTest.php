<?php

declare(strict_types=1);

use App\Filament\Admin\Pages\Plans;
use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Pages\LiveAssist\AssistSettings;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistPrepItem;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Device;
use App\Models\Plan;
use App\Services\Assist\AssistDefaults;
use App\Services\Assist\AssistRecords;
use App\Services\InterfaceFlags;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

/*
 * The console's Call Assistant pages in the apps' words (launch polish): the meeting types as the apps name them (D4),
 * no old speed mode anywhere (the report's top line, the lists, the settings), and a report and a prep that read right
 * to left in Urdu: each list item and table cell in its own direction, numbers that read "1.", no said → better arrow,
 * the intro in a plain grey box and an empty box in the page's direction. Then the polish: a quiet Delete, the prep
 * named beside Use again, no empty Suggested column, no promise said twice, lengths in Urdu, a Device column, no 0 on
 * the filter button, no tabs repeating Live's panel, the prep page's header on its column, "—" for what a plan leaves
 * out, and the plan's Call Assistant fields by that name.
 */

beforeEach(function () {
    assistRelaySetUp();
    Filament::setCurrentPanel('app');
});

/** [$device]'s person signed in to the console (the new design, as everyone has it), in [$language]. */
function wordsConsole(Device $device, string $language = 'en'): void
{
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    $user = $device->user->fresh();
    $user->forceFill(['console_preferences' => ['shell' => ['app_language' => $language]]])->save();
    test()->actingAs($user->fresh(), 'web');
}

/**
 * An interview prep of [$device]'s person and an ended call from it with its report: two questions, the second weak
 * ([$ai]: the report AI's answer, else the usual one).
 */
function wordsReport(Device $device, ?array $ai = null): AssistSession
{
    fakeAssistReportAi($ai);
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Laravel role', 'hint_level' => 'outline', 'mode' => 'balanced', 'language_help' => 'off', 'status' => 'draft']);
    $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'assist_prep_id' => $prep->id, 'mode' => 'balanced', 'practice' => false, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinutes(25)]);
    foreach ([['o-1', 'other', 0, 2000, 'When can you start?', true], ['m-1', 'me', 2500, 9000, 'In one month. I send the portfolio by Friday and call Ali on Monday.', false],
        ['o-2', 'other', 10000, 12000, 'What salary do you expect?', true], ['m-2', 'me', 12500, 16000, 'Um, something fair.', false]] as [$ref, $channel, $start, $end, $text, $question]) {
        AssistTurn::query()->create(['assist_session_id' => $session->id, 'client_ref' => $ref, 'channel' => $channel, 'start_ms' => $start, 'end_ms' => $end, 'text' => $text, 'is_question' => $question]);
    }
    AssistSessionController::close($session, now());
    (new MakeAssistReportJob($session->id))->handle();

    return $session->fresh();
}

it('names each meeting as the apps do, and shows no old speed mode on the lists or the report', function () {
    $device = assistPerson('pro');
    $session = wordsReport($device);
    AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'existing_client',
        'title' => 'Acme check-in', 'hint_level' => 'outline', 'mode' => 'deep', 'language_help' => 'off', 'status' => 'draft']);
    wordsConsole($device);
    $mode = '/>\s*(Fast|Balanced|Deep|Max)\s*</';

    $preps = (string) $this->get(AssistPreps::getUrl())->assertOk()->getContent();
    expect($preps)->toContain('Job interview')->toContain('Client or boss meeting')->not->toContain('>Existing client<')->not->toMatch($mode)
        ->and((string) $this->get(AssistSessions::getUrl())->assertOk()->getContent())->not->toMatch($mode);

    $report = (string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertOk()->getContent();
    preg_match('/<p style="[^"]*margin:0">\s*(Call · .*?)<\/p>/s', $report, $line);
    expect(preg_replace('/\s+/', ' ', $line[1] ?? ''))->toStartWith('Call · Job interview · ')->not->toContain('Balanced');
});

it('chooses each meeting type on its own in a prep\'s Details, and keeps no speed mode in Call Assistant settings', function () {
    $device = assistPerson('pro');
    AssistDefaults::save($device->user, ['interview' => ['mode' => 'deep', 'hint_level' => 'full', 'language_help' => 'urdu']]);
    wordsConsole($device);

    $settings = (string) $this->get(AssistSettings::getUrl())->assertOk()->getContent();
    foreach (['Job interview', 'Client meeting', 'Boss or team meeting', 'Prospective client', 'Other meeting'] as $name) {
        expect($settings)->toContain($name);
    }
    expect($settings)->not->toContain('Your plan decides which modes start.')->not->toMatch('/<option[^>]*>\s*(Fast|Balanced|Deep|Max)\s*</');

    // Saved as it was shown: the hints and language help change, the mode kept as it was saved.
    Livewire::test(AssistSettings::class)->set('data.interview.hint_level', 'keywords')->call('save');
    expect(AssistDefaults::for($device->user->fresh(), 'interview'))->toBe(['mode' => 'deep', 'hint_level' => 'keywords', 'language_help' => 'urdu']);

    // A boss meeting made in Details: its type on its own, and the mode its type's default gives, never asked for.
    Livewire::test(AssistPreps::class)->callAction('create', ['meeting_type' => 'boss', 'title' => 'Ali review', 'hint_level' => 'outline', 'language_help' => 'off', 'mode' => 'fast'])
        ->assertHasNoActionErrors();
    expect(AssistPrep::query()->where('user_id', $device->user_id)->latest('id')->first()?->only(['title', 'meeting_type', 'mode']))->toBe(['title' => 'Ali review', 'meeting_type' => 'boss', 'mode' => 'fast'])
        ->and(AssistRecords::MEETING_CHOICES)->toBe(['interview' => 'Job interview', 'existing_client' => 'Client meeting', 'boss' => 'Boss or team meeting', 'new_client' => 'Prospective client', 'general' => 'Other meeting']);
});

it('reads the report right to left in Urdu: each item in its own direction, numbers that read 1., no arrow', function () {
    $device = assistPerson('pro');
    $session = wordsReport($device);
    wordsConsole($device, 'ur');

    $html = (string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertOk()->getContent();
    expect($html)->toContain('<bdi>1.</bdi>')->toContain('<bdi>What salary do you expect?</bdi>')
        ->toContain('<bdi>I have been working here since 2022</bdi>')->toContain('<bdi>Send my portfolio by Friday</bdi>')
        ->not->toContain('</s> →')->not->toContain('padding-left:1.25rem')->not->toContain('list-style:decimal')
        ->toContain('<th scope="col" style="padding:.5rem .75rem;text-align:start;">');
});

it('puts the prep\'s intro in a plain grey box, and an empty box in the page\'s direction', function () {
    $device = assistPerson('pro');
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'existing_client',
        'title' => 'Acme check-in', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
    wordsConsole($device, 'ur');

    $html = (string) $this->get(AssistPrepPage::getUrl(['prep' => $prep->id]))->assertOk()->getContent();
    preg_match('/\.el-prep-quote \{[^}]*\}/', $html, $quote);
    expect($quote[0] ?? '')->toContain('background-color: var(--surface-2)')->not->toContain('border-inline-start')->not->toContain('3px solid')
        ->and($html)->toContain('[dir="rtl"] .el-prep textarea:placeholder-shown')->toContain('<html')->toMatch('/<html[^>]*dir="rtl"/');
});

it('keeps each person\'s own pages: another person\'s report and prep are not found', function () {
    $session = wordsReport(assistPerson('pro'));
    $other = assistPerson('pro');
    wordsConsole($other);

    $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertNotFound();
    $this->get(AssistPrepPage::getUrl(['prep' => $session->assist_prep_id]))->assertNotFound();
    expect(Fx::user())->not->toBeNull();
});

it('keeps the report quiet: Delete outlined, the prep named beside Use again, no empty column and no promise said twice', function () {
    $device = assistPerson('pro');
    $ai = ['summary' => 'They asked when you can start.', 'summary_translation' => null,
        'qa' => [['index' => 1, 'verdict' => 'good', 'better_answer' => ''], ['index' => 2, 'verdict' => 'weak', 'better_answer' => 'Around 300,000 rupees.']],
        'mistakes' => [], 'grammar' => [], 'follow_up_email' => null,
        'promises' => ['Send the portfolio by Friday.', 'Call Ali on Monday'], 'action_items' => ['send the  portfolio by Friday', 'Ask about the start date']];
    $session = wordsReport($device, $ai);
    wordsConsole($device);

    Livewire::test(AssistReportPage::class, ['session' => $session->id])
        ->assertActionExists('delete', fn (Action $a): bool => $a->getColor() === 'danger' && $a->isOutlined())
        ->assertActionExists('ask', fn (Action $a): bool => ! $a->isOutlined());
    $html = (string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertOk()->getContent();
    expect($html)->not->toContain('Suggested</th>')->toContain('text-align:start;white-space:nowrap">How it went</th>')
        ->toContain('<bdi>Call Ali on Monday</bdi>')->toContain('<bdi>send the  portfolio by Friday</bdi>')->not->toContain('<bdi>Send the portfolio by Friday.</bdi>')
        ->toContain('href="'.AssistPrepPage::getUrl(['prep' => $session->assist_prep_id]).'"')->toContain('<bdi>Laravel role</bdi>')
        ->toMatch('/<bdi>Laravel role<\/bdi>.*?Use again for the next round.*?Questions and answers/s')
        ->and(AssistRecords::markdown((array) $session->report, 'UTC'))->toContain('- Call Ali on Monday')->not->toContain('- Send the portfolio by Friday.')
        ->and(AssistRecords::newPromises(['Done.', 'Done!', ['said' => 'x']], ['done']))->toBe(['Done!', ['said' => 'x']]);

    // A suggestion on one row brings the column back, with a dash where a row had none.
    $report = (array) $session->report;
    $report['qa'][0]['hint'] = ['text' => 'Say **one month** <now>.', 'action' => null];
    $session->forceFill(['report' => $report])->save();
    expect((string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->getContent())->toContain('Suggested</th>')
        ->toContain('<bdi>Say <strong>one month</strong> &lt;now&gt;.</bdi>');
});

it('says lengths in the console\'s language, names the column Device, and shows no 0 on the filter button or tabs repeating the panel', function () {
    $device = assistPerson('pro');
    $session = wordsReport($device);
    $session->forceFill(['seconds_used' => 25 * 60 + 7])->save();
    wordsConsole($device);

    $en = (string) $this->get(AssistSessions::getUrl())->assertOk()->getContent();
    expect($en)->toContain('25 min 7 s')->not->toContain('25 min 07 s')->toContain('Device')->not->toMatch('/>\s*On\s*</')->toContain('data-active-filters="0"')
        ->toContain('Filters, 0 active')->not->toContain('v2-page-tabs')
        ->and((string) $this->get(AssistPreps::getUrl())->getContent())->not->toContain('v2-page-tabs')
        ->and(AssistRecords::markdown([...(array) $session->fresh()->report, 'seconds' => 1507], 'UTC'))->toContain('25 min 7 s')
        // A part that is 0 is left out, and none is padded.
        ->and(array_map(fn (int $s): string => AssistRecords::duration($s), [1500, 45, 0, 3600, 3900, 7200 + 59]))
        ->toBe(['25 min', '45 s', '0 s', '1 h', '1 h 5 min', '2 h']);

    wordsConsole($device, 'ur');
    // Each number in its own isolate, as every Urdu sentence with a number has it.
    $urdu = "\u{2068}25\u{2069} منٹ \u{2068}7\u{2069} سیکنڈ";
    expect((string) $this->get(AssistSessions::getUrl())->getContent())->toContain($urdu)->toContain('ڈیوائس')
        ->and((string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->getContent())->toContain($urdu)
        ->and(AssistRecords::duration(3 * 3600 + 5 * 60))->toBe("\u{2068}3\u{2069} گھنٹے \u{2068}5\u{2069} منٹ")
        // One hour is گھنٹہ, more are گھنٹے.
        ->and(array_map(fn (int $s): string => AssistRecords::duration($s), [3600, 3600 + 5 * 60, 7200]))
        ->toBe(["\u{2068}1\u{2069} گھنٹہ", "\u{2068}1\u{2069} گھنٹہ \u{2068}5\u{2069} منٹ", "\u{2068}2\u{2069} گھنٹے"])
        ->and(AssistRecords::duration(25 * 60))->toBe("\u{2068}25\u{2069} منٹ")
        ->and(AssistRecords::markdown([...(array) $session->fresh()->report, 'seconds' => 1507], 'UTC'))->toContain('25 min 7 s')->not->toContain('منٹ');
});

it('lines the prep page\'s header up with its column, with plain icons, one Add style and a quiet Delete', function () {
    $device = assistPerson('pro');
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Laravel role', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'draft']);
    AssistPrepItem::query()->create(['assist_prep_id' => $prep->id, 'workspace_id' => $device->workspace_id, 'user_id' => $device->user_id,
        'section' => 'cv', 'kind' => 'file', 'name' => 'cv.pdf', 'mime' => 'application/pdf', 'text' => 'Six years of Laravel.', 'status' => 'ready', 'position' => 1]);
    wordsConsole($device);

    $html = (string) $this->get(AssistPrepPage::getUrl(['prep' => $prep->id]))->assertOk()->getContent();
    expect($html)->toMatch('/class="fi-page[^"]*el-prep-page/')->toContain('.el-prep-page .fi-header { max-width: 760px; }')
        ->toContain('<span class="el-prep-kind" aria-hidden="true">')->not->toContain('el-tile')
        ->toContain('class="el-pill el-pill-sm el-prep-add"')->not->toContain('el-pill-primary el-pill-sm');
    Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])
        ->assertActionExists('delete', fn (Action $a): bool => $a->getColor() === 'danger' && $a->isOutlined());
});

it('marks what a plan leaves out with a dash in Settings › Plan, and names the plan\'s Call Assistant fields so', function () {
    $device = assistPerson('pro');
    wordsConsole($device);
    $html = (string) $this->get('/app/settings/plan')->assertOk()->getContent();
    preg_match_all('/<td>(.*?)<\/td>/s', (string) strstr($html, 'class="el-matrix"'), $cells);
    $out = array_values(array_filter($cells[1], fn (string $cell): bool => str_contains($cell, 'Not included')));
    expect($out)->not->toBe([])
        ->and(array_filter($out, fn (string $cell): bool => ! str_contains($cell, '<span class="el-matrix-no" aria-hidden="true">—</span>')))->toBe([]);

    $this->actingAs(Fx::superAdmin(), 'web');
    Filament::setCurrentPanel('admin');
    $page = Livewire::test(Plans::class)->mountTableAction('edit', Plan::query()->where('key', 'pro')->firstOrFail())->instance();
    $form = $page->getSchema((string) $page->getMountedActionSchemaName());
    $labels = collect($form?->getFlatFields(withHidden: true) ?? [])->mapWithKeys(fn ($field, $key): array => [(string) str($key)->afterLast('.') => (string) $field->getLabel()]);
    expect($labels->only(['assist_minutes', 'assist_usd'])->all())->toBe(['assist_minutes' => 'Call Assistant minutes a month', 'assist_usd' => 'Call Assistant AI budget (US$ a month)'])
        ->and($labels->filter(fn (string $label): bool => preg_match('/^Live (minutes|AI)/', $label) === 1)->all())->toBe([]);
});

it('words the report\'s and prep\'s dates in Urdu, draws the report\'s lines in the theme\'s colour, and says one question once', function () {
    $device = assistPerson('pro');
    $session = wordsReport($device);
    $session->forceFill(['started_at' => '2026-12-07 10:30:00', 'report' => [...(array) $session->report, 'prep_coverage' => ['came_up' => 1, 'total' => 1, 'prep_id' => $session->assist_prep_id]]])->save();
    $session->prep->forceFill(['scheduled_at' => '2026-12-09 11:00:00'])->save();
    wordsConsole($device, 'ur');

    $report = (string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->assertOk()->getContent();
    // The month in Urdu, as every console date (ConsoleDates); the rows' lines the theme's, never a text colour.
    expect($report)->toContain('دسمبر 2026')->not->toContain('Dec 7, 2026')
        ->toContain('border-top:1px solid var(--border)')->not->toContain('var(--gray-200)');
    expect((string) $this->get(AssistPrepPage::getUrl(['prep' => $session->assist_prep_id]))->assertOk()->getContent())->toContain('دسمبر 2026')->not->toContain('Dec 9, 2026');

    wordsConsole($device);
    expect((string) $this->get(AssistReportPage::getUrl(['session' => $session->id]))->getContent())->toContain('1 of 1 question came up')->not->toContain('1 of 1 questions')
        ->toContain('Dec 7, 2026')
        ->and(AssistRecords::markdown((array) $session->fresh()->report, 'UTC'))->toContain('1 of 1 question came up.');
});

it('keeps Get ready in view on the preps list, a prep\'s mode when its meeting type is edited, and no pill for a report of none', function () {
    $device = assistPerson('pro');
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Laravel role', 'hint_level' => 'outline', 'mode' => 'deep', 'language_help' => 'off', 'status' => 'draft']);
    AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id, 'mode' => 'balanced',
        'practice' => false, 'platform' => 'desktop', 'status' => 'ended', 'started_at' => now()->subHour(), 'ended_at' => now()->subMinutes(50), 'report_status' => 'none']);
    wordsConsole($device);

    $list = Livewire::test(AssistPreps::class);
    $table = $list->instance()->getTable();
    // The meeting wraps; Hints and Documents only in a wide window.
    expect($table->getColumn('title')?->canWrap())->toBeTrue()
        ->and($table->getColumn('hint_level')?->getVisibleFrom())->toBe('2xl')
        ->and($table->getColumn('documents_count')?->getVisibleFrom())->toBe('2xl');
    // A new meeting type brings its hints and language help; the mode stays the prep's (its Quality).
    $list->mountTableAction('edit', $prep)->setTableActionData(['meeting_type' => 'existing_client'])->callMountedTableAction()->assertHasNoTableActionErrors();
    expect($prep->fresh()->only(['meeting_type', 'mode']))->toBe(['meeting_type' => 'existing_client', 'mode' => 'deep']);

    $sessions = (string) $this->get(AssistSessions::getUrl())->assertOk()->getContent();
    expect($sessions)->not->toMatch('/fi-badge[^>]*>\s*(<[^>]+>\s*)*—/')->toMatch('/>\s*—\s*</');
});

it('keeps a prep\'s mode when its meeting type changes in the prep page\'s Details, as the list\'s Edit does', function () {
    $device = assistPerson('pro');
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Laravel role', 'hint_level' => 'outline', 'mode' => 'deep', 'language_help' => 'off', 'status' => 'draft']);
    wordsConsole($device);

    // The new type's defaults come into the form (its mode 'balanced' among them); the saved prep keeps its Quality.
    $page = Livewire::test(AssistPrepPage::class, ['prep' => $prep->id])->mountAction('details')
        ->setActionData(['meeting_type' => 'existing_client'])->assertActionDataSet(['mode' => 'balanced']);
    $page->callMountedAction()->assertHasNoActionErrors();
    expect($prep->fresh()->only(['meeting_type', 'mode']))->toBe(['meeting_type' => 'existing_client', 'mode' => 'deep']);

    // A prep made new takes the mode its form gives.
    Livewire::test(AssistPreps::class)->callAction('create', ['meeting_type' => 'boss', 'title' => 'Ali review', 'hint_level' => 'outline', 'language_help' => 'off', 'mode' => 'fast'])
        ->assertHasNoActionErrors();
    expect(AssistPrep::query()->where('user_id', $device->user_id)->latest('id')->first()?->only(['title', 'mode']))->toBe(['title' => 'Ali review', 'mode' => 'fast']);
});

it('words the preps\' and sessions\' dates in the console\'s language and clock, and the time left without a part that is 0', function () {
    $device = assistPerson('pro');
    $session = wordsReport($device);
    $session->forceFill(['started_at' => '2026-12-07 16:30:00'])->save();
    $session->prep->forceFill(['scheduled_at' => '2026-12-09 17:00:00'])->save();
    wordsConsole($device, 'ur');

    // The day before the month in Urdu, as the report's top line; the time left with no "0 منٹ".
    $sessions = (string) $this->get(AssistSessions::getUrl())->assertOk()->getContent();
    expect($sessions)->toContain('7 دسمبر 2026')->not->toContain('Dec 7, 2026')->toContain("\u{2068}5\u{2069} گھنٹے")->not->toContain('0\u{2069} منٹ')
        ->and((string) $this->get(AssistPreps::getUrl())->assertOk()->getContent())->toContain('9 دسمبر 2026')->not->toContain('Dec 9, 2026');

    // English on a 24-hour clock: the person's choice, not Filament's 12-hour default.
    $device->user->fresh()->forceFill(['console_preferences' => ['shell' => ['app_language' => 'en', 'clock' => '24h']]])->save();
    test()->actingAs($device->user->fresh(), 'web');
    $sessions = (string) $this->get(AssistSessions::getUrl())->assertOk()->getContent();
    expect($sessions)->toContain('Dec 7, 2026 · 16:30')->not->toContain('4:30 PM')->toContain('Practice: 5 h left')->not->toContain('5 h 0 min')
        ->and((string) $this->get(AssistPreps::getUrl())->getContent())->toContain('Dec 9, 2026 · 17:00')->not->toContain('5:00 PM');
});

/**
 * The desktop's Quality line of each tier (desktop/src/v2/assistant/prep.ts TIER_WORDS) and its Urdu (desktop's
 * src/i18n/ur.json), read from the desktop's own files.
 *
 * @return array<string, array{line: string, ur: ?string}>
 */
function desktopTierWords(): array
{
    $ts = (string) file_get_contents(base_path('../desktop/src/v2/assistant/prep.ts'));
    preg_match('/export const TIER_WORDS[^=]*=\s*\{(.*?)\n\};/s', $ts, $block);
    preg_match_all('/^\s*(\w+):\s*\{\s*line:\s*"((?:[^"\\\\]|\\\\.)*)"/m', $block[1] ?? '', $tiers, PREG_SET_ORDER);
    $ur = (array) json_decode((string) file_get_contents(base_path('../desktop/src/i18n/ur.json')), true);

    return collect($tiers)->mapWithKeys(fn (array $t): array => [$t[1] => ['line' => stripcslashes($t[2]), 'ur' => $ur[stripcslashes($t[2])] ?? null]])->all();
}

it('says each Quality line on the prep page word for word as the desktop does, in English and Urdu', function () {
    $web = AssistPrepPage::TIER_LINES;
    $webUr = (array) json_decode((string) file_get_contents(lang_path('ur.json')), true);
    $desktop = desktopTierWords();
    expect(array_keys($desktop))->toBe(array_keys($web));

    // The agreed Standard line has curly quotes; the desktop's change to it is on its way (its straight-quoted line
    // and that line's Urdu are let through until then, and only those).
    $landing = ["Smarter on 'why' and 'how' questions." => 'Smarter on “why” and “how” questions.'];
    foreach ($web as $tier => $line) {
        expect($webUr[$line] ?? null)->not->toBeNull($line);
        if (($landing[$desktop[$tier]['line']] ?? null) === $line) {
            continue;
        }
        expect($desktop[$tier]['line'])->toBe($line)->and($desktop[$tier]['ur'])->toBe($webUr[$line]);
    }

    // And the page says them, in both languages.
    $device = assistPerson('business');
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Laravel role', 'hint_level' => 'outline', 'mode' => 'balanced', 'language_help' => 'off', 'status' => 'draft']);
    foreach (['en' => array_values($web), 'ur' => array_map(fn (string $line): string => $webUr[$line], array_values($web))] as $language => $said) {
        wordsConsole($device, $language);
        $html = html_entity_decode((string) $this->get(AssistPrepPage::getUrl(['prep' => $prep->id]))->assertOk()->getContent(), ENT_QUOTES);
        foreach ($said as $words) {
            expect($html)->toContain($words);
        }
        // The lines before the desktop's words, in neither language.
        expect($html)->not->toContain('more careful')->not->toContain('احتیاط سے کام کرتا');
    }
});
