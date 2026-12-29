<?php

declare(strict_types=1);

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Filament\Pages\Madad\Person;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientFact;
use App\Models\ClientFactSource;
use App\Models\ClientTopic;
use App\Models\Transcript;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\TranscriptEditor;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Feature\Security\Support\ApiClient;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

require_once __DIR__.'/Support/pack_world.php';

/*
| Where two engines heard another number, another day or another "not", Madad keeps nothing. The page of the project shows the way to
| the line instead, in the call where the words are put right: no value, no thing, nothing to press, and nothing of it is saved or
| stands anywhere else. All people, days and prices are invented.
*/

uses(ApiClient::class);

beforeEach(function (): void {
    ['user' => $this->person, 'file' => $this->file, 'calls' => $this->calls, 'topics' => $this->topics] = packStory();
    packDoor();
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');
});

afterEach(fn () => Fx::cleanupDisks());

/** What two engines heard in one place, by the language of the call. */
const NOT_HEARD_SAID = [
    'en' => ['I will pay for the logo by 21 December.', 'I will pay for the logo by 25 December.'],
    'ar' => ['سأدفع ثمن الشعار يوم 21 ديسمبر.', 'سأدفع ثمن الشعار يوم 25 ديسمبر.'],
    'ur' => ['میں لوگو کی رقم 21 دسمبر تک دے دوں گا۔', 'میں لوگو کی رقم 25 دسمبر تک دے دوں گا۔'],
];

/** The line at 5:10 of [$call] in both readings, behind the lines that are there. */
function notHeard(CaptureSession $call, string $first, ?string $second, string $lang = 'en', int $ms = 310_000): Transcript
{
    $words = $call->finalTranscript()->firstOrFail();
    $line = ['channel' => 2, 'speaker' => 'Client', 'start_ms' => $ms, 'end_ms' => $ms + 3000, 'text' => $first, 'language' => $lang,
        ...($second === null ? [] : ['check' => ['provider' => 'groq', 'label' => 'Groq', 'text' => $second]])];
    $words->update(['segments' => [...$words->segments ?? [], $line]]);

    return $words;
}

/** @return list<array<string, mixed>> what the apps get of it */
function notHeardRows(?Client $file = null): array
{
    return People::one(($file ?? test()->file)->refresh())['not_heard'] ?? [];
}

/** The rows of the page as they stand in it. @return list<string> */
function notHeardOnPage(): array
{
    preg_match_all('#<li class="pp-row pp-fact"[^>]*data-not-heard.*?</li>#s', Livewire::test(Person::class, ['project' => test()->file->id])->assertOk()->html(), $rows);

    return $rows[0];
}

/** Without tags and the marks around a value. */
function notHeardWords(string $html): string
{
    return trim((string) preg_replace(['/[\x{2066}-\x{2069}]/u', '/[\s\x{a0}]+/u'], ['', ' '], html_entity_decode(strip_tags(str_replace('<', ' <', $html)), ENT_QUOTES)));
}

function notHeardApi(User $user, string $path): TestResponse
{
    return test()->api(Fx::token(Fx::device($user)))->json('GET', "/api/madad/{$path}");
}

/** Every row that Madad keeps of a project. Its mark of the words that it looked at is as it always was: other words, another mark. */
function notHeardKept(): array
{
    return array_map(static fn (string $table): array => DB::table($table)->orderBy('id')->get()->map(static fn (object $row): array => Arr::except((array) $row, 'text_hash'))->all(),
        ['facts' => 'client_facts', 'topics' => 'client_topics', 'sources' => 'client_fact_sources', 'agreements' => 'client_agreements']);
}

it('shows that a line was not heard clearly, with the way to it and nothing else', function (string $lang, string $mark, string $call, string $hear): void {
    app()->setLocale($lang);
    [$one, $two] = NOT_HEARD_SAID[$lang];
    notHeard($this->calls['third'], $one, $two, $lang);
    [$row] = notHeardOnPage();

    expect(notHeardOnPage())->toHaveCount(1)->and(notHeardWords($row))->toStartWith($mark)->toContain($call)->toContain('5:10')->toEndWith($hear)
        ->and($row)->toContain("/{$this->calls['third']->id}")->toContain('?t=310000')->not->toContain('<button')->not->toContain('wire:click')->and(substr_count($row, '<a '))->toBe(1)
        // Neither of the two readings, no day and no thing: nothing here can be taken for known.
        ->and($row)->not->toContain($one)->not->toContain($two)->and(preg_match_all('/\d+/', notHeardWords($row), $numbers))->toBe(6)
        ->and($numbers[0])->toBe(['15', '2026', '10', '05', '5', '10']); // when the call was, and the minute in it
})->with([
    'en' => ['en', 'Not heard clearly', 'Call', 'Hear it'],
    'ar' => ['ar', 'لم أسمع هذه الكلمة بوضوح', 'مكالمة', 'استمع'],
    'ur' => ['ur', 'یہ لفظ صاف سنائی نہیں دیا', 'کال', 'سنیں'],
]);

it('shows it for a number, a day and a "not", and for nothing that both heard', function (string $lang, string $first, string $second, int $rows): void {
    notHeard($this->calls['third'], $first, $second, $lang);

    expect(notHeardRows())->toHaveCount($rows);
})->with([
    'a price' => ['en', 'The website is five thousand riyals.', 'The website is nine thousand riyals.', 1],
    'a day' => ['en', 'I will send the photos on Monday the 4th.', 'I will send the photos on Monday the 11th.', 1],
    'a not' => ['en', 'We will take the hosting.', 'We will not take the hosting.', 1],
    'a price in Arabic' => ['ar', 'الموقع بخمسة آلاف ريال.', 'الموقع بتسعة آلاف ريال.', 1],
    'a price in Urdu' => ['ur', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ نو ہزار ریال کی ہے۔', 1],
    'included' => ['en', 'The hosting is included.', 'The hosting is extra.', 1],
    'included in Arabic' => ['ar', 'الاستضافة مشمولة.', 'الاستضافة منفصلة.', 1],
    'included in Urdu' => ['ur', 'ہوسٹنگ شامل ہے۔', 'ہوسٹنگ الگ ہے۔', 1],
    'free' => ['en', 'The delivery is free.', 'The delivery is a fee.', 1],
    'cancelled' => ['en', 'We cancel the app.', 'We can sell the app.', 1],
    'included, with other stops' => ['ar', 'والتوصيل علينا ولا عليكم؟', 'والتوصيل علينا ولا عليكم', 0],
    'the same price, written another way' => ['en', 'The website is five thousand riyals.', 'The website is 5,000 riyals.', 0],
    'the same price in Arabic' => ['ar', 'الموقع بخمسة آلاف ريال.', 'الموقع ب 5000 ريال.', 0],
    'the same price in Urdu' => ['ur', 'ویب سائٹ پانچ ہزار ریال کی ہے۔', 'ویب سائٹ 5000 ریال کی ہے۔', 0],
    'another word that is no number' => ['en', 'I will send the photos tomorrow.', 'I will send the photo tomorrow.', 0],
]);

it('says nothing of a line that only one engine heard', function (): void {
    notHeard($this->calls['third'], 'The website is five thousand riyals.', null);
    notHeard($this->calls['third'], 'The app is five thousand riyals.', '   ', ms: 320_000);

    expect(notHeardRows())->toBe([])->and(notHeardOnPage())->toBe([])->and(People::one($this->file))->not->toHaveKey('not_heard');
});

it('changes nothing else: what is known, the counts, the lists and the pack of the next call are the same, and nothing is saved', function (): void {
    $seen = fn (): array => [Arr::except(People::one($this->file->refresh()), 'not_heard'), notHeardApi($this->person, 'projects')->assertOk()->json(), Known::of($this->file)->facts, Known::of($this->file)->door->heardIn($this->calls['third']->id), notHeardKept()];
    // The words of the calls are the same in both; the second reading is all that comes to them.
    $said = [[notHeard($this->calls['third'], 'The app is five thousand riyals.', null), 'The app is nine thousand riyals.'], [notHeard($this->calls['first'], NOT_HEARD_SAID['en'][0], null), NOT_HEARD_SAID['en'][1]]];
    $before = $seen();
    foreach ($said as [$words, $second]) {
        $lines = $words->segments;
        $lines[count($lines) - 1]['check'] = ['provider' => 'groq', 'label' => 'Groq', 'text' => $second];
        $words->update(['segments' => $lines]);
    }

    $after = $seen();

    expect($after)->toEqual($before)->and(notHeardRows())->toHaveCount(2);
    $this->actingAs($this->person, 'web');
    expect(notHeardOnPage())->toHaveCount(2)->and(notHeardKept())->toEqual($before[4]);
});

it('gives the apps the place and no word of it', function (): void {
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    $answer = notHeardApi($this->person, "projects/{$this->file->id}")->assertOk()->json('not_heard');

    expect($answer)->toBe([['kind' => 'call', 'recording_id' => $this->calls['third']->id, 'start_ms' => 310_000, 'end_ms' => 313_000,
        'at' => $this->calls['third']->started_at->copy()->addMilliseconds(310_000)->setTimezone('Asia/Riyadh')->toIso8601String(), 'playable' => true]]);
});

it('shows the hour as every fact of the call does, also after a pause over midnight', function (): void {
    $call = $this->calls['third'];
    $call->forceFill(['started_at' => packTime('2026-12-15 22:30'), 'pauses' => [['at_ms' => 1000, 'paused_ms' => 7_200_000], ['at_ms' => 400_000, 'paused_ms' => 60_000]]])->save();
    notHeard($call, ...[...NOT_HEARD_SAID['en'], 'en']);

    expect(notHeardRows()[0]['at'])->toBe('2026-12-16T00:35:10+03:00')->and(notHeardWords(notHeardOnPage()[0]))->toContain('Wed 16 Dec 2026, 12:35 AM')->toContain('minute 5:10');
});

it('opens the words when there is no sound any more', function (): void {
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    $this->calls['third']->forceFill(['audio_deleted_at' => now()])->save();

    expect(notHeardRows()[0]['playable'])->toBeFalse()->and(notHeardWords(notHeardOnPage()[0]))->toEndWith('Open');
});

it('goes when the person puts the line right, and stays when they put another one right', function (): void {
    $words = notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    $at = count($words->segments) - 1;
    notHeard($this->calls['third'], 'The app is five thousand riyals.', 'The app is nine thousand riyals.', ms: 320_000);

    app(TranscriptEditor::class)->edit($words->refresh(), [$at => 'I will pay for the logo by 25 December.']);
    expect(array_column(notHeardRows(), 'start_ms'))->toBe([320_000]);
    app(TranscriptEditor::class)->edit($words->refresh(), [$at + 1 => 'The app is nine thousand riyals.']);
    expect(notHeardRows())->toBe([]);
});

it('comes when the second engine is heard after the call was read, and goes with new words that both heard', function (): void {
    $words = notHeard($this->calls['third'], NOT_HEARD_SAID['en'][0], null);
    expect(notHeardRows())->toBe([]);

    $lines = $words->segments;
    $lines[count($lines) - 1]['check'] = ['provider' => 'groq', 'label' => 'Groq', 'text' => NOT_HEARD_SAID['en'][1]];
    $words->update(['segments' => $lines]);
    expect(notHeardRows())->toHaveCount(1);

    $lines[count($lines) - 1]['check']['text'] = $lines[count($lines) - 1]['text'];
    $words->update(['segments' => $lines]);
    expect(notHeardRows())->toBe([]);
});

it('speaks only of the words that were read and that the call shows', function (string $state): void {
    $old = notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    $source = ClientFactSource::query()->where('capture_session_id', $this->calls['third']->id)->firstOrFail();
    $source->update(['state' => $state]);
    expect(notHeardRows())->toHaveCount($state === 'read' ? 1 : 0);

    // Written down once more: the old words are gone, and the new ones are not read yet.
    $source->update(['state' => 'read']);
    $new = $old->replicate();
    $old->delete();
    $new->fill(['kind' => TranscriptKind::Final, 'status' => TranscriptStatus::Completed])->save();
    expect(notHeardRows())->toBe([]);
    $source->refresh()->update(['transcript_id' => $new->id, 'state' => 'read']);
    expect(notHeardRows())->toHaveCount(1);
})->with(['read', 'reading', 'waiting', 'failed', 'skipped']);

it('goes to Trash with its call, comes back with it and is deleted with it', function (): void {
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    $this->calls['third']->delete();
    expect(notHeardRows())->toBe([])->and(notHeardOnPage())->toBe([]);
    $this->calls['third']->restore();
    expect(notHeardRows())->toHaveCount(1);
    $this->calls['third']->forceDelete();
    expect(notHeardRows())->toBe([]);
});

it('is in no other file: not of the same person, not of another one', function (): void {
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    $other = Client::factory()->create(['user_id' => $this->person->id, 'workspace_id' => $this->file->workspace_id, 'name' => 'Omar Hassan', 'kind' => 'client']);
    $stranger = User::factory()->create();
    $theirs = Client::factory()->create(['user_id' => $stranger->id, 'name' => 'Omar Hassan', 'kind' => 'client']);

    expect(notHeardRows($other))->toBe([])->and(notHeardRows())->toHaveCount(1);

    // The person moves the call to the other file, before anything there was read.
    $this->calls['third']->update(['client_id' => $other->id]);
    expect(notHeardRows())->toBe([])->and(notHeardRows($other))->toBe([]);

    $this->actingAs($stranger, 'web');
    expect(notHeardRows($theirs))->toBe([]);
    notHeardApi($stranger, "projects/{$this->file->id}")->assertNotFound();
});

it('is shown in a file in which nothing else is known', function (): void {
    ClientFact::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->delete();
    ClientTopic::query()->withoutGlobalScopes()->where('client_id', $this->file->id)->delete();
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);

    expect(notHeardOnPage())->toHaveCount(1)->and(Livewire::test(Person::class, ['project' => $this->file->id])->html())->not->toContain('Madad knows nothing here yet');
});

it('shows the newest call first and never more than twenty', function (): void {
    foreach (range(0, 14) as $n) {
        notHeard($this->calls['first'], 'The app is five thousand riyals.', 'The app is nine thousand riyals.', ms: 100_000 + $n * 10_000);
        notHeard($this->calls['third'], 'The app is five thousand riyals.', 'The app is nine thousand riyals.', ms: 100_000 + $n * 10_000);
    }
    $rows = notHeardRows();

    expect($rows)->toHaveCount(20)->and(array_unique(array_column(array_slice($rows, 0, 15), 'recording_id')))->toBe([$this->calls['third']->id])
        ->and(array_column(array_slice($rows, 0, 3), 'start_ms'))->toBe([100_000, 110_000, 120_000])->and($rows[15]['recording_id'])->toBe($this->calls['first']->id);
});

it('finds an old line behind many newer calls in which both engines heard the same', function (): void {
    notHeard($this->calls['first'], ...[...NOT_HEARD_SAID['en'], 'en']);
    foreach (range(1, 25) as $n) {
        notHeard(packCall($this->file, '2026-12-16 10:00:'.str_pad((string) $n, 2, '0', STR_PAD_LEFT)), 'I will send the photos tomorrow.', 'I will send the photo tomorrow.');
    }

    expect(array_column(notHeardRows(), 'recording_id'))->toBe([$this->calls['first']->id]);
});

it('reads nothing from a line that is longer than any line can be', function (): void {
    $long = str_repeat('The website is five thousand riyals and the app is 300. ', 2000);
    notHeard($this->calls['third'], $long, $long.'Or nine thousand.');
    notHeard($this->calls['third'], 'The delivery is free.', str_repeat('The delivery is a fee. ', 5000), ms: 320_000);

    expect(notHeardRows())->toBe([]);
});

it('is not held up by a line in which an engine wrote the same words over and over', function (string $lang, string $again, string $end): void {
    foreach (range(0, 9) as $n) {
        notHeard($this->calls['third'], str_repeat($again.' ', 200), str_repeat($again.' ', 200).$end, $lang, 320_000 + $n * 1000);
        notHeard($this->calls['third'], $again, str_repeat($again.' ', 200).$end, $lang, 420_000 + $n * 1000);
    }
    // The time of the processor: what else the computer does meanwhile is not counted.
    $seconds = static fn (array $used): float => $used['ru_utime.tv_sec'] + $used['ru_utime.tv_usec'] / 1e6;
    $began = $seconds(getrusage());
    notHeardRows();

    expect($seconds(getrusage()) - $began)->toBeLessThan(5.0);
})->with([
    'en' => ['en', 'It is free and', 'gone'],
    'en, cancelled' => ['en', 'We cancel it and', 'gone'],
    'en, extra' => ['en', 'It costs extra and', 'gone'],
    'ar' => ['ar', 'التوصيل مجاني و', 'شكرا'],
    'ur' => ['ur', 'ڈیلیوری مفت ہے اور', 'شکریہ'],
]);

it('is one row where two people began in the same moment', function (): void {
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    notHeard($this->calls['third'], 'The app is five thousand riyals.', 'The app is nine thousand riyals.');

    expect(notHeardRows())->toHaveCount(1);
});

it('is as before while it is switched off', function (): void {
    notHeard($this->calls['third'], ...[...NOT_HEARD_SAID['en'], 'en']);
    foreach ([InterfaceFlags::MD_PEOPLE, InterfaceFlags::MD_WINDOW] as $flag) {
        app(InterfaceFlags::class)->set($flag, false, 0, [], []);
    }

    $this->get("/app/people/{$this->file->id}")->assertNotFound();
    notHeardApi($this->person, "projects/{$this->file->id}")->assertNotFound();
});
