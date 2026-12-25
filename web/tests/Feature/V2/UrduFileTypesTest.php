<?php

declare(strict_types=1);

use App\Filament\Resources\CaptureSessions\Pages\ListCaptureSessions;
use App\Filament\Resources\CaptureSessions\Pages\ViewCaptureSession;
use App\Filament\Resources\CaptureSessions\Tables\CaptureSessionsTable;
use App\Filament\Support\SettingsContext;
use App\Models\CaptureSession;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Arr;
use Livewire\Livewire;

/*
 * BW-80: in Urdu a file type after Urdu words read backwards, "(docx.)" for "(.docx)". In a right-to-left line the
 * brackets and the dot take the direction of the Urdu word before them, so the dot lands after the extension. The Urdu
 * language files keep each such word in a left-to-right isolate (U+2066 … U+2069), so every place that shows it as text
 * reads "(.docx)": the Library row menu's Export ›, the Export window's title and the recording page's Download window.
 * The selection bar's Export › draws its own <bdi dir="ltr"> in the isolate's place.
 */

require_once __DIR__.'/Support/parity_world.php';

/**
 * The words led by a dot in an Urdu line (a file type, "(.docx)" or "(.:extension)", or an address ending, ".edu.pk")
 * that a right-to-left line draws with the dot at the far end. The bidi algorithm gives the dot the direction of the
 * strong character before it: a Latin letter keeps it in front ("Word (.docx)"); an Urdu one turns it ("(docx.)"), and
 * so does none (the line starts right to left). A word inside a left-to-right isolate keeps its dot; outside it, the
 * isolate counts as one neutral character, as the bidi algorithm reads it.
 *
 * @return list<string>
 */
function urduTurnedDots(string $line): array
{
    $outside = (string) preg_replace('/[\x{2066}-\x{2068}][^\x{2069}]*\x{2069}/u', ' ', $line);
    preg_match_all('/(?<![A-Za-z0-9_.\/@])\.:?[A-Za-z][A-Za-z0-9.]*/u', $outside, $words, PREG_OFFSET_CAPTURE);
    $strong = [IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT, IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT, IntlChar::CHAR_DIRECTION_RIGHT_TO_LEFT_ARABIC];
    $turned = [];
    foreach ($words[0] as [$word, $at]) {
        $before = null;
        foreach (array_reverse(mb_str_split(substr($outside, 0, $at))) as $char) {
            if (in_array(IntlChar::charDirection($char), $strong, true)) {
                $before = IntlChar::charDirection($char);
                break;
            }
        }
        if ($before !== IntlChar::CHAR_DIRECTION_LEFT_TO_RIGHT) {
            $turned[] = rtrim($word, '.');
        }
    }

    return $turned;
}

/** Signs the parity world's owner in to the new console in Urdu; returns the call with its audio and a finished transcript. */
function urduFileTypesSignIn(object $test): CaptureSession
{
    [$owner] = webParityWorld();
    webParityDesign(true);
    $prefs = is_array($owner->console_preferences) ? $owner->console_preferences : [];
    $prefs['shell'] = ['app_language' => 'ur'];
    $owner->forceFill(['console_preferences' => $prefs])->save();
    app('auth')->forgetGuards();
    SettingsContext::forget();
    $test->actingAs($owner->fresh(), 'web');
    app()->setLocale('ur');

    return CaptureSession::query()->where('user_id', $owner->id)->where('title', 'Payment terms for the March shipment')->firstOrFail();
}

it('tells a dot that a right-to-left line turns from one it keeps', function () {
    expect(urduTurnedDots('ورڈ (.docx)'))->toBe(['.docx'])
        ->and(urduTurnedDots("ورڈ \u{2066}(.docx)\u{2069}"))->toBe([])
        ->and(urduTurnedDots('آڈیو (.:extension)'))->toBe(['.:extension'])
        // A Latin word before it keeps the dot in front; a file name or an address has no dot of its own to turn.
        ->and(urduTurnedDots('PDF، Word (.docx)، ٹیکسٹ'))->toBe([])
        ->and(urduTurnedDots('ZIP میں transcript.md اور name@university.edu'))->toBe([])
        // At the start of the line, and after an Urdu word in a list.
        ->and(urduTurnedDots('.edu، .edu.pk اور'))->toBe(['.edu'])
        ->and(urduTurnedDots('جیسے name@university.edu، .edu.pk یا .ac.uk۔'))->toBe(['.ac.uk'])
        // An isolate is neutral outside: isolating only the first of a list turns the next one.
        ->and(urduTurnedDots("کریں (\u{2066}.txt\u{2069}، .srt)"))->toBe(['.srt']);
});

it('keeps the dot in front of every file type and address ending after Urdu words in the Urdu language files (BW-80)', function () {
    $lines = (array) json_decode((string) file_get_contents(lang_path('ur.json')), true);
    foreach (glob(lang_path('ur/*.php')) ?: [] as $file) {
        foreach (Arr::dot((array) require $file) as $key => $line) {
            $lines[basename($file, '.php').'.'.$key] = $line;
        }
    }
    $turned = [];
    foreach ($lines as $key => $line) {
        foreach (is_string($line) ? urduTurnedDots($line) : [] as $word) {
            $turned[] = "{$word} in \"{$key}\"";
        }
    }

    expect($turned)->toBe([]);
});

it('gives the row menu\'s Export › each file type in Urdu with its extension left to right (BW-80)', function () {
    urduFileTypesSignIn($this);

    expect(array_column(Livewire::test(ListCaptureSessions::class)->instance()->menuData()['formats'], 'label'))->toBe([
        "ورڈ \u{2066}(.docx)\u{2069}", "متن \u{2066}(.txt)\u{2069}", "مارک ڈاؤن \u{2066}(.md)\u{2069}", "سب ٹائٹلز \u{2066}(.srt)\u{2069}",
        "سب ٹائٹلز \u{2066}(.vtt)\u{2069}", "ویب صفحہ \u{2066}(.html)\u{2069}", 'JSON',
    ]);
});

it('titles the Export window opened from the row menu in Urdu with the file type left to right (BW-80)', function () {
    $call = urduFileTypesSignIn($this);

    // The translator puts the filled-in name in an isolate of its own (U+2068 … U+2069); the extension keeps its
    // left-to-right one inside it.
    Livewire::test(ListCaptureSessions::class)->call('menuAction', 'recording.exportAs', [$call->id], 'docx')
        ->assertActionMounted(TestAction::make('exportInMenuDocx')->table()->bulk())
        ->assertMountedActionModalSee("\u{2068}ورڈ \u{2066}(.docx)\u{2069}\u{2069} میں ایکسپورٹ")
        ->assertMountedActionModalDontSee('ورڈ (.docx)');
});

it('keeps one left-to-right wrapper per file type in the selection bar\'s Export ›: the bdi element, not the isolate as well', function () {
    app()->setLocale('ur');

    expect(array_map(fn (string $label): string => (string) CaptureSessionsTable::formatLabel($label), array_values(CaptureSessionsTable::V2_EXPORT_FORMATS)))->toBe([
        'ورڈ <bdi dir="ltr">(.docx)</bdi>', 'متن <bdi dir="ltr">(.txt)</bdi>', 'مارک ڈاؤن <bdi dir="ltr">(.md)</bdi>', 'سب ٹائٹلز <bdi dir="ltr">(.srt)</bdi>',
        'سب ٹائٹلز <bdi dir="ltr">(.vtt)</bdi>', 'ویب صفحہ <bdi dir="ltr">(.html)</bdi>', 'JSON',
    ]);
});

it('keeps each file type left to right in the recording page\'s Download window in Urdu (BW-80)', function () {
    $call = urduFileTypesSignIn($this);
    $page = Livewire::test(ViewCaptureSession::class, ['record' => $call->id])->mountAction('download');
    $window = implode('', array_map('strval', (array) ($page->effects['partials'] ?? [])));

    expect($window)
        ->toContain("متن \u{2066}(.txt)\u{2069}")->toContain("ورڈ \u{2066}(.docx)\u{2069}")->toContain("سب ٹائٹلز \u{2066}(.srt)\u{2069}")
        ->toContain("مارک ڈاؤن \u{2066}(.md)\u{2069}")->toContain("ویب سب ٹائٹلز \u{2066}(.vtt)\u{2069}")
        ->toContain("میٹنگ پیک \u{2066}(.zip)\u{2069}")->toContain("اے آئی کے لیے \u{2066}(.txt)\u{2069}")
        ->toContain("آڈیو کے ساتھ میٹنگ پیک \u{2066}(.zip)\u{2069}")
        // The audio's own extension, filled in by the translator in its isolate, inside the left-to-right one.
        ->toContain("آڈیو \u{2066}(.\u{2068}ogg\u{2069})\u{2069}")
        ->not->toContain('متن (.txt)')->not->toContain('میٹنگ پیک (.zip)')->not->toContain('آڈیو (.');
});
