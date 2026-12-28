<?php

declare(strict_types=1);

use App\Enums\SessionStatus;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\AssistSuggestion;
use App\Models\AssistTurn;
use App\Models\CaptureSession;
use App\Models\Device;
use App\Services\Assist\AssistReport;
use Illuminate\Support\Carbon;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/assist_helpers.php';

uses(ApiClient::class);

/*
 * A Call Assistant session holds its own call alone. Computer apps up to 2.3.1 sent the first words of the next call
 * into the session of the call before, while its files were still being written, and all of a call that took over from a
 * voice note. Such lines stay stored, and nothing made from the session uses them: not the report, its follow-up
 * message and the project's memory (all written from what the model reads), nor an answer to a question about it.
 *
 * Here "A" says OWN words and "B", the next call, says OTHER words. Times are seconds.
 */

beforeEach(function (): void {
    assistRelaySetUp();
    Carbon::setTestNow('2026-12-01 09:00:00');
});

afterEach(fn () => Carbon::setTestNow());

/** The second [$seconds] after 09:00:00, when recording A began. */
function ownAt(int $seconds): Carbon
{
    return Carbon::parse('2026-12-01 09:00:00')->addSeconds($seconds);
}

/** A running session of [$device]'s on recording A, with a prep of a project. */
function ownSession(Device $device, string $platform = 'desktop', bool $practice = false): AssistSession
{
    $prep = AssistPrep::query()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'client_id' => Fx::client($device->user, 'Acme')->id,
        'meeting_type' => 'existing_client', 'title' => 'Acme check-in', 'hint_level' => 'outline', 'mode' => 'fast', 'language_help' => 'off', 'status' => 'done']);

    return AssistSession::query()->withoutGlobalScopes()->create(['workspace_id' => $device->workspace_id, 'user_id' => $device->user_id, 'device_id' => $device->id,
        'assist_prep_id' => $practice ? null : $prep->id, 'capture_session_id' => $practice ? null : ownRecording($device, 0, 0)->id, 'mode' => 'fast', 'plan' => 'pro',
        'practice' => $practice, 'platform' => $platform, 'status' => 'active', 'started_at' => ownAt(1)]);
}

/** A recording of [$device]'s that began at [$began]; the server heard of it at [$opened]. */
function ownRecording(Device $device, int $began, int $opened): CaptureSession
{
    $recording = Fx::session($device->user, $device, ['status' => SessionStatus::Recording, 'started_at' => ownAt($began), 'ended_at' => null, 'duration_ms' => null]);
    $recording->forceFill(['created_at' => ownAt($opened)])->saveQuietly();

    return $recording;
}

/**
 * Lines of the recording that began at [$clock], each [from, to, seconds until it came]: both sides in turn, stored in
 * the order given here.
 *
 * @param  list<array{0: int, 1: int, 2: int}>  $lines
 */
function ownLines(AssistSession $session, string $words, int $clock, array $lines): void
{
    foreach ($lines as [$from, $to, $late]) {
        $n = AssistTurn::query()->count() + 1;
        $turn = new AssistTurn(['assist_session_id' => $session->id, 'client_ref' => ($n % 2 ? 'o-' : 'm-').$n, 'channel' => $n % 2 ? 'other' : 'me',
            'start_ms' => $from * 1000, 'end_ms' => $to * 1000, 'text' => "{$words} line at {$from}?", 'is_question' => $n % 2 === 1]);
        $turn->forceFill(['created_at' => ownAt($clock + $to + $late)])->save();
    }
}

/** @return list<array{0: int, 1: int, 2: int}> a line every 10 seconds from [$from] to [$to], each a few seconds late */
function ownTalk(int $from, int $to): array
{
    return array_map(fn (int $s): array => [$s, $s + 8, 1 + intdiv($s, 10) % 5], range($from, $to - 10, 10));
}

/** Ends [$session] at [$at] through the app's own request and gives what the model read, or null when it read nothing. */
function ownEnd(object $api, AssistSession $session, int $at): ?array
{
    $ai = fakeAssistReportAi();
    Carbon::setTestNow(ownAt($at));
    $api->postJson("/api/assist/sessions/{$session->id}/end")->assertOk();

    return $ai->inputs[0] ?? null;
}

/** Everything of [$session] that a person can read, or the model read, as one text. */
function ownText(AssistSession $session, ?array $input): string
{
    return (string) json_encode([$input, $session->fresh()->report], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}

it('leaves out the next call\'s first words that came while the files of a long call were written', function (bool $isKept) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    if ($isKept) {
        ownRecording($device, 1804, 1805);
    }
    ownLines($session, 'OWN', 0, ownTalk(0, 1800));
    ownLines($session, 'OTHER', 1804, [[1, 4, 2], [5, 9, 2]]);

    $input = ownEnd($this->api(Fx::token($device)), $session, 1816);
    $report = $session->fresh()->report;

    expect(ownText($session, $input))->not->toContain('OTHER')
        ->and($input['transcript'])->toHaveCount(180)
        ->and($report['turns'])->toBe(180)
        ->and($report['qa'][0]['question'])->toBe('OWN line at 0?')
        // Kept as they came, only not used.
        ->and($session->turns()->count())->toBe(182);
})->with(['the server knows the next recording' => true, 'it was deleted for good since' => false]);

it('leaves out the next call after a short note whose only line came slowly', function (int $late, int $opened) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 10, $opened);
    ownLines($session, 'OWN', 0, [[1, 9, $late]]);
    ownLines($session, 'OTHER', 10, ownTalk(10, 600));

    $input = ownEnd($this->api(Fx::token($device)), $session, 620);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($session->fresh()->report['turns'])->toBe($opened > 9 + $late ? 1 : 0);
})->with(['2 seconds' => [2, 16], '6 seconds' => [6, 16], '7 seconds, known only then' => [7, 17], '20 seconds, after the next call was known' => [20, 16]]);

it('leaves out the next call although every line of its own came half a minute late', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 303, 305);
    ownLines($session, 'OWN', 0, array_map(fn (array $line): array => [$line[0], $line[1], 29], ownTalk(0, 260)));
    ownLines($session, 'OTHER', 303, ownTalk(0, 900));

    $input = ownEnd($this->api(Fx::token($device)), $session, 1210);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(26);
});

it('leaves out the next call after a call of only 40 seconds', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 43, 44);
    ownLines($session, 'OWN', 0, ownTalk(0, 40));
    ownLines($session, 'OTHER', 43, [[1, 4, 2], [5, 9, 2]]);

    $input = ownEnd($this->api(Fx::token($device)), $session, 56);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(4);
});

it('leaves out all of a call that took over from a voice note, also past the length of the note', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 301, 302);
    ownLines($session, 'OWN', 0, ownTalk(0, 300));
    ownLines($session, 'OTHER', 301, ownTalk(0, 1200));

    $input = ownEnd($this->api(Fx::token($device)), $session, 1510);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(30);
});

it('uses nothing when only the next call was heard: nothing was said in its own', function (int $ahead) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    CaptureSession::query()->withoutGlobalScopes()->whereKey($session->capture_session_id)->update(['started_at' => ownAt($ahead)]);
    ownRecording($device, 20 + $ahead, 21);
    ownLines($session, 'OTHER', 20, ownTalk(0, 60));

    $input = ownEnd($this->api(Fx::token($device)), $session, 90);

    expect($input)->toBeNull()
        ->and(ownText($session, null))->not->toContain('OTHER')
        ->and($session->fresh()->report)->toMatchArray(['turns' => 0, 'qa' => [], 'action_items' => [], 'follow_up' => null]);
})->with(['the computer\'s clock is right' => 0, 'it is 3 minutes ahead' => 180, 'it is 3 minutes behind' => -180]);

it('leaves out the summary, the facts and the hints that were written since the next call spoke', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    ownLines($session, 'OTHER', 604, [[1, 4, 2], [5, 9, 2]]);
    $session->forceFill(['summary' => 'OTHER summary', 'summary_at' => ownAt(611), 'facts' => ['OTHER fact'], 'facts_at' => ownAt(612)])->save();
    foreach ([['s-own', 'o-1', 'OWN hint', 12], ['s-other', 'o-61', 'OTHER hint', 611], ['s-asked', null, 'OTHER asked by hand', 613]] as [$id, $turn, $text, $at]) {
        (new AssistSuggestion(['assist_session_id' => $session->id, 'suggestion_id' => $id, 'turn_id' => $turn, 'kind' => 'answer', 'mode' => 'fast', 'text' => $text]))
            ->forceFill(['created_at' => ownAt($at)])->save();
    }

    $input = ownEnd($this->api(Fx::token($device)), $session, 616);
    $report = $session->fresh()->report;

    expect(ownText($session, $input))->not->toContain('OTHER')
        ->and($input)->toMatchArray(['facts' => [], 'running_summary' => null])
        ->and($report)->toMatchArray(['facts' => [], 'running_summary' => null])
        ->and(array_column($report['suggestions'], 'id'))->toBe(['s-own'])
        ->and($report['qa'][0]['hint']['text'])->toBe('OWN hint');
});

it('leaves out the next call when the computer\'s clock was set between the two', function (int $ahead, int $long, bool $isOver = false) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, $long + 3 + $ahead, $long + 5)->forceFill(['ended_at' => $isOver ? ownAt($long + 905 + $ahead) : null])->saveQuietly();
    ownLines($session, 'OWN', 0, ownTalk(0, $long));
    ownLines($session, 'OTHER', $long + 3, ownTalk(0, 900));
    $session->forceFill(['summary' => 'OTHER summary', 'summary_at' => ownAt($long + 500), 'facts' => ['OTHER fact'], 'facts_at' => ownAt($long + 500)])->save();

    $input = ownEnd($this->api(Fx::token($device)), $session, $long + 910);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(intdiv($long, 10));
})->with(['an hour ahead' => [3600, 600], 'five minutes back' => [-300, 600], 'an hour back' => [-3600, 600], 'an hour back, after a call of 40 seconds' => [-3600, 40],
    'an hour back, and the next call is over too' => [-3600, 600, true], 'an hour back, after 40 seconds, and the next call is over too' => [-3600, 40, true]]);

it('leaves out the next call, over on a clock that was set back, also when a third one has begun since', function (int $third) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 43 - 3600, 45)->forceFill(['ended_at' => ownAt(945 - 3600)])->saveQuietly();
    ownRecording($device, 1000 + $third, 1002);
    ownLines($session, 'OWN', 0, ownTalk(0, 40));
    ownLines($session, 'OTHER', 43, ownTalk(0, 900));
    ownLines($session, 'OTHER', 1000, ownTalk(0, 100));
    $session->forceFill(['summary' => 'OTHER summary', 'summary_at' => ownAt(500), 'facts' => ['OTHER fact'], 'facts_at' => ownAt(500)])->save();

    $input = ownEnd($this->api(Fx::token($device)), $session, 1110);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(4);
})->with(['the clock is right again' => [0], 'the clock is still wrong' => [-3600]]);

it('leaves out the next call when the recording of its own call is gone', function (int $ahead, int $opened, bool $isOver) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    $session->forceFill(['capture_session_id' => null])->save();
    ownRecording($device, 43 + $ahead, 43 + $opened)->forceFill(['ended_at' => $isOver ? ownAt(943 + $ahead) : null])->saveQuietly();
    ownLines($session, 'OWN', 0, ownTalk(0, 40));
    ownLines($session, 'OTHER', 43, ownTalk($opened, 900));

    $input = ownEnd($this->api(Fx::token($device)), $session, 950);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(4);
})->with(['the clock is right' => [0, 1, false], 'its captions opened 5 minutes late' => [0, 300, false], 'also on a clock that stands ahead' => [180, 300, false], 'on a clock an hour back, and it is over' => [-3600, 1, true]]);

it('leaves out the next call, whose captions opened late, on a clock that was set ahead after the first call', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 603 + 180, 903);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    ownLines($session, 'OTHER', 603, ownTalk(300, 900));

    $input = ownEnd($this->api(Fx::token($device)), $session, 1510);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(60);
});

it('leaves out the next call, whose captions opened late, when nothing of its own was heard before', function (int $ahead, int $known) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    // Its own captions opened after 500 seconds, on a computer whose clock stands ahead.
    CaptureSession::query()->withoutGlobalScopes()->whereKey($session->capture_session_id)->firstOrFail()->forceFill(['created_at' => ownAt(500), 'started_at' => ownAt($ahead)])->save();
    $session->forceFill(['started_at' => ownAt(500)])->save();
    ownRecording($device, 603 + $ahead, $known);
    ownLines($session, 'OTHER', 603, ownTalk($known - 603, 600));

    $input = ownEnd($this->api(Fx::token($device)), $session, 1210);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($session->fresh()->report['turns'])->toBe(0);
})->with(['the clock is right' => [0, 903], 'three minutes ahead' => [180, 663]]);

it('leaves out the next call, whose captions opened late, after a voice note that was paused before its captions opened', function (int $opened, int $ahead) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    // Paused for 5 minutes, then Call Assistant and with it the captions at 400: the lines' clock leaves the pause out.
    CaptureSession::query()->withoutGlobalScopes()->whereKey($session->capture_session_id)->firstOrFail()->forceFill(['created_at' => ownAt(400), 'started_at' => ownAt($ahead)])->save();
    $session->forceFill(['started_at' => ownAt(400)])->save();
    ownRecording($device, 900 + $ahead, 900 + $opened);
    ownLines($session, 'OWN', 300, ownTalk(100, 590));
    ownLines($session, 'OTHER', 900, ownTalk($opened, 900));

    $input = ownEnd($this->api(Fx::token($device)), $session, 1810);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(49);
})->with([[2, 0], [40, 0], [100, 0], [300, 0], [40, 180], [300, 180]]);

it('leaves out what was written since the next call was known, also when no line of it was stored or it came late', function (array $lines) {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 603, 605);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    ownLines($session, 'OTHER', 603, $lines);
    $session->forceFill(['summary' => 'OTHER summary', 'summary_at' => ownAt(614), 'facts' => ['OTHER fact'], 'facts_at' => ownAt(615)])->save();
    (new AssistSuggestion(['assist_session_id' => $session->id, 'suggestion_id' => 's-half', 'turn_id' => 'o-half', 'kind' => 'answer', 'mode' => 'fast', 'text' => 'OTHER hint']))
        ->forceFill(['created_at' => ownAt(610)])->save();

    $input = ownEnd($this->api(Fx::token($device)), $session, 640);

    expect(ownText($session, $input))->not->toContain('OTHER')->and($input['transcript'])->toHaveCount(60);
})->with(['no line' => [[]], 'a line 20 seconds late' => [[[1, 4, 20]]]]);

it('leaves out the next call also when the session of an app that went silent is ended back in time', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    // Its last token ran out before the next call began; the words went on, and only the next start ended it.
    $session->forceFill(['last_token_at' => ownAt(10)])->save();
    ownRecording($device, 1003, 1005);
    ownLines($session, 'OWN', 0, ownTalk(0, 900));
    ownLines($session, 'OTHER', 1003, ownTalk(0, 300));
    $session->forceFill(['summary' => 'OTHER summary', 'summary_at' => ownAt(1100), 'facts' => ['OTHER fact'], 'facts_at' => ownAt(1100)])->save();
    (new AssistSuggestion(['assist_session_id' => $session->id, 'suggestion_id' => 's-late', 'turn_id' => 'o-late', 'kind' => 'answer', 'mode' => 'fast', 'text' => 'OTHER hint']))
        ->forceFill(['created_at' => ownAt(1100)])->save();
    $ai = fakeAssistReportAi();
    Carbon::setTestNow(ownAt(3000));
    $this->api(Fx::token($device))->postJson('/api/assist/sessions', ['mode' => 'fast', 'practice' => true, 'platform' => 'desktop']);

    expect($session->fresh()->ended_at?->equalTo(ownAt(910)))->toBeTrue()
        ->and(ownText($session, $ai->inputs[0] ?? null))->not->toContain('OTHER')
        ->and($ai->inputs[0]['transcript'])->toHaveCount(90);
});

it('uses every line when an older recording is sent as the call begins and one side opens late', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, -600, 5)->forceFill(['ended_at' => ownAt(-30)])->saveQuietly();
    ownLines($session, 'OWN', 0, [[0, 3, 3], [6, 8, 2], [10, 13, 2], [2, 5, 10], [8, 9, 7], ...ownTalk(23, 503)]);

    expect(ownEnd($this->api(Fx::token($device)), $session, 510)['transcript'])->toHaveCount(5 + 48);
});

it('keeps the report made before when a last line came after it and nothing of another call is there', function () {
    config(['assist.report.max_runs' => 0]);
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 4000, 4001);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    $session->forceFill(['status' => 'ended', 'ended_at' => ownAt(620)])->save();

    $report = app(AssistReport::class)->make($session->fresh(), ['turns' => 59, 'ai' => ['status' => 'ready', 'model' => 'a-model', 'runs' => 1], 'suggestions' => [['id' => 's']],
        'running_summary' => 'OWN words', 'facts' => ['OWN fact'], 'memory_added' => 0, 'summary' => 'OWN summary']);

    expect($report['summary'])->toBe('OWN summary');
});

it('does not take over a report made before from the next call\'s facts, when no line of it was stored', function () {
    config(['assist.report.max_runs' => 0]);
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownRecording($device, 603, 605);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    $session->forceFill(['status' => 'ended', 'ended_at' => ownAt(620), 'facts' => ['OTHER fact'], 'facts_at' => ownAt(615)])->save();
    $made = fn (array $report): array => app(AssistReport::class)->make($session->fresh(), ['turns' => 60, 'ai' => ['status' => 'ready', 'model' => 'a-model', 'runs' => 1], 'suggestions' => [], 'running_summary' => null, 'memory_added' => 0, ...$report]);

    expect(json_encode($made(['summary' => 'OTHER summary', 'facts' => ['OTHER fact']]), JSON_THROW_ON_ERROR))->not->toContain('OTHER')
        ->and(json_encode($made(['summary' => 'OTHER summary', 'facts' => [], 'suggestions' => [['id' => 's-half', 'text' => 'OTHER hint']]]), JSON_THROW_ON_ERROR))->not->toContain('OTHER')
        // One that this guard made stays, when the AI cannot be asked again.
        ->and($made(['summary' => 'OWN summary', 'facts' => []])['summary'])->toBe('OWN summary');
});

it('keeps the summary and the facts written before the next call spoke', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    ownLines($session, 'OTHER', 604, [[1, 4, 2]]);
    $session->forceFill(['summary' => 'OWN summary', 'summary_at' => ownAt(540), 'facts' => ['OWN fact'], 'facts_at' => ownAt(580)])->save();

    expect(ownEnd($this->api(Fx::token($device)), $session, 616))->toMatchArray(['facts' => ['OWN fact'], 'running_summary' => 'OWN summary']);
});

it('answers a question about the session from its own call alone', function () {
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    ownLines($session, 'OTHER', 604, [[1, 4, 2], [5, 9, 2]]);
    $session->forceFill(['summary' => 'OTHER summary', 'summary_at' => ownAt(611), 'facts' => ['OTHER fact'], 'facts_at' => ownAt(612)])->save();
    $ai = fakeAssistAskAi();
    Carbon::setTestNow(ownAt(616));

    $answer = $this->api(Fx::token($device))->postJson("/api/assist/sessions/{$session->id}/ask", ['question' => 'What was said?'])->assertOk()->json();

    expect(json_encode([$ai->inputs, $answer], JSON_THROW_ON_ERROR))->not->toContain('OTHER')->and($ai->inputs[0]['lines'])->toHaveCount(60);
});

it('does not bring the next call\'s words back from a report made before', function () {
    config(['assist.report.max_runs' => 0]);
    $device = assistPerson('pro');
    $session = ownSession($device);
    ownLines($session, 'OWN', 0, ownTalk(0, 600));
    ownLines($session, 'OTHER', 604, [[1, 4, 2]]);
    $session->forceFill(['status' => 'ended', 'ended_at' => ownAt(616)])->save();

    $again = app(AssistReport::class)->make($session->fresh(), ['turns' => 61, 'summary' => 'OTHER summary', 'promises' => ['OTHER promise'], 'memory_added' => 0]);

    expect(json_encode($again, JSON_THROW_ON_ERROR))->not->toContain('OTHER')->and($again['turns'])->toBe(60);
});

describe('uses every line of its own call', function () {
    it('whatever its lines went through', function (Closure $lines, int $end, int $count) {
        $device = assistPerson('pro');
        $session = ownSession($device);
        $session->forceFill(['summary' => 'OWN summary', 'summary_at' => ownAt($end), 'facts' => ['OWN fact'], 'facts_at' => ownAt($end)])->save();
        $lines($session, $device);

        $input = ownEnd($this->api(Fx::token($device)), $session, $end + 3);

        expect($input['transcript'])->toHaveCount($count)
            ->and($input)->toMatchArray(['facts' => ['OWN fact'], 'running_summary' => 'OWN summary'])
            ->and($session->fresh()->report['turns'])->toBe($count);
    })->with([
        'both sides at once, a long line that ends late' => [fn (AssistSession $s) => ownLines($s, 'OWN', 0, [...ownTalk(0, 300), [250, 304, 1], [296, 299, 7]]), 310, 32],
        'a second copy of its first line that came late' => [fn (AssistSession $s) => ownLines($s, 'OWN', 0, [[1, 2, 1], [3, 5, 1], [9, 11, 1], [1, 2, 11], ...ownTalk(20, 60)]), 75, 8],
        'a file brought in during the call, with a later date' => [function (AssistSession $s, Device $device): void {
            ownRecording($device, 5, 6)->forceFill(['origin' => CaptureSession::ORIGIN_IMPORTED])->saveQuietly();
            ownLines($s, 'OWN', 0, ownTalk(10, 60));
        }, 75, 5],
        'lines that waited 3 minutes for the internet' => [fn (AssistSession $s) => ownLines($s, 'OWN', 0, [...ownTalk(0, 600), [400, 408, 200], [410, 418, 192], ...ownTalk(610, 700)]), 710, 71],
        'a pause longer than the call before it, and the next call began before its last line came' => [function (AssistSession $s, Device $device): void {
            ownLines($s, 'OWN', 0, ownTalk(0, 60));
            ownLines($s, 'OWN', 900, ownTalk(60, 160));
            $s->forceFill(['summary_at' => ownAt(1050), 'facts_at' => ownAt(1050)])->save();
            ownRecording($device, 1072, 1073);
            ownLines($s, 'OWN', 900, [[160, 170, 9]]);
        }, 1080, 17],
        'the next call began, and its session had ended by then' => [function (AssistSession $s, Device $device): void {
            ownLines($s, 'OWN', 0, ownTalk(0, 60));
            ownRecording($device, 73, 74);
        }, 70, 6],
        'a pause longer than the call before it' => [function (AssistSession $s): void {
            ownLines($s, 'OWN', 0, ownTalk(0, 60));
            ownLines($s, 'OWN', 900, [[58, 66, 2], [57, 64, 5], ...ownTalk(70, 200)]);
        }, 1110, 21],
        'an earlier recording made while the computer\'s clock stood ahead' => [function (AssistSession $s, Device $device): void {
            ownRecording($device, 60, -120);
            ownLines($s, 'OWN', 0, ownTalk(0, 500));
        }, 510, 50],
        'an older recording that was sent to the server meanwhile' => [function (AssistSession $s, Device $device): void {
            ownRecording($device, -3600, 120)->forceFill(['ended_at' => ownAt(-3000)])->saveQuietly();
            ownLines($s, 'OWN', 0, ownTalk(0, 60));
            ownLines($s, 'OWN', 300, ownTalk(60, 200));
        }, 510, 20],
        'an older recording that was sent meanwhile, over a second after this one began' => [function (AssistSession $s, Device $device): void {
            ownRecording($device, -600, 25)->forceFill(['ended_at' => ownAt(1)])->saveQuietly();
            ownLines($s, 'OWN', 0, ownTalk(0, 500));
        }, 510, 50],
        'an older recording that was sent meanwhile, and one side\'s first words came some seconds late' => [function (AssistSession $s, Device $device): void {
            ownRecording($device, -600, 25)->forceFill(['ended_at' => ownAt(-30)])->saveQuietly();
            ownLines($s, 'OWN', 0, [[0, 3, 2], [7, 8, 2], [1, 2, 12], ...ownTalk(10, 500)]);
        }, 510, 52],
        'a late first line, and an older recording that was sent after the call' => [function (AssistSession $s, Device $device): void {
            ownLines($s, 'OWN', 0, [[0, 12, 1], [13, 20, 1], [1, 4, 18], [21, 30, 1]]);
            $s->forceFill(['summary_at' => ownAt(25), 'facts_at' => ownAt(25)])->save();
            ownRecording($device, -3600, 32)->forceFill(['ended_at' => ownAt(-3000)])->saveQuietly();
        }, 40, 4],
        'the next call began, and the last lines still came' => [function (AssistSession $s, Device $device): void {
            ownLines($s, 'OWN', 0, ownTalk(0, 60));
            $s->forceFill(['summary_at' => ownAt(60), 'facts_at' => ownAt(60)])->save();
            ownRecording($device, 63, 64);
            ownLines($s, 'OWN', 0, [[58, 61, 6], [55, 60, 8]]);
        }, 75, 8],
        'a call of another device at the same time' => [function (AssistSession $s, Device $device): void {
            ownRecording(Fx::device($device->user), 30, 31);
            ownLines($s, 'OWN', 0, ownTalk(0, 60));
            ownLines($s, 'OWN', 300, ownTalk(60, 200));
        }, 510, 20],
    ]);

    it('on a phone, whose lines start at 0 again when captions open again in the same call', function () {
        $device = assistPerson('pro');
        $session = ownSession($device, 'android');
        ownLines($session, 'OWN', 0, ownTalk(0, 300));
        ownLines($session, 'OWN', 310, ownTalk(0, 200));

        expect(ownEnd($this->api(Fx::token($device)), $session, 520)['transcript'])->toHaveCount(50);
    });

    it('in Practice, where the questions have a clock of their own', function () {
        $device = assistPerson('pro');
        $session = ownSession($device, 'desktop', practice: true);
        ownLines($session, 'OWN', 0, ownTalk(0, 100));
        ownLines($session, 'OWN', 110, ownTalk(0, 100));

        expect(ownEnd($this->api(Fx::token($device)), $session, 220)['transcript'])->toHaveCount(20);
    });
});
