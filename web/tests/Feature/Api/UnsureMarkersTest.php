<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\SettingsRepository;
use App\Services\Views\TranscriptViews;
use App\Support\UnsureMarkers;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

/*
 * Unsure words survive copying (v1.3, plan A4): on screen they are underlined; in copied and exported text they are
 * "[?word]" (or "word(?)", or plain), with a note line that says what the marks mean.
 */

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'android');
    $this->asToken($this->token);
});

function unsureTranscript(object $test): Transcript
{
    $session = $test->makeReadySession($test->device, Fixtures::audio(4000), ['language' => 'en', 'status' => 'completed']);

    return $session->transcripts()->create(['kind' => TranscriptKind::Final, 'provider' => 'assemblyai', 'status' => TranscriptStatus::Completed, 'language' => 'en',
        'text' => 'Me: Send the invoice to Omar', 'segments' => [['channel' => 1, 'speaker' => 'Me', 'start_ms' => 0, 'end_ms' => 2000, 'text' => 'Send the invoice to Omar', 'words' => [
            ['text' => 'Send', 'start_ms' => 0, 'end_ms' => 300, 'confidence' => 0.98],
            ['text' => 'the', 'start_ms' => 300, 'end_ms' => 500, 'confidence' => 0.95],
            ['text' => 'invoice', 'start_ms' => 500, 'end_ms' => 900, 'confidence' => 0.31],
            ['text' => 'to', 'start_ms' => 900, 'end_ms' => 1100, 'confidence' => 0.9],
            ['text' => 'Omar', 'start_ms' => 1100, 'end_ms' => 1500, 'confidence' => 0.44],
        ]]]]);
}

it('marks the words below the threshold, in the chosen style, and leaves [unclear] and edited lines alone', function () {
    $segment = ['text' => 'kal meeting, [unclear]!', 'words' => [['text' => 'kal', 'confidence' => 0.9], ['text' => 'meeting', 'confidence' => 0.2], ['text' => '[unclear]', 'confidence' => 0.1]]];

    expect(UnsureMarkers::mark($segment, 0.5))->toBe('kal [?meeting], [unclear]!')
        ->and(UnsureMarkers::mark($segment, 0.1))->toBe('kal meeting, [unclear]!')
        // The second "the" is the unsure one; punctuation and words without timing stay.
        ->and(UnsureMarkers::mark(['text' => 'the cat saw the dog.', 'words' => [['text' => 'the', 'confidence' => 0.9], ['text' => 'cat', 'confidence' => 0.9], ['text' => 'the', 'confidence' => 0.2], ['text' => 'dog', 'confidence' => 0.9]]], 0.5))->toBe('the cat saw [?the] dog.')
        ->and(UnsureMarkers::mark(['text' => ' Edited line ', 'words' => []], 0.5))->toBe('Edited line')
        ->and(UnsureMarkers::restyle('kal [?meeting] hai', 'suffix'))->toBe('kal meeting(?) hai')
        ->and(UnsureMarkers::restyle('kal [?meeting] hai', 'off'))->toBe('kal meeting hai')
        ->and(UnsureMarkers::note('brackets'))->toBe('Note: [?word] = the transcription is unsure about this word; [unclear] = inaudible audio.')
        ->and(UnsureMarkers::note('suffix'))->toStartWith('Note: word(?) =');
});

it('cuts a text at any width without taking a mark its end', function (string $text) {
    foreach (range(1, mb_strwidth($text) + 1) as $width) {
        $cut = UnsureMarkers::cut($text, $width);
        $plain = mb_strimwidth($text, 0, $width, '…');

        expect(mb_strwidth($cut))->toBeLessThanOrEqual($width)
            // Without its whole marks nothing of one is left, and none of them is empty.
            ->and(preg_replace('/\[[^\[\]]*\]/u', '', $cut))->not->toMatch('/[\[\]]/')
            ->and($cut)->not->toMatch('/\[\??…?\]/u')
            // It is the start of the text, and all of it that has room beside the "]".
            ->and(str_starts_with($text, (string) preg_replace('/…\]?$/u', '', $cut)))->toBeTrue()
            ->and(mb_strlen($cut))->toBeGreaterThanOrEqual(mb_strlen($plain) - 3);
        if (preg_match('/\[[^\]]*$/u', $plain) !== 1) {
            expect($cut)->toBe($plain);
        }
    }
})->with([
    'one mark from end to end' => ['[?یہ قیمت پانچ ہزار ریال ہے]'],
    'marks in a row, with signs behind them' => ['قیمت [?پانچ] [?ہزار]، [?نہیں]۔ [?کل][?تک]'],
    'words and a price nobody heard clearly' => ["Me: about [unclear: five thousand] or so\nClient: [unclear], [?six]"],
    'no mark' => ['Me: پانچ ہزار ریال؟ Client: yes, 5,000.'],
]);

it('writes where a mark was cut inside it, and leaves out one of which no word is left', function () {
    $line = 'قیمت [?پانچ ہزار] ریال';

    expect(array_map(fn (int $width): string => UnsureMarkers::cut($line, $width), [8, 9, 10, 14, 17, 18, 22]))
        ->toBe(['قیمت …', 'قیمت …', 'قیمت [?پ…]', 'قیمت [?پانچ …]', 'قیمت [?پانچ ہزا…]', 'قیمت [?پانچ ہزار]…', $line])
        // A sign that a person wrote stays as it is while nothing is cut, and has no end on a later line.
        ->and(UnsureMarkers::cut('Ask for [', 20))->toBe('Ask for [')
        ->and(Transcript::previewOf('Speaker: Ask for ['))->toBe('Ask for [')
        ->and(UnsureMarkers::cut("Ask for [\nand for five thousand", 20))->toBe("Ask for [\nand for f…");
});

it('closes a mark that goes on behind what a row reads of a transcript, and shows no speaker without a word', function (int $fits) {
    // One speaker with very short lines: the row shows all that it reads, 600 characters, which end [$fits] characters into the mark.
    [$mark, $long] = ['[?پانچ ہزار]', str_repeat('ا', 17 - $fits)];
    $text = str_repeat("Speaker: جی\n", 47)."Speaker: {$long}\nSpeaker: {$mark}\nSpeaker: ٹھیک ہے";
    $row = (new Transcript)->forceFill(['status' => TranscriptStatus::Completed, 'language' => 'ur', 'text' => $text, 'meta' => ['views' => [
        'status' => 'ready', 'made_at' => now()->toAtomString(), 'roman' => [...array_fill(0, 48, 'Ji'), 'Paanch hazaar', 'Theek hai'],
        'check' => ['roman' => [48 => [['kind' => 'amount', 'heard' => null, 'shown' => '5', 'at' => null]]]],
    ]]]);
    $left = $fits < 3 ? '' : rtrim(mb_substr($mark, 0, min($fits, 11))).']';

    expect(mb_substr($text, 0, Transcript::PREVIEW_HEAD_CHARS))->toEndWith('Speaker: '.mb_substr($mark, 0, $fits))
        ->and($row->preview(200))->toBe(trim(str_repeat("جی\n", 47)."{$long}\n{$left}"))
        ->and(TranscriptViews::rowPreview($row, 200)['text'] ?? null)->toBe(str_repeat("Ji\n", 48).($left === '' ? '…' : "{$left}\nTheek hai"));
})->with(range(0, 12));

it('marks unsure words in TXT and DOCX exports with the note line, and gives JSON every word\'s confidence', function () {
    $transcript = unsureTranscript($this);

    $txt = $this->get("/api/transcripts/{$transcript->id}/export?format=txt")->assertOk()->getContent();
    expect($txt)->toStartWith(UnsureMarkers::note('brackets')."\n\n")->toContain('Send the [?invoice] to [?Omar]');

    $json = json_decode($this->get("/api/transcripts/{$transcript->id}/export?format=json")->assertOk()->getContent(), true);
    expect($json['transcript']['segments'][0]['text'])->toBe('Send the [?invoice] to [?Omar]')
        ->and(array_column($json['transcript']['segments'][0]['words'], 'confidence'))->toBe([0.98, 0.95, 0.31, 0.9, 0.44]);

    $docx = $this->get("/api/transcripts/{$transcript->id}/export?format=docx")->assertOk()->getContent();
    $zip = new ZipArchive;
    $path = tempnam(sys_get_temp_dir(), 'docx');
    file_put_contents($path, $docx);
    $zip->open($path);
    $xml = (string) $zip->getFromName('word/document.xml');
    $zip->close();
    @unlink($path);
    expect($xml)->toContain('Note: [?word] = the transcription is unsure')->toContain('Send the [?invoice] to [?Omar]');
});

it('follows the console: word(?) style, a stricter threshold, no note, or plain text', function () {
    $transcript = unsureTranscript($this);
    $settings = app(SettingsRepository::class);

    $settings->setMany(['unsure.style' => 'suffix', 'unsure.threshold' => 0.35, 'unsure.note' => false]);
    $txt = $this->get("/api/transcripts/{$transcript->id}/export?format=txt")->assertOk()->getContent();
    expect($txt)->not->toContain('Note:')->toContain('Send the invoice(?) to Omar');

    $settings->setMany(['unsure.style' => 'off', 'unsure.note' => true]);
    $txt = $this->get("/api/transcripts/{$transcript->id}/export?format=txt")->assertOk()->getContent();
    expect($txt)->not->toContain('Note:')->not->toContain('[?')->toContain('Send the invoice to Omar');
});

it('tells the apps how to mark unsure words', function () {
    app(SettingsRepository::class)->set('unsure.style', 'suffix');

    $this->getJson('/api/config')->assertOk()
        ->assertJsonPath('unsure.style', 'suffix')->assertJsonPath('unsure.threshold', 0.5)->assertJsonPath('unsure.note', true)
        ->assertJsonPath('unsure.note_text', UnsureMarkers::note('suffix'));
});

it('underlines in the console player by the console threshold, and offers Copy for AI with the style and note', function () {
    $transcript = unsureTranscript($this);
    $session = CaptureSession::query()->findOrFail($transcript->capture_session_id);

    $player = TranscriptPlayerEntry::payload($session);
    expect(array_keys(array_filter(array_column($player['segments'][0]['words'], 'u', 't'))))->toBe(['invoice', 'Omar'])
        ->and($player['unsure'])->toMatchArray(['style' => 'brackets', 'note' => true, 'note_text' => UnsureMarkers::note('brackets')]);

    app(SettingsRepository::class)->set('unsure.threshold', 0.35);
    $player = TranscriptPlayerEntry::payload($session);
    expect(array_keys(array_filter(array_column($player['segments'][0]['words'], 'u', 't'))))->toBe(['invoice']);

    $html = (string) file_get_contents(resource_path('views/filament/infolists/transcript-player.blade.php'));
    expect($html)->toContain('copy(false, true)')->toContain('Copy for AI')->toContain('lineParts(i)');
});
