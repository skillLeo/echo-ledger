<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Support\V2RecordingRow;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\InterfaceFlags;
use App\Services\Views\TranscriptViews;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/check_call.php';

/*
 * The first words of a call in the Library's rows come from the view it opens in (Roman Urdu for an Urdu call). A number
 * there that differs from what was said has its mark, as on the page; without room for it the line is in its original
 * words. The API's row reads the whole transcript, the console's only the start of each view: both say the same.
 */

const PREVIEW_SAID = 'قیمت پندرہ ہزار روپے ہے';
const PREVIEW_ROMAN = 'Qeemat 50,000 rupay hai';

beforeEach(function () {
    foreach (InterfaceFlags::UI_V2 as $flag) {
        app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
    }
    [$this->device, $this->token] = $this->enroll(platform: 'macos');
    $this->actingAs($this->device->user);
    Filament::setCurrentPanel('app');
});

/** An amount that was said as 15,000 and stands as 50,000 in line [$line] of the Roman Urdu view. */
function previewCheck(int ...$lines): array
{
    return ['check' => ['roman' => array_fill_keys($lines, [['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupay', 'at' => [7, 19]]])]];
}

/** The row's words as the API gives them and as the console's Library shows them. */
function previewsOf(object $test, Transcript $transcript): array
{
    $row = CaptureSessionsTable::withRowData(CaptureSession::query())->findOrFail($transcript->capture_session_id);
    expect($row->finalTranscript->getAttributes())->not->toHaveKey('segments')->and($row->finalTranscript->meta)->toBeNull();
    $item = collect($test->withToken($test->token)->getJson('/api/library')->assertOk()->json('data'))->firstWhere('id', $transcript->capture_session_id);

    return [$item['transcript']['preview'], V2RecordingRow::snippet($row)];
}

function previewMark(string $words = 'Check amount'): string
{
    return " [{$words}: "."\u{2068}پندرہ ہزار روپے\u{2069}]";
}

it('puts the mark behind a number that differs from what was said', function () {
    $transcript = callWithViews($this->device, 'ur', [['Me', 'جی'], ['Client', PREVIEW_SAID], ['Me', 'ٹھیک ہے']], ['roman' => ['Ji', PREVIEW_ROMAN, 'Theek hai']], previewCheck(1));

    $shown = "Ji\n".PREVIEW_ROMAN.previewMark()."\nTheek hai";
    expect(previewsOf($this, $transcript))->toBe([$shown, $shown]);
});

it('marks line 0 as well, whose list is stored without line numbers', function () {
    $transcript = callWithViews($this->device, 'ur', [['Client', PREVIEW_SAID]], ['roman' => [PREVIEW_ROMAN]], previewCheck(0));

    expect(previewsOf($this, $transcript))->toBe([PREVIEW_ROMAN.previewMark(), PREVIEW_ROMAN.previewMark()]);
});

it('says it in the reader\'s language in the console', function () {
    $transcript = callWithViews($this->device, 'ur', [['Client', PREVIEW_SAID]], ['roman' => [PREVIEW_ROMAN]], previewCheck(0));
    App::setLocale('ur');

    expect(previewsOf($this, $transcript)[1])->toBe(PREVIEW_ROMAN.previewMark('عدد چیک کریں'));
});

it('shows the original line where the mark has no room, and goes on after it', function () {
    $long = str_repeat('Ek baat aur. ', 7);
    $transcript = callWithViews($this->device, 'ur', [['Me', 'ایک بات اور'], ['Client', PREVIEW_SAID], ['Me', 'ٹھیک ہے']], ['roman' => [trim($long), PREVIEW_ROMAN, 'Theek hai']], previewCheck(1));

    [$api, $console] = previewsOf($this, $transcript);
    expect($console)->toBe(trim($long)."\n".PREVIEW_SAID."\nTheek hai")
        // The API's row is 20 letters longer: there the mark fits.
        ->and($api)->toBe(trim($long)."\n".PREVIEW_ROMAN.previewMark()."\nTheek hai");
});

it('never shows the number without its mark, however the row is cut', function () {
    $transcript = callWithViews($this->device, 'ur', [['Me', 'جی ہاں'], ['Client', PREVIEW_SAID], ['Me', 'ٹھیک ہے']], ['roman' => ['Ji haan', PREVIEW_ROMAN, 'Theek hai']], previewCheck(1));

    foreach (range(1, 120) as $length) {
        $text = TranscriptViews::rowPreview($transcript, $length)['text'];
        expect(mb_strwidth($text))->toBeLessThanOrEqual($length)
            ->and(str_contains($text, '50') && ! str_contains($text, PREVIEW_ROMAN.previewMark()))->toBeFalse("Cut at {$length}: {$text}");
    }
});

it('ends before the line when the row has neither room for the mark nor the original words', function () {
    $head = Transcript::PREVIEW_HEAD_CHARS;
    $transcript = callWithViews($this->device, 'ur', [['Me', str_repeat('ا', $head)], ['Client', PREVIEW_SAID]], ['roman' => [str_repeat('a', 100), PREVIEW_ROMAN]], previewCheck(1));

    expect(previewsOf($this, $transcript)[1])->toBe(str_repeat('a', 100)."\n…");
});

it('shows the transcript\'s own words when there is more to check than a row reads', function () {
    $lines = 200;
    $transcript = callWithViews($this->device, 'ur', array_fill(0, $lines, ['Client', PREVIEW_SAID]), ['roman' => array_fill(0, $lines, PREVIEW_ROMAN)], previewCheck(...range(0, $lines - 1)));

    expect(previewsOf($this, $transcript)[1])->toStartWith(PREVIEW_SAID)->not->toContain('50,000');
});

it('leaves a row with nothing to check as it was', function (array $more) {
    $transcript = callWithViews($this->device, 'ur', [['Me', 'جی'], ['Client', PREVIEW_SAID]], ['roman' => ['Ji', 'Qeemat 15,000 rupay hai']], $more);

    expect(previewsOf($this, $transcript))->toBe(["Ji\nQeemat 15,000 rupay hai", "Ji\nQeemat 15,000 rupay hai"]);
})->with(['made before the check' => [[]], 'nothing found' => [['check' => []]], 'only another view' => [['check' => ['english' => [1 => [['kind' => 'amount', 'heard' => null, 'shown' => '5', 'at' => null]]]]]]]);
