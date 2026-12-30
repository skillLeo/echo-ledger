<?php

declare(strict_types=1);

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Filament\Infolists\TranscriptPlayerEntry;
use App\Filament\Support\V2CopyForAi;
use App\Http\Resources\TranscriptResource;
use App\Models\AccountExport;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\TranscriptRevision;
use App\Services\Accounts\AccountExporter;
use App\Services\AiExport\AiExportBuilder;
use App\Services\CredentialVault;
use App\Services\DoubleCheck;
use App\Services\InterfaceFlags;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Answering\CallWords;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\Reading\FactModel;
use App\Services\SettingsRepository;
use App\Services\TranscriptEditor;
use App\Services\TranscriptExporter;
use App\Stt\Audio\AudioPrep;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\Api\Support\Fixtures;
use Tests\Feature\Api\Support\InteractsWithDeviceApi;

require_once __DIR__.'/Support/draft_world.php';

uses(InteractsWithDeviceApi::class);

/*
| Two engines that wrote nearly the same words can still have heard another number, day or "not": "by 21 August" and "by 25 August"
| have 9 of 10 words the same. Then the second text stays with the line, for Madad only: its gates see the doubt, its answer page may
| quote it as not sure, and nobody finds anything new in a transcript, in the console, in an app or in a file. All people, days and prices are invented.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    app(CredentialVault::class)->put('groq', 'api_key', 'gsk_test_key_1234567890');
    app(SettingsRepository::class)->set('accuracy.double_check', true);
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    app()->instance(AudioPrep::class, new class(app(SettingsRepository::class)) extends AudioPrep
    {
        public function available(): bool
        {
            return true;
        }

        public function extractChannel(string $input, ?int $channel, string $out): string
        {
            file_put_contents($out, 'side');

            return $out;
        }

        public function cut(string $wav, float $startS, float $endS, string $out): string
        {
            file_put_contents($out, 'clip');

            return $out;
        }
    });
    Queue::fake();
    $this->freezeSecond();
    $this->travelTo('2027-08-03 10:00:00');
});

/** A finished call of a person's file, with its sound: the first engine was not sure of the first word of each line. */
function secondCall(object $test, array $said): array
{
    $w = readJobCall(readJobFile(), $said);
    $words = fn (string $text): array => array_map(fn (string $word, int $n): array => ['text' => $word, 'start_ms' => 0, 'end_ms' => 500, 'confidence' => $n === 0 ? 0.2 : 0.95], explode(' ', $text), array_keys(explode(' ', $text)));
    $w['transcript']->update(['provider' => 'assemblyai', 'segments' => array_map(fn (array $line): array => [...$line, 'words' => $words($line['text'])], $w['transcript']->segments)]);
    $test->makeReadyRecording($w['session'], Fixtures::audio(4000));

    return $w;
}

/** The second engine hears the lines again and writes [$heard], one after the other; null is a clip that did not get there. */
function secondHears(array $w, ?string ...$heard): array
{
    test()->resetHttpFakes();
    Http::fake(['api.groq.com/*' => function () use (&$heard) {
        $text = array_shift($heard);

        return $text === null ? Http::response(['error' => ['message' => 'gone']], 400) : Http::response(['task' => 'transcribe', 'language' => 'english', 'duration' => 2.6, 'text' => $text,
            'segments' => [['id' => 0, 'start' => 0.0, 'end' => 2.6, 'text' => $text, 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]], 'words' => []], 200);
    }]);

    return app(DoubleCheck::class)->run($w['transcript']->refresh());
}

/** @return list<string> each fact of the file that can be opened: its kind and its value */
function secondFacts(array $w): array
{
    return array_map(fn (array $fact): string => $fact['kind'].' '.($fact['value']['value'] ?? ''), readJobDoor($w)->facts());
}

/** Everything of a finished transcript that a person or an app can get, word for word. */
function secondIsShown(array $w): string
{
    $transcript = $w['transcript']->refresh();
    $session = CaptureSession::acrossPeople()->findOrFail($transcript->capture_session_id);
    $files = array_map(fn (string $format): string => app(TranscriptExporter::class)->export($transcript, $format)['body'] ?? '', ['txt', 'md', 'srt', 'vtt', 'json', 'html']);

    return (string) json_encode([
        'api' => (new TranscriptResource($transcript))->resolve(request()),
        'console' => TranscriptPlayerEntry::payload($session),
        'files' => $files,
        'copy' => V2CopyForAi::lines($session, 0.5),
        'ai' => app(AiExportBuilder::class)->package($session, $transcript),
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PARTIAL_OUTPUT_ON_ERROR);
}

/** The files of an account's export, as one text. */
function secondAccountExport(object $test, array $w): string
{
    $export = AccountExport::query()->create(['user_id' => $w['user']->id, 'status' => 'making']);
    app(AccountExporter::class)->build($export);
    $path = tempnam(sys_get_temp_dir(), 'zip');
    file_put_contents($path, $test->get((string) $export->fresh()->downloadUrl())->assertOk()->streamedContent());
    $zip = new ZipArchive;
    expect($zip->open($path))->toBeTrue();
    $all = '';
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $all .= $zip->getNameIndex($i)."\n".$zip->getFromIndex($i)."\n";
    }
    $zip->close();
    unlink($path);

    return $all;
}

/** The first word of a line is the one the engine was not sure of, so what is quoted from it is sure: only a second engine can tell. */
const SECOND_DAY = ['Well, I will send all the new photos to you by 21 August.', 'Well, I will send all the new photos to you by 25 August.'];

const SECOND_PRICE = ['So the website is five thousand riyals.', 'So the website is nine thousand riyals.'];

it('keeps the second reading of a line that is nearly the same when a number, a day, a time or a "not" is different in it', function (string $first, string $second) {
    $w = secondCall($this, [['Me', $first]]);
    expect(DoubleCheck::agrees($first, $second))->toBeTrue('else it is kept already');

    expect(secondHears($w, $second))->toMatchArray(['checked' => 1, 'disagreements' => 0, 'failed' => 0]);

    $line = $w['transcript']->refresh()->segments[0];
    expect($line)->toMatchArray(['text' => $first, 'second_reading' => ['provider' => 'groq', 'text' => $second]])->not->toHaveKey('check')
        ->and(Lines::ofCall([$line])[0]->second)->toBe($second);
})->with([
    'en: a day' => SECOND_DAY,
    'en: a month' => ['I will send all the new photos to you by 21 August.', 'I will send all the new photos to you by the 21st.'],
    'en: a price' => SECOND_PRICE,
    'en: a time' => ['Let us meet at the new office at 3 pm.', 'Let us meet at the new office at 5 pm.'],
    'en: a not' => ['We can do the whole website for you before the summer.', 'We cannot do the whole website for you before the summer.'],
    'ar: a day' => ['سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس.', 'سأرسل كل الصور الجديدة إلى المكتب يوم 25 أغسطس.'],
    'ar: a month' => ['سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس.', 'سأرسل كل الصور الجديدة إلى المكتب يوم 21.'],
    'ar: a price' => ['سعر الموقع الجديد خمسة آلاف ريال.', 'سعر الموقع الجديد تسعة آلاف ريال.'],
    'ar: a not' => ['نقدر نسلم الموقع كله قبل نهاية الصيف.', 'ما نقدر نسلم الموقع كله قبل نهاية الصيف.'],
    'ur: a day' => ['میں 21 اگست تک نئی تصویریں بھیج دوں گا۔', 'میں 25 اگست تک نئی تصویریں بھیج دوں گا۔'],
    'ur: a month' => ['میں 21 اگست تک ساری نئی تصویریں بھیج دوں گا۔', 'میں 21 تاریخ تک ساری نئی تصویریں بھیج دوں گا۔'],
    'ur: a price' => ['نئی ویب سائٹ پانچ ہزار ریال کی ہے۔', 'نئی ویب سائٹ نو ہزار ریال کی ہے۔'],
    'ur: a not' => ['ہم گرمیوں سے پہلے پوری ویب سائٹ بنا سکتے ہیں۔', 'ہم گرمیوں سے پہلے پوری ویب سائٹ نہیں بنا سکتے ہیں۔'],
]);

it('keeps nothing when only the way of writing is different', function (string $first, string $second) {
    $w = secondCall($this, [['Me', $first]]);
    $before = $w['transcript']->refresh()->segments;

    expect(DoubleCheck::agrees($first, $second))->toBeTrue()
        ->and(secondHears($w, $second))->toMatchArray(['checked' => 1, 'disagreements' => 0])
        ->and($w['transcript']->refresh()->segments)->toBe($before);
})->with([
    'en: the same' => ['I will send all the new photos to you by 21 August.', 'i will send all the new photos to you by 21 August'],
    'en: a number in words' => ['We need all of the five new photos for you.', 'We need all of the 5 new photos for you.'],
]);

it('keeps the line in doubt, with what was heard there, when a name or an ordinary word is different', function (string $first, string $second) {
    $w = secondCall($this, [['Me', $first]]);
    [$before] = $w['transcript']->refresh()->segments;

    expect(DoubleCheck::agrees($first, $second))->toBeTrue()
        ->and(secondHears($w, $second))->toMatchArray(['checked' => 1, 'disagreements' => 0])
        ->and($w['transcript']->refresh()->segments)->toBe([[...$before, 'not_heard_again' => true, 'second_reading' => ['provider' => 'groq', 'text' => $second]]]);
})->with([
    'en: a name' => ['Please send all the new photos to Khalid today.', 'Please send all the new photos to Walid today.'],
    'en: a word' => ['I will send you all the photos by 21 August.', 'I will send you all the quotas by 21 August.'],
    'ar: a name' => ['أرسل كل الصور الجديدة إلى خالد اليوم.', 'أرسل كل الصور الجديدة إلى وليد اليوم.'],
    'ur: a name' => ['آج ساری نئی تصویریں خالد کو بھیج دیں۔', 'آج ساری نئی تصویریں ولید کو بھیج دیں۔'],
]);

it('shows a line that is really different as before, and gives it no second reading beside that', function () {
    $w = secondCall($this, [['Me', SECOND_PRICE[0]]]);

    expect(secondHears($w, 'He said something else entirely.'))->toMatchArray(['disagreements' => 1])
        ->and($w['transcript']->refresh()->segments[0])->not->toHaveKey('second_reading')
        ->toMatchArray(['check' => ['provider' => 'groq', 'label' => SttProviderKey::Groq->getLabel(), 'text' => 'He said something else entirely.']]);
});

it('keeps nothing and changes nothing while Madad is shut', function () {
    $w = secondCall($this, [['Me', SECOND_DAY[0]]]);
    config(['madad.open' => false]);
    $before = $w['transcript']->refresh()->segments;

    expect(secondHears($w, SECOND_DAY[1]))->toBe(['provider' => 'groq', 'checked' => 1, 'disagreements' => 0, 'failed' => 0, 'at' => now()->toAtomString()])
        ->and($w['transcript']->refresh()->segments)->toBe($before);
});

it('saves no fact that only one engine heard, and saves it when both heard the same', function (string $line, string $second, string $fact) {
    $same = secondCall($this, [['Me', $line], ['Client', 'Good.']]);
    secondHears($same, $line, 'Good.');
    readJobRun();
    expect(secondFacts($same))->toBe([$fact]);

    $other = secondCall($this, [['Me', $line], ['Client', 'Good.']]);
    secondHears($other, $second, 'Good.');
    readJobRun();
    expect(secondFacts($other))->toBe([])
        ->and(readJobSource($other))->state->toBe('read')->dropped->toBe(['unclear' => 1]);
})->with([
    'en: a day' => [...SECOND_DAY, 'promise 21-8'],
    'en: a price' => [...SECOND_PRICE, 'price 5000'],
    'ar: a day' => ['طيب سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس.', 'طيب سأرسل كل الصور الجديدة إلى المكتب يوم 25 أغسطس.', 'promise 21-8'],
    'ur-Latn: a day' => ['Acha Main 21 August tak aap ko sab tasveerein bhej doon ga.', 'Acha Main 25 August tak aap ko sab tasveerein bhej doon ga.', 'promise 21-8'],
]);

it('holds every kind of fact back at the gates, in each language', function (string $first, string $second, string $quote, string $kind) {
    $gate = function (string $heard) use ($first, $quote, $kind): array {
        $w = secondCall($this, [['Me', $first]]);
        secondHears($w, $heard);
        $passed = Gates::run('call', Lines::ofCall($w['transcript']->refresh()->segments), [new Claim('L1', $quote, $kind, 'said')], now());

        return [count($passed->facts), $passed->dropped];
    };

    expect($gate($first))->toBe([1, []])->and($gate($second))->toBe([0, ['unclear' => 1]]);
})->with([
    'en: a price' => [...SECOND_PRICE, 'the website is five thousand riyals', 'price'],
    'en: a condition' => ['Well, we begin only if the first half is paid by 21 August.', 'Well, we begin only if the first half is paid by 25 August.', 'we begin only if the first half is paid by 21 August', 'condition'],
    'en: a not' => ['Well, if it rains we can do the roof before the summer.', 'Well, if it rains we cannot do the roof before the summer.', 'if it rains we can do the roof before the summer', 'condition'],
    'ar: a price' => ['طيب سعر الموقع الجديد خمسة آلاف ريال.', 'طيب سعر الموقع الجديد تسعة آلاف ريال.', 'سعر الموقع الجديد خمسة آلاف ريال', 'price'],
    'ar: a promise' => ['طيب سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس.', 'طيب سأرسل كل الصور الجديدة إلى المكتب يوم 21.', 'سأرسل كل الصور الجديدة إلى المكتب يوم 21 أغسطس', 'promise'],
    'ur: a price' => ['اچھا نئی ویب سائٹ پانچ ہزار ریال کی ہے۔', 'اچھا نئی ویب سائٹ نو ہزار ریال کی ہے۔', 'نئی ویب سائٹ پانچ ہزار ریال کی ہے', 'price'],
    'ur: a promise' => ['اچھا میں 21 اگست تک نئی تصویریں بھیج دوں گا۔', 'اچھا میں 25 اگست تک نئی تصویریں بھیج دوں گا۔', 'میں 21 اگست تک نئی تصویریں بھیج دوں گا', 'promise'],
]);

it('takes no doubt away for what the second engine wrote in Hindi letters: it only sounds like the same price', function () {
    $first = 'اچھا نئی ویب سائٹ سات ہزار ریال کی ہے۔';
    $says = function (array $w): array {
        $line = $w['transcript']->refresh()->segments[0];
        $passed = Gates::run('call', Lines::ofCall([$line]), [new Claim('L1', 'نئی ویب سائٹ سات ہزار ریال کی ہے', 'price', 'said')], now());

        return [$line['check']['text'] ?? null, count($passed->facts), $passed->dropped];
    };
    $gate = function (string $heard) use ($first, $says): array {
        $w = secondCall($this, [['Me', $first]]);
        secondHears($w, $heard);

        return $says($w);
    };

    expect($gate('अच्छा नई वेब साइट सात हज़ार रियाल की है।'))->toBe([null, 0, ['unclear' => 1]])
        ->and($gate('اچھا نئی ویب سائٹ सात ہزار ریال کی ہے۔'))->toBe([null, 0, ['unclear' => 1]])
        // The number is the same in what stands under the line, too.
        ->and($gate('अच्छा नई साइट सात हज़ार रियाल की है।'))->toBe(['اچھا نئی سائٹ سات ہزار ریال کی ہے۔', 0, ['unclear' => 1]])
        ->and($gate('अच्छा नई वेब साइट नौ हज़ार रियाल की है।'))->toBe(['اچھا نئی ویب سائٹ نو ہزار ریال کی ہے۔', 0, ['unclear' => 1]])
        // In Urdu letters it was heard twice, also with a Hindi full stop behind it.
        ->and($gate($first))->toBe([null, 1, []])
        ->and($gate('اچھا نئی ویب سائٹ سات ہزار ریال کی ہے।'))->toBe([null, 1, []]);

    // Nor does a correction that is taken back make it any surer.
    $w = secondCall($this, [['Me', $first]]);
    secondHears($w, 'अच्छा नई वेब साइट सात हज़ार रियाल की है।');
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'اچھا نئی ویب سائٹ نو ہزار ریال کی ہے۔']);
    app(TranscriptEditor::class)->restoreOriginal($w['transcript']->refresh());
    expect($says($w))->toBe([null, 0, ['unclear' => 1]]);
});

it('puts no price on the page of a call that only one engine heard', function () {
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PAGE, true, 0, [], [], 'everyone');
    app()->instance(PageWriter::class, new PretendPageWriter);
    app()->instance(SecondReader::class, new PretendSecondReader);
    $page = function (string $heard): array {
        $w = secondCall($this, [['Me', SECOND_PRICE[0]], ['Client', 'Okay, agreed.'], ['Me', 'I will send the photos.'], ['Client', 'Thank you.']]);
        secondHears($w, $heard, 'Okay, agreed.', 'I will send the photos.', 'Thank you.');
        draftWanted($w);
        draftRun();
        $seen = draftSeen($w);
        expect($seen['state'])->toBe('ready');

        return array_column(array_column($seen['page']['lines'], 'value'), 'money');
    };

    expect($page(SECOND_PRICE[0]))->toBe([500000])->and($page(SECOND_PRICE[1]))->toBe([]);
});

it('is not sure of a price on the answer page either', function () {
    $w = secondCall($this, [['Me', SECOND_PRICE[0]]]);
    $find = fn (int $money): ?array => (new CallWords($w['transcript']->refresh()->segments, 'en', '2027-08-03', 'SA'))->find(['money' => $money, 'unit' => 'SAR']);
    expect($find(500000)['sure'])->toBeTrue()->and($find(900000))->toBeNull(); // the unsure word is no number

    secondHears($w, SECOND_PRICE[1]);

    // Also the price that only the second engine heard is found, in its words, and says that nobody is sure.
    expect($find(500000))->toMatchArray(['quote' => SECOND_PRICE[0], 'sure' => false])
        ->and($find(900000))->toMatchArray(['quote' => SECOND_PRICE[1], 'sure' => false]);
});

it('looks at a call once more, for nothing, when the second reading comes after it was read', function () {
    $w = secondCall($this, [['Me', SECOND_DAY[0]], ['Me', SECOND_PRICE[0]], ['Client', 'I must think about it.']]);
    $w['transcript']->update(['meta' => ['double_check' => ['skipped' => 'limit_reached']]]);
    readJobRun();
    expect(secondFacts($w))->toEqualCanonicalizing(['promise 21-8', 'price 5000'])->and($this->model->asked)->toBe(1);
    $price = array_find(readJobDoor($w)->facts(), fn (array $fact): bool => $fact['kind'] === 'price');
    expect(readJobDoor($w)->confirm($price['id']))->toBeTrue();

    secondHears($w, SECOND_DAY[1], SECOND_PRICE[1], 'I must think about it.');
    readJobRun();

    // What the person said yes to is theirs: no engine takes it back.
    expect(secondFacts($w))->toBe(['price 5000'])->and($this->model->asked)->toBe(1);
});

it('drops the second reading of a line the person wrote, before and after it comes, and of no other', function () {
    $w = secondCall($this, [['Me', SECOND_DAY[0]], ['Me', SECOND_PRICE[0]]]);
    secondHears($w, SECOND_DAY[1], SECOND_PRICE[1]);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'I will send all the new photos to you by 25 August.']);
    $lines = $w['transcript']->refresh()->segments;
    expect($lines[0])->not->toHaveKey('second_reading')->and($lines[1])->toHaveKey('second_reading');
    readJobRun();
    expect(secondFacts($w))->toBe(['promise 25-8']);

    // The words the engine wrote come back, and what the other one heard with them.
    app(TranscriptEditor::class)->restoreOriginal($w['transcript']->refresh());
    expect($w['transcript']->refresh()->segments[0])->toHaveKey('second_reading');

    // Written while the second engine still listened.
    $late = secondCall($this, [['Me', SECOND_DAY[0]]]);
    test()->resetHttpFakes();
    Http::fake(['api.groq.com/*' => function () use ($late) {
        app(TranscriptEditor::class)->edit($late['transcript']->fresh(), [0 => 'I will send all the new photos to you by 22 August.']);

        return Http::response(['text' => SECOND_DAY[1], 'segments' => [['id' => 0, 'start' => 0.0, 'end' => 2.6, 'text' => SECOND_DAY[1], 'avg_logprob' => -0.2, 'compression_ratio' => 1.2, 'no_speech_prob' => 0.01]]], 200);
    }]);
    app(DoubleCheck::class)->run($late['transcript']->refresh());
    expect($late['transcript']->refresh()->segments[0])->not->toHaveKey('second_reading')->toMatchArray(['text' => 'I will send all the new photos to you by 22 August.']);
});

it('keeps what came when another clip gets lost, and goes by the last reading of a line when it listens twice', function () {
    $w = secondCall($this, [['Me', 'So the app is three thousand riyals.'], ['Me', SECOND_DAY[0]]]);
    expect(secondHears($w, null, SECOND_DAY[1]))->toMatchArray(['failed' => 1])
        ->and($w['transcript']->refresh()->segments[0])->not->toHaveKey('second_reading')
        ->and($w['transcript']->segments[1]['second_reading']['text'])->toBe(SECOND_DAY[1]);

    secondHears($w, 'So the app is three thousand riyals.', 'Something else entirely was said here.');
    $line = $w['transcript']->refresh()->segments[1];
    expect($line['check']['text'])->toBe('Something else entirely was said here.')->and($line)->not->toHaveKey('second_reading');

    secondHears($w, 'So the app is three thousand riyals.', SECOND_DAY[1]);
    $line = $w['transcript']->refresh()->segments[1];
    // What people see stays; Madad goes by what was heard last.
    expect($line['second_reading']['text'])->toBe(SECOND_DAY[1])->and($line['check']['text'])->toBe('Something else entirely was said here.')
        ->and(Lines::ofCall([$line])[0]->second)->toBe(SECOND_DAY[1]);
});

it('listens to no more lines of a long call than before', function () {
    app(SettingsRepository::class)->set('groq.plan', 'developer'); // Groq's Free plan takes 10 a minute (GroqPacingTest), fewer than the most lines
    $w = secondCall($this, array_fill(0, 40, ['Me', SECOND_DAY[0]]));
    secondHears($w, ...array_fill(0, 40, SECOND_DAY[1]));

    expect(array_filter($w['transcript']->refresh()->segments, fn (array $line): bool => isset($line['second_reading'])))->toHaveCount(DoubleCheck::MAX_LINES);
});

it('shows nothing new to anybody: no app, no page of the console, no file, no copy and no export of the account has it', function () {
    $w = secondCall($this, [['Me', SECOND_DAY[0]], ['Client', SECOND_PRICE[0]], ['Me', 'Send it to Farah']]);
    secondHears($w, SECOND_DAY[1], SECOND_PRICE[1], 'He wants another thing');
    // An older version of the words keeps its lines as they were.
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => 'Send it to Sara']);
    $lines = $w['transcript']->refresh()->segments;
    expect($lines[0])->toHaveKey('second_reading')->and($lines[1])->toHaveKey('second_reading');
    $shown = secondIsShown($w);
    [$device, $token] = $this->enroll($w['user']);
    $answer = $this->asToken($token)->getJson('/api/transcripts/'.$w['transcript']->id)->assertOk()->getContent();
    $export = secondAccountExport($this, $w);

    foreach ([$shown, $answer, $export] as $given) {
        expect($given)->not->toContain('second_reading')->not->toContain('25 August')->not->toContain('nine thousand')->toContain('21 August');
    }
    expect($export)->toContain('transcript-history.json')->toContain('He wants another thing'); // what an old line had beside it, as before

    // And word for word what they get of the same lines without it.
    $bare = array_map(fn (array $line): array => array_diff_key($line, ['second_reading' => true]), $lines);
    DB::table('transcripts')->where('id', $w['transcript']->id)->update(['segments' => json_encode($bare, JSON_UNESCAPED_UNICODE)]);
    expect(secondIsShown($w))->toBe($shown)
        ->and($this->asToken($token)->getJson('/api/transcripts/'.$w['transcript']->id)->assertOk()->getContent())->toBe($answer);
});

it('goes with the recording, also out of the older versions of its words', function () {
    $w = secondCall($this, [['Me', SECOND_DAY[0]], ['Me', SECOND_PRICE[0]]]);
    secondHears($w, SECOND_DAY[1], SECOND_PRICE[1]);
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [1 => 'The website is four thousand riyals.']);
    $kept = fn (): int => DB::table('transcripts')->where('segments', 'like', '%25 August%')->count() + DB::table('transcript_revisions')->where('segments', 'like', '%25 August%')->count();
    expect($kept())->toBeGreaterThan(1)->and(TranscriptRevision::query()->where('transcript_id', $w['transcript']->id)->count())->toBe(2);

    // Deleted by the person; the bin is emptied, and the retention time is over.
    CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($w['session']->id)->update(['deleted_at' => now()->subDays(4000), 'media_erased_at' => now()->subDays(4000)]);
    $this->artisan('model:prune', ['--model' => [Transcript::class]])->assertSuccessful();

    expect($kept())->toBe(0)->and(Transcript::query()->where('capture_session_id', $w['session']->id)->where('kind', TranscriptKind::Final)->count())->toBe(0);
});
