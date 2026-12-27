<?php

declare(strict_types=1);

use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Support\V2CopyForAi;
use App\Models\Screen;
use App\Models\Transcript;
use App\Models\User;
use App\Services\Connector\ConnectorLibrary;
use App\Services\InterfaceFlags;
use App\Services\LibraryOrganiser;
use App\Services\Screens\MeetingPack;
use App\Services\Screens\ScreenAssets;
use App\Services\SettingsRepository;
use App\Services\ShareLinks;
use App\Services\Sharing\WhatsAppMessage;
use App\Services\TranscriptExporter;
use App\Services\Views\CheckMarks;
use App\Services\Views\TranscriptViews;
use App\Support\UnsureMarkers;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

uses(InteractsWithDeviceApi::class);

require_once __DIR__.'/Support/check_call.php';

/*
| Madad MA-11a: a translated line whose number still differs from what was said is marked wherever it is read: the
| console, the share page, every export, the meeting pack and Copy for AI. "Check amount", "Check date" or "Check time",
| and the original's words beside it. Every line here is an invented one of the shared table.
*/

/** The first-strong isolate around the original's words in text for people. */
function heardWords(string $words): string
{
    return "\u{2068}{$words}\u{2069}";
}

/** What Show as keeps for a line of the shared table whose translation is still wrong after the second answer. */
function checkOf(string $id): array
{
    $case = translationCase($id);
    $view = ['en' => 'english', 'ur' => 'urdu'][$case['to']];
    $checked = TranscriptViews::checkedTranslation($case['source'], [$case['translation']], $view, $case['lang']);
    expect($checked)->not->toBeNull()->and($checked[1])->not->toBe([]);

    return $checked[1];
}

/** An Arabic call read in English: a greeting, then the lines of [$ids], each with what to check. */
function arabicCall(object $test, array $ids): Transcript
{
    $segments = [['Me', 'السلام عليكم']];
    $english = ['Hello'];
    $check = [];
    foreach ($ids as $i => $id) {
        $segments[] = ['Client', translationCase($id)['source']];
        $english[] = translationCase($id)['translation'];
        $check[(string) ($i + 1)] = checkOf($id);
    }

    return callWithViews($test->device, 'ar', $segments, ['english' => $english], ['check' => ['english' => $check]]);
}

function exported(Transcript $transcript, string $format, ?string $view = 'english'): string
{
    return app(TranscriptExporter::class)->export($transcript, $format, ['view' => $view])['body'];
}

beforeEach(function () {
    [$this->device, $this->token] = $this->enroll(platform: 'windows');
    $this->said = 'خمستعش ألف ريال';
});

describe('the words of the mark', function () {
    it('says amount for amounts, percents and durations, number for numbers and codes, date for dates and months, time for times', function () {
        expect(array_map(CheckMarks::label(...), ['amount', 'percent', 'duration', 'number', 'code', 'date', 'month', 'time']))
            ->toBe(['Check amount', 'Check amount', 'Check amount', 'Check number', 'Check number', 'Check date', 'Check date', 'Check time']);
    });

    it('says "check", never "wrong": the translation may be right', function () {
        foreach ([CheckMarks::AMOUNT, ...CheckMarks::LABELS] as $words) {
            expect(strtolower($words))->toStartWith('check ')->not->toContain('wrong')->not->toContain('error');
        }
    });

    it('stands behind the line with the original\'s words, each thing once', function (string $id, string $mark) {
        expect(CheckMarks::text(checkOf($id), isolated: false))->toBe($mark);
    })->with([
        'an amount' => ['T02', ' [Check amount: خمستعش ألف ريال]'],
        'a date' => ['T24', ' [Check date: خمستعش يناير]'],
        'a time' => ['T18', ' [Check time: الساعة ثلاث ونص العصر]'],
        'left out of the translation' => ['T27', ' [Check amount: ثلاثة أسابيع]'],
        'added by the translation: there are no original words' => ['T29', ' [Check amount]'],
        'two percents that changed places' => ['T16', ' [Check amount: ثلاثين بالمية]'],
        'a code' => ['T26', ' [Check number: صفر خمسة خمسة واحد اثنين]'],
    ]);

    it('names each of several things on one line, and has no mark for none', function () {
        expect(CheckMarks::text([...checkOf('T02'), ...checkOf('T18')], isolated: false))->toBe(' [Check amount: خمستعش ألف ريال; Check time: الساعة ثلاث ونص العصر]')
            ->and(CheckMarks::text([]))->toBe('');
    });

    it('shows the original\'s words without the pieces of an unsure mark, on one line', function () {
        $state = ['check' => (object) ['english' => (object) ['0' => [['kind' => 'amount', 'heard' => "پندرہ] ہزار\nروپے", 'shown' => '[?50,000] rupees', 'at' => null]]]]];

        expect(CheckMarks::of($state, 'english'))->toBe([0 => [['kind' => 'amount', 'heard' => 'پندرہ ہزار روپے', 'shown' => '50,000 rupees', 'at' => null]]])
            ->and(CheckMarks::of($state, 'urdu'))->toBe([])->and(CheckMarks::of(['check' => (object) []], 'english'))->toBe([])->and(CheckMarks::of([], 'english'))->toBe([]);
    });
});

describe('a text that is cut', function () {
    it('never ends behind a number whose mark was cut off: it ends with the line before', function (string $head, string $kept) {
        $text = "Me: Hello\nHabib: The budget is 50,000 riyals [Check amount: \u{2068}خمستعش ألف ريال\u{2069}] and more\nMe: Good";

        expect(str_starts_with($text, $head))->toBeTrue()->and(CheckMarks::cut($head, $text))->toBe($kept);
    })->with([
        'before the mark' => ["Me: Hello\nHabib: The budget is 50,000 riyals", 'Me: Hello'],
        'inside its words' => ["Me: Hello\nHabib: The budget is 50,000 riyals [Check", 'Me: Hello'],
        'inside the original\'s words' => ["Me: Hello\nHabib: The budget is 50,000 riyals [Check amount: \u{2068}خمستعش", 'Me: Hello'],
        'behind the mark' => ["Me: Hello\nHabib: The budget is 50,000 riyals [Check amount: \u{2068}خمستعش ألف ريال\u{2069}] and", "Me: Hello\nHabib: The budget is 50,000 riyals [Check amount: \u{2068}خمستعش ألف ريال\u{2069}] and"],
        'in a line without one' => ["Me: Hello\nHabib: The budget is 50,000 riyals [Check amount: \u{2068}خمستعش ألف ريال\u{2069}] and more\nMe:", "Me: Hello\nHabib: The budget is 50,000 riyals [Check amount: \u{2068}خمستعش ألف ريال\u{2069}] and more\nMe:"],
        'in the first line' => ['Me: Hel', 'Me: Hel'],
    ]);

    it('holds for the text sent to WhatsApp and the words around a screen', function () {
        $long = implode("\n", array_fill(0, 12, 'Habib: The budget is 50,000 riyals [Check amount: '.heardWords('خمستعش ألف ريال').']'));
        ['url' => $url, 'cut' => $cut] = WhatsAppMessage::url($long);
        $sent = rawurldecode(substr($url, strlen(WhatsAppMessage::BASE)));
        expect($cut)->toBeTrue()->and($sent)->toEndWith('…')->and(substr_count($sent, '50,000'))->toBeGreaterThan(3)->toBe(substr_count($sent, '[Check amount: '))->toBe(substr_count($sent, ']'));

        $screen = new Screen(['at_ms' => 5000]);
        $line = ['speaker' => 'Habib', 'start_ms' => 1000, 'end_ms' => 2000, 'text' => 'The budget is 50,000 riyals', 'check' => [['kind' => 'amount', 'heard' => 'خمستعش ألف ريال', 'shown' => '50,000 riyals', 'at' => [14, 27]]]];
        $said = (string) ScreenAssets::said($screen, array_fill(0, 12, $line));
        expect(mb_strlen($said))->toBeLessThanOrEqual(ScreenAssets::SAID_CHARS)->and($said)->toEndWith('…')
            ->and(substr_count($said, '50,000'))->toBeGreaterThan(3)->toBe(substr_count($said, ']'));
    });
});

it('has a style of its own: font lists a browser accepts, and a class no style sheet of the site uses', function () {
    // "inherit" inside a list of fonts makes a browser drop the whole rule.
    expect(CheckMarks::css('red'))->not->toContain('inherit')->toContain('.el-check-mark bdi:lang(ar){font-family:"Noto Naskh Arabic",')
        ->toContain('.el-check-mark bdi:lang(ur){font-family:"EL Nastaliq","Noto Nastaliq Urdu",');

    foreach (File::allFiles(resource_path('css')) as $sheet) {
        expect($sheet->getContents())->not->toMatch('/\.el-(check-mark|doubt)\b/', $sheet->getFilename());
    }
});

describe('the place of the number', function () {
    it('is found again after the unsure marks are rewritten, also behind an emoji', function (string $style, string $text) {
        $line = '😀 [?maybe] The price is 50,000 rupees';
        $at = strpos($line, '50,000') - 2; // the emoji is 4 bytes and 2 UTF-16 units
        $write = fn (string $l): string => trim(UnsureMarkers::restyle($l, $style));

        [$check] = CheckMarks::placed([['kind' => 'amount', 'heard' => null, 'shown' => '50,000 rupees', 'at' => [$at, $at + 13]]], $line, $write);

        expect($write($line))->toBe($text)
            ->and(CheckMarks::html(['text' => $text, 'check' => [$check]]))->toContain('<span class="el-doubt">50,000 rupees</span>');
    })->with(['brackets' => ['brackets', '😀 [?maybe] The price is 50,000 rupees'], 'suffix' => ['suffix', '😀 maybe(?) The price is 50,000 rupees'], 'off' => ['off', '😀 maybe The price is 50,000 rupees']]);

    it('goes without an underline when the place is not in the line: the mark stays', function () {
        [$check] = CheckMarks::placed([['kind' => 'amount', 'heard' => 'x', 'shown' => 'y', 'at' => [5, 99]]], 'short', fn (string $l): string => $l);

        expect($check['at'])->toBeNull()->and(CheckMarks::html(['text' => 'short', 'check' => [$check]]))->toBe('short <bdi class="el-check-mark">[Check amount: <bdi dir="auto">x</bdi>]</bdi>');
    });
});

describe('several numbers in one line, and a number inside an unsure mark', function () {
    // The page's script reads the same table (tests/js/check-amount.test.mjs), so the two cut a line alike.
    it('underlines each where it stands', function (string $line, array $at, string $html) {
        $checks = array_map(fn (array $place): array => ['kind' => 'amount', 'heard' => 'x', 'shown' => 'y', 'at' => $place], $at);

        expect(CheckMarks::html(['text' => $line, 'check' => $checks]))->toStartWith($html.' <bdi class="el-check-mark">');
    })->with(fn (): array => array_map(fn (array $c): array => [$c['line'], $c['at'], $c['html']], json_decode((string) file_get_contents(__DIR__.'/../../js/check-parts.json'), true)));

    it('underlines a number the engine was not sure of, inside its own mark', function () {
        $line = 'The budget is [?50,000] riyals';
        $transcript = callWithViews($this->device, 'ar', [['Client', translationCase('T02')['source']]], ['english' => [$line]],
            ['check' => ['english' => ['0' => [['kind' => 'amount', 'heard' => 'خمستعش ألف ريال', 'shown' => '50,000', 'at' => [16, 22]]]]]]);

        expect(exported($transcript, 'html'))->toContain('The budget is [?<span class="el-doubt">50,000</span>] riyals <bdi class="el-check-mark">[Check amount: ')
            ->and(exported($transcript, 'txt'))->toContain('The budget is [?50,000] riyals [Check amount: ');
    });
});

describe('every export', function () {
    it('has the mark behind the line', function (string $format, string $line) {
        expect(exported(arabicCall($this, ['T02']), $format))->toContain($line);
    })->with(fn (): array => [
        'txt' => ['txt', '[0:05] Habib: The budget is 50,000 riyals [Check amount: '.heardWords('خمستعش ألف ريال')."]\n"],
        'md' => ['md', '**Habib** `0:05`: The budget is 50,000 riyals \[Check amount: '.heardWords('خمستعش ألف ريال')."\\]\n"],
        'srt' => ['srt', "00:00:05,000 --> 00:00:09,000\nHabib: The budget is 50,000 riyals [Check amount: ".heardWords('خمستعش ألف ريال').']'],
        'vtt' => ['vtt', '<v Habib>The budget is 50,000 riyals [Check amount: '.heardWords('خمستعش ألف ريال')."]\n"],
        'html, the page saved as PDF' => ['html', 'The budget is <span class="el-doubt">50,000 riyals</span> <bdi class="el-check-mark">[Check amount: <bdi dir="auto" lang="ar">خمستعش ألف ريال</bdi>]</bdi>'],
    ]);

    it('has it in Word, the original\'s words in a run of their own direction', function () {
        $path = (string) tempnam(sys_get_temp_dir(), 'el-check');
        file_put_contents($path, exported(arabicCall($this, ['T02']), 'docx'));
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue();
        $document = (string) $zip->getFromName('word/document.xml');
        $zip->close();
        unlink($path);

        expect(simplexml_load_string($document))->not->toBeFalse()
            ->and(strip_tags(str_replace('</w:p>', "\n", $document)))->toContain('The budget is 50,000 riyals [Check amount: خمستعش ألف ريال]')
            ->and($document)->toContain('<w:rtl/></w:rPr><w:t xml:space="preserve">خمستعش ألف ريال</w:t>');
    });

    it('keeps the mark in the file\'s own language, English, for a person who reads the console in Urdu', function (string $format) {
        app('translator')->addLines(['*.Check amount' => 'urdu words'], 'ur');
        App::setLocale('ur');
        expect(__('Check amount'))->toBe('urdu words')
            ->and(exported(arabicCall($this, ['T02']), $format))->toContain('[Check amount: ')->not->toContain('urdu words');
    })->with(['txt', 'html', 'srt']);

    it('has it in JSON as data beside an unchanged text', function () {
        $segments = json_decode(exported(arabicCall($this, ['T02']), 'json'), true)['transcript']['segments'];

        expect($segments[1]['text'])->toBe('The budget is 50,000 riyals')
            ->and($segments[1]['check'])->toBe([['kind' => 'amount', 'heard' => 'خمستعش ألف ريال', 'shown' => '50,000 riyals', 'at' => [14, 27]]])
            ->and($segments[0])->not->toHaveKey('check');
    });

    it('marks an Urdu view of an English call as well', function () {
        $transcript = callWithViews($this->device, 'en', [['Client', translationCase('T72')['source']]], ['urdu' => [translationCase('T72')['translation']]], ['check' => ['urdu' => ['0' => checkOf('T72')]]]);

        expect(exported($transcript, 'txt', 'urdu'))->toContain('فیس پچاس ہزار روپے ہے [Check amount: '.heardWords('15,000 rupees').']');
    });

    it('has no mark in the original words, in another view, or once the views are stale after an edit', function () {
        $transcript = arabicCall($this, ['T02']);
        expect(exported($transcript, 'txt', null))->not->toContain('Check amount');

        $segments = $transcript->segments;
        $segments[1]['text'] = translationCase('T04')['source'];
        $transcript->forceFill(['segments' => $segments])->save();
        expect(exported($transcript->fresh()->setRelation('captureSession', $transcript->captureSession), 'txt'))->not->toContain('Check amount');
    });

    it('goes into the download of several recordings and the text sent to WhatsApp', function () {
        $transcript = arabicCall($this, ['T24']);
        $path = (string) tempnam(sys_get_temp_dir(), 'el-check');
        file_put_contents($path, app(LibraryOrganiser::class)->exportZip((int) $transcript->captureSession->workspace_id, [$transcript->capture_session_id], 'txt', 'english')['body']);
        $zip = new ZipArchive;
        expect($zip->open($path))->toBeTrue()->and((string) $zip->getFromIndex(0))->toContain('15 February [Check date: '.heardWords('خمستعش يناير').']');
        $zip->close();
        unlink($path);

        expect(WhatsAppMessage::transcriptText($transcript->captureSession, 'english'))->toContain('[Check date: ');
    });
});

describe('the meeting pack, Copy for AI and the AI apps', function () {
    it('has it in the page, the folder and the text', function () {
        $transcript = arabicCall($this, ['T18']);
        $pack = function (string $format) use ($transcript): string {
            $path = app(MeetingPack::class)->build($transcript->captureSession, $format, 'english')['path'];
            $zip = new ZipArchive;
            $body = $format === 'zip' && $zip->open($path) === true ? (string) $zip->getFromName('transcript.md') : (string) file_get_contents($path);
            unlink($path);

            return $body;
        };
        $page = $pack('html');

        expect($page)->toContain('<span class="el-doubt">4:30 pm</span> <bdi class="el-check-mark">[Check time: <bdi dir="auto" lang="ar">الساعة ثلاث ونص العصر</bdi>]</bdi>')
            // The English page carries the Arabic letters of the original's words inside itself.
            ->toContain('@font-face{font-family:"Noto Naskh Arabic"')->not->toContain('@font-face{font-family:"EL Nastaliq"')
            ->and($pack('zip'))->toContain('4:30 pm \[Check time: '.heardWords('الساعة ثلاث ونص العصر').'\]')
            // For an AI: without the invisible marks.
            ->and($pack('text'))->toContain('4:30 pm [Check time: الساعة ثلاث ونص العصر]');
    });

    it('has it in the console\'s Copy for AI and in what an AI app reads through the connector', function () {
        $transcript = arabicCall($this, ['T02']);
        app(SettingsRepository::class)->set('views.default_ar', 'english');
        $line = '[0:05] Habib: The budget is 50,000 riyals [Check amount: خمستعش ألف ريال]';

        expect(V2CopyForAi::forMany([$transcript->captureSession->fresh()])['text'])->toContain('Language: English')->toContain($line);
        expect(app(ConnectorLibrary::class)->recording(User::query()->findOrFail($this->device->user_id), (int) $transcript->captureSession->workspace_id, $transcript->capture_session_id, 'english', false))->toContain($line);
    });
});

describe('the share page', function () {
    beforeEach(function () {
        $this->open = function (Transcript $transcript, ?string $view): string {
            ['url' => $url] = app(ShareLinks::class)->make($transcript->captureSession, ['audience' => 'public', 'include_audio' => false, 'allow_download' => false, 'expires_at' => null, 'view' => $view], null);

            return (string) $this->get((string) parse_url($url, PHP_URL_PATH))->assertOk()->getContent();
        };
    });

    it('underlines the number and has the mark in the line, the original\'s words in their own direction and letters', function () {
        $page = ($this->open)(arabicCall($this, ['T02']), 'english');

        expect($page)->toContain('<span>The budget is <span class="el-doubt">50,000 riyals</span> <bdi class="el-check-mark">[Check amount: <bdi dir="auto" lang="ar">خمستعش ألف ريال</bdi>]</bdi></span></p>')
            ->toContain('.el-check-mark{')->toContain('<span>Hello</span></p>');
    });

    it('has no mark, and no style of one, for the original words', function () {
        expect(($this->open)(arabicCall($this, ['T02']), null))->not->toContain('el-check-mark')->not->toContain('Check amount');
    });

    it('escapes what stands in the line and beside it', function () {
        $transcript = callWithViews($this->device, 'ar', [['Client', 'x']], ['english' => ['Pay <b>5</b> & go']],
            ['check' => ['english' => ['0' => [['kind' => 'amount', 'heard' => '<script>1</script>', 'shown' => '<b>5</b>', 'at' => [4, 12]]]]]]);

        expect(($this->open)($transcript, 'english'))->toContain('Pay <span class="el-doubt">&lt;b&gt;5&lt;/b&gt;</span> &amp; go <bdi class="el-check-mark">[Check amount: <bdi dir="auto" lang="ar">&lt;script&gt;1&lt;/script&gt;</bdi>]</bdi>')
            ->not->toContain('<script>1');
    });
});

describe('the console\'s transcript', function () {
    it('gives the player the mark\'s words, its text for copies and the places to underline, for line 0 alone as well', function () {
        $transcript = callWithViews($this->device, 'ar', [['Client', translationCase('T02')['source']]], ['english' => [translationCase('T02')['translation']]], ['check' => ['english' => ['0' => checkOf('T02')]]]);
        $views = TranscriptPlayerEntry::views(app(TranscriptViews::class)->state($transcript));

        expect(json_decode((string) json_encode($views['check']), true))->toBe(['english' => [0 => ['notes' => [['say' => 'Check amount', 'heard' => 'خمستعش ألف ريال']],
            'text' => ' [Check amount: '.heardWords('خمستعش ألف ريال').']', 'at' => [[14, 27]]]]])
            ->and((string) json_encode($views['check']))->toStartWith('{"english":{"0":');
        // A stored check that says nothing usable never reaches the page as it is.
        $broken = callWithViews($this->device, 'ar', [['Me', 'السلام عليكم']], ['english' => ['Hello']], ['check' => ['english' => ['0' => [['heard' => 'x']]]]]);
        expect(TranscriptPlayerEntry::views(app(TranscriptViews::class)->state($broken)))->not->toHaveKey('check');
        // Nothing to check: as the player has always got it.
        $plain = callWithViews($this->device, 'ar', [['Me', 'السلام عليكم']], ['english' => ['Hello']]);
        expect(TranscriptPlayerEntry::views(app(TranscriptViews::class)->state($plain)))->not->toHaveKey('check');
    });

    it('gives the page something to check only when there is, and never the model', function () {
        $state = ['status' => 'ready', 'model' => 'x', 'check' => ['english' => (object) [0 => [['kind' => 'amount']]]]];

        expect(TranscriptPlayerEntry::views($state))->toEqual(['status' => 'ready', 'check' => ['english' => (object) [0 => ['notes' => [['say' => 'Check amount', 'heard' => null]], 'text' => ' [Check amount]', 'at' => []]]]])
            ->and(TranscriptPlayerEntry::views(['check' => (object) []] + $state))->toBe(['status' => 'ready']);
    });

    it('shows and copies it in the new console: the page\'s own script on a real call (the Node test)', function () {
        foreach (InterfaceFlags::UI_V2 as $flag) {
            app(InterfaceFlags::class)->set($flag, true, 0, [], [], 'everyone');
        }
        $transcript = arabicCall($this, ['T02', 'T24', 'T16']);
        // An unsure word before the number: the page takes its marks out of the line, the underline must not move.
        $meta = $transcript->meta;
        $meta['views']['english'][1] = 'The [?budget] is 50,000 riyals';
        $meta['views']['check']['english']['1'][0]['at'] = [17, 30];
        $transcript->forceFill(['meta' => $meta])->save();
        Filament::setCurrentPanel('app');
        $this->actingAs(User::query()->findOrFail($this->device->user_id), 'web');
        $page = storage_path('framework/testing/check-amount-page.html');
        @mkdir(dirname($page), 0755, true);
        file_put_contents($page, (string) $this->get('/app/sessions/'.$transcript->capture_session_id)->assertOk()->getContent());

        $result = Process::path(base_path())->env(['CHECK_AMOUNT_PAGE' => $page])->timeout(60)->run(['node', '--test', 'tests/js/check-amount.test.mjs']);
        unlink($page);
        expect($result->successful())->toBeTrue($result->output().$result->errorOutput());
    })->skip(fn (): bool => trim((string) shell_exec('command -v node')) === '', 'Node is not installed here');

    it('has it in the Library\'s side panel and its Copy text', function () {
        app(SettingsRepository::class)->set('views.default_ar', 'english');
        $transcript = arabicCall($this, ['T02']);
        $html = view('filament.library.detail', ['detail' => $transcript->captureSession->fresh()])->render();

        expect($html)->toContain('The budget is 50,000 riyals [Check amount: '.heardWords('خمستعش ألف ريال').']');

        // In an Urdu console the panel says it in Urdu, as the recording page does; Copy text stays as the files are.
        app()->setLocale('ur');
        $html = view('filament.library.detail', ['detail' => $transcript->captureSession->fresh()])->render();
        expect($html)->toContain('The budget is 50,000 riyals ['.__('Check amount').': '.heardWords('خمستعش ألف ريال').']')
            ->and(__('Check amount'))->not->toBe('Check amount')
            ->and(substr_count($html, '[Check amount: '))->toBe(1);
    });
});
