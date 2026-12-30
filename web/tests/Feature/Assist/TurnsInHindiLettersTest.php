<?php

declare(strict_types=1);

use App\Filament\Pages\LiveAssist\AssistReportPage;
use App\Jobs\MakeAssistReportJob;
use App\Models\AccountExport;
use App\Models\AssistTurn;
use App\Models\User;
use App\Services\Accounts\AccountExporter;
use App\Services\Assist\AssistTransport;
use App\Services\Assist\Http\CallNotes;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Support\HindiLetters;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * An engine that takes Urdu for Hindi writes a call's lines in Hindi letters. The app shows them in Urdu letters while the
 * call runs; what the server keeps, answers, reports and gives out again is in Urdu letters too, at both doors a line comes
 * through: the live messages, and the lines the app sends by itself.
 */

beforeEach(function () {
    assistRelaySetUp();
    app(SettingsRepository::class)->set('assist.connection', AssistTransport::SHARED);
});

/** @return array<string, string> the kept lines of a session, by the app's own number for each */
function keptTurns(string $id): array
{
    return AssistTurn::query()->where('assist_session_id', $id)->orderBy('id')->get()->mapWithKeys(fn (AssistTurn $t): array => [$t->client_ref => $t->text])->all();
}

/** A line of a call as the live message sends it. */
function hindiTurn(string $ref, string $text, string $who = 'other'): array
{
    return ['type' => 'turn_final', 'turn_id' => $ref, 'channel' => $who, 'text' => $text, 'language' => 'ur', 'start_ms' => 1000, 'end_ms' => 4000];
}

it('keeps a line of the live messages in Urdu letters, whoever said it', function () {
    fakeAssistModels();
    [$api, $id] = httpSession($this);

    assistLive($api, $id, hindiTurn('o-1', ' आप की तनख्वाह कितनी होगी? '));
    assistLive($api, $id, hindiTurn('m-1', 'जी, पचास हज़ार रुपये महीना।', 'me'));
    assistLive($api, $id, hindiTurn('o-2', 'Meeting ५ बजे, ok?'));

    expect(keptTurns($id))->toBe(['o-1' => 'آپ کی تنکھواہ کتنی ہوگی?', 'm-1' => 'جی, پچاس ہزار روپے مہینا۔', 'o-2' => 'Meeting 5 بجے, ok?']);
});

it('asks the model in Urdu letters', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this);

    assistLive($api, $id, hindiTurn('m-1', 'मैं एक महीने बाद आ सकता हूँ।', 'me'));
    assistLive($api, $id, hindiTurn('o-1', 'पचास हज़ार रुपये महीना ठीक नहीं है?'));

    $prompt = $models->requests[0]->prompt->text();
    expect($prompt)->toContain('پچاس ہزار روپے مہینا ٹھیک نہیں ہے?')->toContain('میں ایک مہینے')
        ->and(HindiLetters::has($prompt))->toBeFalse();
});

it('takes a short "yes" or "fine" in Hindi letters for what it is, and asks no model', function (string $said) {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this);

    assistLive($api, $id, hindiTurn('o-1', $said));

    expect($models->requests)->toBe([])->and(keptTurns($id))->toHaveCount(1);
})->with(['अच्छा', 'जी हाँ', 'ठीक है', 'हाँ, अच्छा।']);

it('keeps the lines the app sends by itself in Urdu letters, once each', function () {
    [$api, $id] = httpSession($this, 'pro', ['platform' => 'android', 'practice' => true]);
    $lines = ['turns' => [
        ['client_ref' => 't1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 4000, 'text' => 'आप कब से काम शुरू कर सकते हैं?', 'language' => 'ur', 'is_question' => true],
        ['client_ref' => 't2', 'channel' => 'me', 'start_ms' => 5000, 'end_ms' => 9000, 'text' => 'पाँच मई से पहले नहीं।'],
        ['client_ref' => 't3', 'channel' => 'me', 'start_ms' => 9000, 'end_ms' => 9500, 'text' => 'That is fine.'],
    ]];

    $api->postJson("/api/assist/sessions/{$id}/turns", $lines)->assertOk()->assertExactJson(['accepted' => 3]);
    $api->postJson("/api/assist/sessions/{$id}/turns", $lines)->assertOk()->assertExactJson(['accepted' => 0]);

    expect(keptTurns($id))->toBe(['t1' => 'آپ کب سے کام شرو کر سکتے ہیں?', 't2' => 'پانچ مئی سے پہلے نہیں۔', 't3' => 'That is fine.'])
        ->and(AssistTurn::query()->where('client_ref', 't1')->sole()->is_question)->toBeTrue();
});

it('shows no Hindi letter in the report, in an answer about the call, or in what the models read for them', function () {
    $report = fakeAssistReportAi();
    $ask = fakeAssistAskAi();
    [$api, $id] = httpSession($this, 'pro', ['platform' => 'android', 'practice' => true]);
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [
        ['client_ref' => 'pq-a-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 4000, 'text' => 'आप की तनख्वाह कितनी होगी?', 'is_question' => true],
        ['client_ref' => 'm-1', 'channel' => 'me', 'start_ms' => 5000, 'end_ms' => 9000, 'text' => 'पचास हज़ार रुपये महीना।'],
    ]])->assertOk();

    $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
    $shown = $api->getJson("/api/assist/sessions/{$id}/report")->assertOk()->json();
    $answer = $api->postJson("/api/assist/sessions/{$id}/ask", ['question' => 'What did I ask for?'])->assertOk()->json();

    expect($shown['qa'][0])->toMatchArray(['question' => 'آپ کی تنکھواہ کتنی ہوگی?', 'answer' => 'پچاس ہزار روپے مہینا۔'])
        ->and(array_column($answer['citations'], 'text'))->toBe(['آپ کی تنکھواہ کتنی ہوگی?', 'پچاس ہزار روپے مہینا۔']);
    foreach ([$shown, $answer, $report->inputs, $ask->inputs] as $seen) {
        expect(HindiLetters::has((string) json_encode($seen, JSON_UNESCAPED_UNICODE)))->toBeFalse();
    }
});

it('leaves a line without Hindi letters as it was sent, at both doors', function (string $said) {
    fakeAssistModels();
    [$api, $id] = httpSession($this);

    assistLive($api, $id, hindiTurn('m-1', $said, 'me'));
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 't1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 1, 'text' => $said]]])->assertOk();

    expect(keptTurns($id))->toBe(['m-1' => $said, 't1' => $said]);
})->with(['No, not before 6:30, Rs. 500.', 'نہیں، پانچ ہزار روپے۔', 'لا، خمسة آلاف ريال ١٢٣', 'Nahi, paanch hazaar rupay.']);

it('takes a line as long as before, counted as it was sent, and keeps all of it', function () {
    fakeAssistModels();
    [$api, $id] = httpSession($this);
    $longest = rtrim(str_repeat('खाना ', 800)); // 3,999 letters as sent, more in Urdu letters

    $events = assistLive($api, $id, hindiTurn('m-1', $longest, 'me'));
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 't1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 1, 'text' => $longest]]])->assertOk();
    $tooLong = assistLive($api, $id, hindiTurn('m-2', str_repeat('क', 4001), 'me'));

    expect(assistNames($events))->toBe(['end'])->and(keptTurns($id))->toBe(['m-1' => rtrim(str_repeat('کھانا ', 800)), 't1' => rtrim(str_repeat('کھانا ', 800))])
        ->and($tooLong[0]['data']['code'])->toBe('bad_message');
});

it('refuses a live line of which nothing is left to read, as it refuses an empty one', function () {
    [$api, $id] = httpSession($this);

    expect(assistLive($api, $id, hindiTurn('o-1', "\u{093C}"))[0]['data']['code'])->toBe('bad_message')->and(keptTurns($id))->toBe([]);
});

/*
 * "नो" may be "no" or nine, "सो" a hundred or asleep. Where the words beside such a word do not tell, a kept line says so
 * itself, "[?word]", and everything that reads the line gives it on.
 */

it('marks a word of several meanings in a line it keeps, at both doors, and nothing else', function (string $said, string $kept) {
    fakeAssistModels();
    [$api, $id] = httpSession($this);

    assistLive($api, $id, hindiTurn('m-1', $said, 'me'));
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 't1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 1, 'text' => $said]]])->assertOk();

    expect(keptTurns($id))->toBe(['m-1' => $kept, 't1' => $kept]);
})->with([
    'nine people, or no people' => ['कल नो लोग आएंगे।', 'کل [?نو] لوگ آئےنگے۔'],
    'a "no"' => ['नो, पाँच हज़ार रुपये।', '[?no], پانچ ہزار روپے۔'],
    'nine o\'clock' => ['मीटिंग नो बजे है।', 'میٹنگ نو بجے ہے۔'],
    'no problem' => ['नो प्रॉब्लम, ज़रूर।', 'no پروبلم, زرور۔'],
]);

it('answers a line with such a mark as it answers one without: once, and with the prepared answer', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this);
    assistLive($api, $id, ['type' => 'context_update', 'prep' => ['pack' => 'x', 'questions' => [['q' => 'ویب سائٹ میں نو پیج کتنے کے ہیں', 'answer' => 'PREPARED', 'type' => 'duty']]]]);

    $events = assistLive($api, $id, hindiTurn('o-1', 'ویب سائٹ میں नो पेज کتنے کے ہیں'));
    $said = implode('', array_map(static fn (array $event): string => (string) json_encode($event['data']), $events));
    $question = $models->requests[0]->prompt->text();

    expect($said)->toContain('PREPARED')->and($models->requests)->toHaveCount(1)->and($question)->toContain('ویب سائٹ میں [?نو] پیج کتنے کے ہیں');
});

it('gives the mark on to the notes, the hints, the report, an answer about the call, its page and the person\'s own copy', function () {
    Queue::fake();
    Storage::fake('recordings');
    $models = fakeAssistModels();
    $report = fakeAssistReportAi();
    $ask = fakeAssistAskAi();
    [$api, $id] = httpSession($this);
    [$asked, $answered] = ['آپ کی [?نو] پیج کی ویبسائٹ کب بنیگی?', '[?no], [?سو] لوگ آئےنگے۔'];
    assistLive($api, $id, ['type' => 'context_update', 'settings' => ['assist' => 'paused']]);
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 'o-1', 'channel' => 'other', 'start_ms' => 1000, 'end_ms' => 2000, 'text' => 'आप की नो पेज की वेबसाइट कब बनेगी?', 'is_question' => true]]])->assertOk();
    assistLive($api, $id, ['type' => 'turn_final', 'turn_id' => 'm-1', 'channel' => 'me', 'text' => 'नो, सो लोग आएंगे।', 'language' => 'ur', 'start_ms' => 5000, 'end_ms' => 9000]);

    // The facts of the call, and a hint: both read every kept line.
    app(CallNotes::class)->facts($id);
    assistLive($api, $id, ['type' => 'help_now', 'turn_id' => 'o-1']);
    expect($models->requests)->toHaveCount(2);
    foreach ($models->requests as $request) {
        expect($request->prompt->text())->toContain($asked)->toContain($answered);
    }

    // What is made of it after the call.
    $session = assistSessionOf($id);
    $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();
    (new MakeAssistReportJob($session->id))->handle();
    $shown = $api->getJson("/api/assist/sessions/{$id}/report")->assertOk()->json();
    $answer = $api->postJson("/api/assist/sessions/{$id}/ask", ['question' => 'How many pages?'])->assertOk()->json();
    expect($shown['qa'][0])->toMatchArray(['question' => $asked, 'answer' => $answered])
        ->and((string) json_encode($report->inputs, JSON_UNESCAPED_UNICODE))->toContain($asked)->toContain($answered)
        ->and(array_column($answer['citations'], 'text'))->toBe([$asked, $answered])
        ->and(array_column($ask->inputs[0]['lines'], 'text'))->toBe([$asked, $answered]);

    // Its page in the console, and the copy of everything that is theirs.
    $user = User::query()->findOrFail($session->user_id);
    Filament::setCurrentPanel('app');
    $this->actingAs($user, 'web');
    Livewire::test(AssistReportPage::class, ['session' => $id])->assertActionVisible('ask')->assertSee($asked)->assertSee($answered);
    expect(ownCopyOfCalls($user))->toContain($asked)->toContain($answered);
});

/** The calls in the export of [$user]'s account, as the file says them. */
function ownCopyOfCalls(User $user): string
{
    $export = AccountExport::query()->create(['user_id' => $user->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = (string) tempnam(sys_get_temp_dir(), 'zip');
    app(RecordingFiles::class)->decryptToFile((string) $export->fresh()->path, $path, $export->id);
    $zip = new ZipArchive;
    $zip->open($path);
    $said = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $said .= str_starts_with((string) $zip->getNameIndex($i), 'live-assist/sessions/') ? (string) $zip->getFromIndex($i) : '';
    }
    $zip->close();
    @unlink($path);

    return $said;
}

it('keeps the mark in Practice: in the questions asked before, in the answer it speaks about and in the earlier one', function () {
    $models = fakeAssistModels();
    [$api, $id] = httpSession($this, 'free', ['practice' => true, 'mode' => 'fast']);
    $feedback = static fn (): string => (string) json_encode(['good' => 'Clear.', 'tip' => 'Add a result.', 'better_answer' => 'Nine pages.', 'english_fix' => null]);

    // A question the app sent by itself is among those that were asked before.
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 'a-1', 'channel' => 'other', 'start_ms' => 0, 'end_ms' => 1, 'text' => 'क्या नो पेज काफ़ी हैं?', 'is_question' => true]]])->assertOk();
    $models->on('claude-haiku-5-5', ['How many pages did you build?']);
    $question = assistLive($api, $id, ['type' => 'practice_next'])[0]['data'];
    expect($question['text'])->toBe('How many pages did you build?')->and($models->requests[0]->prompt->text())->toContain('- کیا [?نو] پیج کافی ہیں?');

    // Three words, as many as it has without the mark.
    assistLive($api, $id, hindiTurn('m-1', 'नो पेज बनाए', 'me'));
    $models->on('claude-haiku-5-5', [$feedback()]);
    expect(assistLive($api, $id, ['type' => 'practice_answered'])[0]['data'])->toMatchArray(['attempt' => 1, 'words' => 3])
        ->and(end($models->requests)->prompt->text())->toContain("## Me's answer\n[?نو] پیج بنائے")->toContain('How many pages did you build?');

    assistLive($api, $id, ['type' => 'practice_retry']);
    $this->travel(2)->seconds();
    assistLive($api, $id, hindiTurn('m-2', 'सो पेज', 'me'));
    $models->on('claude-haiku-5-5', [$feedback()]);
    assistLive($api, $id, ['type' => 'practice_answered']);
    expect(end($models->requests)->prompt->text())->toContain("## Me's earlier attempt\n[?نو] پیج بنائے")->toContain("## Me's answer\n[?سو] پیج");
});

it('closes a mark that the end of a quoted line goes through', function () {
    fakeAssistAskAi(['answer' => 'Yes.', 'lines' => [1]]);
    [$api, $id] = httpSession($this);
    $before = str_repeat('a', 290).' ';
    $api->postJson("/api/assist/sessions/{$id}/turns", ['turns' => [['client_ref' => 't1', 'channel' => 'me', 'start_ms' => 0, 'end_ms' => 1, 'text' => $before.'कितने रु लगे']]])->assertOk();
    $api->postJson("/api/assist/sessions/{$id}/end")->assertOk();

    $quoted = $api->postJson("/api/assist/sessions/{$id}/ask", ['question' => 'How much?'])->assertOk()->json('citations.0.text');

    expect($quoted)->toBe($before.'کتنے [?ر]')->and(mb_strlen($quoted))->toBeLessThanOrEqual(300);
});
