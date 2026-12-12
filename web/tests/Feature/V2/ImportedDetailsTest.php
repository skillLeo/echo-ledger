<?php

declare(strict_types=1);

use App\Filament\Support\SettingsContext;
use App\Filament\Support\V2RecordingRow;
use App\Models\CaptureSession;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/*
 * LIST-07 in the console: an imported file's name is in its recording's Details (the title is the automatic one), and a
 * Library row's snippet names nobody when one person spoke, else the speakers by name.
 */

require_once __DIR__.'/Support/parity_world.php';

beforeEach(function () {
    [$this->owner] = webParityWorld();
    $this->recs = CaptureSession::query()->where('user_id', $this->owner->id)->orderByDesc('started_at')->get();
});

/** The recording page in the new design, in [$language]. */
function importedDetailsHtml(object $test, CaptureSession $session, string $language = 'en'): string
{
    webParityDesign(true);
    $prefs = is_array($test->owner->console_preferences) ? $test->owner->console_preferences : [];
    $prefs['shell'] = ['app_language' => $language];
    $test->owner->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    app()->setLocale($language);

    return (string) $test->actingAs($test->owner->fresh(), 'web')->get('/app/sessions/'.$session->id)->assertOk()->getContent();
}

/** The Details rows of a page, label => value. */
function importedDetailsRows(string $html): array
{
    $doc = new DOMDocument;
    @$doc->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $rows = [];
    foreach ((new DOMXPath($doc))->query('//dl[contains(@class, "v2-details")]/div') as $row) {
        $rows[trim((string) $row->getElementsByTagName('dt')->item(0)?->textContent)] = preg_replace('/[\x{2066}-\x{2069}]/u', '', trim((string) $row->getElementsByTagName('dd')->item(0)?->textContent));
    }

    return $rows;
}

it('shows an imported file\'s name in Details, and nothing of the kind for a recording', function () {
    $imported = $this->recs[1];
    $imported->forceFill(['origin' => CaptureSession::ORIGIN_IMPORTED, 'file_name' => 'WhatsApp Video 2026-12-02 at 12.07.41 (1).mp4', 'title' => 'Rate for 12 mm rebar', 'title_auto' => true])->save();

    expect(importedDetailsRows(importedDetailsHtml($this, $imported)))->toHaveKey('File name')
        ->and(importedDetailsRows(importedDetailsHtml($this, $imported))['File name'])->toBe('WhatsApp Video 2026-12-02 at 12.07.41 (1).mp4')
        ->and(importedDetailsRows(importedDetailsHtml($this, $imported, 'ur'))['فائل کا نام'] ?? null)->toBe('WhatsApp Video 2026-12-02 at 12.07.41 (1).mp4')
        ->and(importedDetailsRows(importedDetailsHtml($this, $this->recs[0])))->not->toHaveKey('File name');
});

it('starts a row\'s snippet with no speaker when one spoke, and with their names when more did', function () {
    $one = $this->recs[1];
    Fx::transcript($one, "Speaker: Rate for 12 mm rebar is final.\nSpeaker: Send the order today.");
    $two = $this->recs[2];
    $two->forceFill(['speaker_names' => ['Client' => 'Omar Khan']])->save();
    Fx::transcript($two, "Me: Is the group booking confirmed?\nClient: Yes, for twelve people.");

    $rows = CaptureSession::query()->whereKey([$one->id, $two->id])->with(['finalTranscript', 'client'])->get()->keyBy('id');

    expect(V2RecordingRow::snippet($rows[$one->id]))->toBe("Rate for 12 mm rebar is final.\nSend the order today.")
        ->and(V2RecordingRow::snippet($rows[$two->id]))->toBe("Me: Is the group booking confirmed?\nOmar Khan: Yes, for twelve people.");
});
