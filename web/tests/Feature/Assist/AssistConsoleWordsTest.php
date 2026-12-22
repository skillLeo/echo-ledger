<?php

declare(strict_types=1);

use App\Filament\Pages\LiveAssist\AssistPrepPage;
use App\Filament\Pages\LiveAssist\AssistPreps;
use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Filament\Pages\LiveAssist\AssistSessions;
use App\Filament\Pages\LiveAssist\AssistSettings;
use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Models\Device;
use App\Services\Assist\AssistDefaults;
use App\Services\Assist\AssistRecords;
use App\Services\InterfaceFlags;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

/*
 * The console's Call Assistant pages in the apps' words (launch polish): the meeting types as the apps name them (D4),
 * no old speed mode anywhere (the report's top line, the lists, the settings), and a report and a prep that read right
 * to left in Urdu: each list item and table cell in its own direction, numbers that read "1.", no said → better arrow,
 * the intro in a plain grey box and an empty box in the page's direction.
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

/** An interview prep of [$device]'s person and an ended call from it with its report: two questions, the second weak. */
function wordsReport(Device $device): AssistSession
{
    fakeAssistReportAi();
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'meeting_type' => 'interview',
        'title' => 'Laravel role', 'hint_level' => 'outline', 'mode' => 'balanced', 'language_help' => 'off', 'status' => 'draft']);
    $session = AssistSession::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'assist_prep_id' => $prep->id, 'mode' => 'balanced', 'practice' => false, 'platform' => 'desktop', 'status' => 'active', 'started_at' => now()->subMinutes(25)]);
    foreach ([['o-1', 'other', 0, 2000, 'When can you start?', true], ['m-1', 'me', 2500, 9000, 'In one month.', false],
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
        ->toContain('<thead><tr style="text-align:start">');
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
