<?php

declare(strict_types=1);

use App\Services\CredentialVault;
use App\Services\InterfaceFlags;
use App\Services\Madad\Facts\Claim;
use App\Services\Madad\Facts\Gates;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\People;
use App\Services\Madad\Reading\Corrected;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NamedTopic;
use App\Services\TranscriptEditor;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Support/reading_world.php';

/*
| What only one of two engines heard is not saved as a fact of a person, on the whole way from the finished words to the file. The line
| keeps both readings, and what the person has confirmed stays. All people, days and prices are invented.
*/

beforeEach(function () {
    config(['madad.open' => true]);
    app(InterfaceFlags::class)->set(InterfaceFlags::MD_PEOPLE, true, 0, [], [], 'everyone');
    app(CredentialVault::class)->put('anthropic', 'api_key', 'sk-ant-test-1234567890');
    $this->model = new ReadCallJobModel;
    app()->instance(FactModel::class, $this->model);
    Queue::fake();
    $this->freezeSecond();
});

/** The second engine has heard other words in the first line, or is no longer asked about it (null). */
function heardTwiceSays(array $w, ?string $second): void
{
    $segments = $w['transcript']->refresh()->segments;
    unset($segments[0]['check']);
    $w['transcript']->update(['segments' => $second === null ? $segments : [[...$segments[0], 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]], ...array_slice($segments, 1)]]);
}

/** @return list<string> each fact of the file that can be opened: its kind, its value and the last day that keeps it */
function heardTwiceFacts(array $w): array
{
    return array_map(fn (array $fact): string => trim($fact['kind'].' '.($fact['value']['value'] ?? '').' '.($fact['value']['due'] ?? '')), readJobDoor($w)->facts());
}

it('saves no promise whose day only one engine heard, and keeps both readings of the line', function (string $line, string $second) {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobFile();
    $one = readJobCall($w, [['Me', $line], ['Client', 'Good.']]);
    readJobRun();
    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21']);

    $two = readJobCall($w, [['Me', $line], ['Client', 'Good.']]);
    heardTwiceSays($two, $second);
    readJobRun();

    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21'])
        ->and(readJobSource($two))->state->toBe('read')->dropped->toBe(['unclear' => 1])
        ->and($two['transcript']->refresh()->segments[0])->toMatchArray(['text' => $line, 'check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]])
        ->and($one['session']->id)->not->toBe($two['session']->id);
})->with([
    'en: another day' => ['I will send the photos by 21 August.', 'I will send the photos by 25 August.'],
    'en: no month' => ['I will send the photos by 21 August.', 'I will send the photos by the 21st.'],
    'ar: another day' => ['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 25 أغسطس.'],
    'ar: no month' => ['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 21.'],
    'ur: another day' => ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔'],
    'ur: no month' => ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 21 تاریخ تک تصویریں بھیج دوں گا۔'],
]);

it('shows the way to a line whose thing it does not keep, and is told no thing of it for the next call', function (string $line, string $second) {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', $line], ['Client', 'Good.'], ['Me', 'The app is three thousand riyals.']]);
    heardTwiceSays($w, $second);
    readJobRun();
    $rows = fn (): array => People::one($w['client']->refresh())['not_heard'] ?? [];

    expect(heardTwiceFacts($w))->toBe(['price 3000'])->and($rows())->toHaveCount(1)->and($rows()[0])->toMatchArray(['kind' => 'call', 'recording_id' => $w['session']->id, 'start_ms' => 0])
        ->and(array_column(readJobDoor($w)->topics(), 'kind'))->toBe(['price']);

    // The person puts the words right: nothing is unclear any more, and what is known is what it was.
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => $second]);
    readJobRun();
    expect($rows())->toBe([])->and(heardTwiceFacts($w))->toBe(['price 3000']);
})->with([
    'en' => ['I will send the photos by 21 August.', 'I will send the photos by 25 August.'],
    'ar' => ['سأرسل الصور يوم 21 أغسطس.', 'سأرسل الصور يوم 25 أغسطس.'],
    'ur' => ['میں 21 اگست تک تصویریں بھیج دوں گا۔', 'میں 25 اگست تک تصویریں بھیج دوں گا۔'],
]);

it('takes a promise out of the file when the second engine comes late, and brings it back when it hears the same', function () {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', 'I will send the photos by 21 August.'], ['Client', 'Good.']]);
    readJobRun();
    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21']);

    heardTwiceSays($w, 'I will send the photos by 25 August.');
    readJobRun();
    expect(heardTwiceFacts($w))->toBe([]);

    heardTwiceSays($w, 'I will send photos by August 21.');
    readJobRun();
    expect(heardTwiceFacts($w))->toBe(['promise 21-8 2027-08-21'])->and($this->model->asked)->toBe(1);
});

it('keeps what the person has confirmed, whatever a second engine hears later', function (string $line, string $second, string $fact) {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', $line], ['Client', 'I must think about it.'], ['Me', 'The app is three thousand riyals.']]);
    readJobRun();
    $said = array_find(readJobDoor($w)->facts(), fn (array $one): bool => $one['source']['line'] === 0);
    expect(readJobDoor($w)->confirm($said['id']))->toBeTrue();

    heardTwiceSays($w, $second);
    readJobRun();
    expect(heardTwiceFacts($w))->toContain($fact);

    // Another line is corrected: the whole call is looked at once more.
    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [2 => 'The app is four thousand riyals.']);
    readJobRun();
    expect(heardTwiceFacts($w))->toContain($fact)->toContain('price 4000')->and($this->model->asked)->toBe(1);
})->with([
    'a promise' => ['I will send the photos by 21 August.', 'I will send the photos by 25 August.', 'promise 21-8 2027-08-21'],
    'a price' => ['The website is five thousand riyals.', 'The website is nine thousand riyals.', 'price 5000'],
]);

it('believes the words of the person: a line they corrected has no second reading any more', function () {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', 'I will send the photos by 21 August.'], ['Client', 'Good.']]);
    readJobRun();
    heardTwiceSays($w, 'I will send the photos by 25 August.');
    readJobRun();
    expect(heardTwiceFacts($w))->toBe([]);

    app(TranscriptEditor::class)->edit($w['transcript']->refresh(), [0 => 'I will send the photos by 25 August.']);
    readJobRun();

    expect($w['transcript']->refresh()->segments[0])->not->toHaveKey('check')
        ->and(heardTwiceFacts($w))->toBe(['promise 25-8 2027-08-25'])->and($this->model->asked)->toBe(1);
});

it('never proves the price of one thing with the equal price of the other when the second engine comes late', function (string $second, array $stays) {
    $this->travelTo('2027-08-03 10:00:00');
    $w = readJobCall(readJobFile(), [['Me', 'The website is fifty thousand riyals, the app is fifty thousand riyals.'], ['Client', 'I must think about it.']]);
    readJobRun();
    $prices = function () use ($w): array {
        $slugs = array_column(readJobDoor($w)->topics(), 'slug', 'id');

        return array_map(fn (array $fact): string => ($slugs[$fact['topic_id'] ?? ''] ?? '-').' '.$fact['value']['value'], readJobDoor($w)->facts());
    };
    expect($prices())->toEqualCanonicalizing(['website-price 50000', 'app-price 50000']);

    heardTwiceSays($w, $second);
    readJobRun();

    expect($prices())->toEqualCanonicalizing($stays)->and($this->model->asked)->toBe(1);
})->with([
    'another sum for the first' => ['The website is fifteen thousand riyals, the app is fifty thousand riyals.', ['app-price 50000']],
    'another sum for the second' => ['The website is fifty thousand riyals, the app is fifteen thousand riyals.', ['website-price 50000']],
    'the same sums in other words' => ['Website fifty thousand riyals and app fifty thousand riyals.', ['website-price 50000', 'app-price 50000']],
]);

/** What a fact of the whole line still says after the second engine came late: "website 50000", with "-" for no thing; null: nothing. */
function heardTwiceLate(string $lang, string $kind, ?string $topic, string $text, string $second): ?string
{
    $line = static fn (?string $second): Line => new Line(ref: 'L1', text: $text, side: 'me', speaker: 'Me', language: $lang, index: 0, startMs: 0, endMs: 4000, second: $second);
    $gates = static function (Claim $claim, Line $line): ?array {
        $found = Gates::run('call', [$line], [$claim])->facts[0] ?? null;

        return $found === null ? null : [...$found->columns(), 'topic_id' => $claim->topic];
    };
    $topics = [];
    foreach (['website' => ['en' => 'Website', 'ar' => 'الموقع', 'ur' => 'ویب سائٹ'], 'app' => ['en' => 'App', 'ar' => 'التطبيق', 'ur' => 'ایپ']] as $id => $names) {
        $topics[$id] = NamedTopic::known(['id' => $id, 'slug' => $id, 'kind' => 'price', 'names' => $names, 'words' => [], 'holds' => [], 'made_by' => 'ai', 'made_at' => now(), 'confirmed_at' => null, 'asked_at' => null]);
    }
    $was = $gates(new Claim('L1', $text, $kind, 'offered', topic: $topic, topicWords: ($topics[$topic ?? ''] ?? null)?->all() ?? []), $line(null)) ?? throw new LogicException("The gates refuse: {$text}");
    $now = (new Corrected($topics))->read([...$was, 'answer' => null, 'source' => ['line' => 0, 'quote_start' => $was['quote_start']]], $line($second), fn (Claim $claim): ?array => $gates($claim, $line($second)));

    return $now === null ? null : ($now['topic_id'] ?? '-').' '.$now['value']['value'];
}

it('looks a value up again only at its own place', function (string $lang, string $kind, string $text, string $first, string $second, string $value) {
    expect(heardTwiceLate($lang, $kind, 'website', $text, $first))->toBeNull()
        ->and(heardTwiceLate($lang, $kind, 'app', $text, $first))->toBe("app {$value}")
        ->and(heardTwiceLate($lang, $kind, 'website', $text, $second))->toBe("website {$value}")
        ->and(heardTwiceLate($lang, $kind, 'app', $text, $second))->toBeNull()
        ->and(heardTwiceLate($lang, $kind, null, $text, $first))->toBeNull()
        ->and(heardTwiceLate($lang, $kind, null, $text, $second))->toBeNull()
        ->and(heardTwiceLate($lang, $kind, 'website', $text, $text))->toBe("website {$value}")
        ->and(heardTwiceLate($lang, $kind, null, $text, $text))->toBe("- {$value}");
})->with([
    'en: a price' => ['en', 'price', 'The website is 50,000 riyals and the app is 50,000 riyals.', 'The website is 15,000 riyals and the app is 50,000 riyals.', 'The website is 50,000 riyals and the app is 15,000 riyals.', '50000'],
    'ar: a price' => ['ar', 'price', 'الموقع بـ 50000 ريال والتطبيق بـ 50000 ريال.', 'الموقع بـ 15000 ريال والتطبيق بـ 50000 ريال.', 'الموقع بـ 50000 ريال والتطبيق بـ 15000 ريال.', '50000'],
    'ur: a price' => ['ur', 'price', 'ویب سائٹ 50000 ریال کی ہے اور ایپ 50000 ریال کی ہے۔', 'ویب سائٹ 15000 ریال کی ہے اور ایپ 50000 ریال کی ہے۔', 'ویب سائٹ 50000 ریال کی ہے اور ایپ 15000 ریال کی ہے۔', '50000'],
]);

it('takes no day of another thing when the second engine comes late', function (string $lang, string $text, string $second) {
    expect(heardTwiceLate($lang, 'date', 'website', $text, $second))->toBeNull();
})->with([
    'en: another day' => ['en', 'The website is ready on 21 August and the app is ready on 21 August.', 'The website is ready on 25 August and the app is ready on 21 August.'],
    'en: no month' => ['en', 'The website is ready on 21 August and the app is ready on 21 August.', 'The website is ready on the 21st and the app is ready on 21 August.'],
    'ar: another day' => ['ar', 'الموقع جاهز يوم 21 أغسطس والتطبيق جاهز يوم 21 أغسطس.', 'الموقع جاهز يوم 25 أغسطس والتطبيق جاهز يوم 21 أغسطس.'],
    'ur: another day' => ['ur', 'ویب سائٹ 21 اگست کو تیار ہوگی اور ایپ 21 اگست کو تیار ہوگی۔', 'ویب سائٹ 25 اگست کو تیار ہوگی اور ایپ 21 اگست کو تیار ہوگی۔'],
]);
