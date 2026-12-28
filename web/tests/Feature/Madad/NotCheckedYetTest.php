<?php

declare(strict_types=1);

use App\Filament\Pages\Madad\People;
use App\Filament\Pages\Madad\Person;
use App\Models\Client;
use App\Models\ClientFact;
use App\Services\Madad\KnownForExport;
use App\Services\Madad\Shown\PeopleWords;
use Filament\Facades\Filament;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
| What a program read in a call or a paper, and nobody looked at, says so at its value on every page of the website: "Not
| checked yet", with Right, Fix, Not important and the way to the minute or the page behind one press. It never stands under
| "Last agreed", and a promise of that kind is never "it was due".
|
| The walk below looks for the planted values themselves, so a new line on one of these pages is found too. A new page is
| found by the list of files at the end.
*/

require_once __DIR__.'/Support/pack_world.php';

beforeEach(function (): void {
    ['user' => $this->person, 'file' => $this->file, 'calls' => $this->calls, 'paper' => $this->paper, 'topics' => $topics] = packStory();
    packDoor();
    $this->actingAs($this->person, 'web');
    Filament::setCurrentPanel('app');

    $topic = fn (string $slug, string $kind, string $name) => packTopic($this->file, $slug, $kind, ['en' => $name, 'ar' => $name, 'ur' => $name]);
    $riyals = static fn (int $amount): array => ['kind' => 'amount', 'value' => $amount, 'unit' => 'riyal'];
    $yes = ['answer' => ['segment_index' => 1, 'said_by' => 'them', 'quote' => 'Yes, fine.', 'start_ms' => 5000, 'end_ms' => 6000]];
    $this->planted = [
        // A line of a paper.
        '7,313' => packWritten($this->paper, $topic('hosting', 'price', 'Hosting'), 2, 'Hosting 7,313 riyals', ['value' => $riyals(7313)]),
        // Only said, offered, and said yes to in a call.
        '8,421' => packSaid($this->calls['third'], $topic('photos', 'price', 'Photos'), 61_000, 'Photos are 8,421.', ['value' => $riyals(8421)]),
        '6,617' => packSaid($this->calls['third'], $topic('support', 'price', 'Support'), 62_000, 'Support for 6,617.', ['status' => 'offered', 'value' => $riyals(6617)]),
        '9,238' => packSaid($this->calls['third'], $topic('printer', 'price', 'Printer'), 63_000, 'The printer is 9,238.', ['status' => 'accepted', 'said_by' => 'me', 'speaker' => 'Me', 'value' => $riyals(9238), ...$yes]),
        // Another price beside the deal of 5,000.
        '4,876' => packSaid($this->calls['third'], $topics['website'], 64_000, 'Make it 4,876.', ['status' => 'offered', 'value' => $riyals(4876)]),
        // Words without a value, and beside them a promise that the person looked at: the one says nothing about the other.
        '7,531' => packSaid($this->calls['third'], $terms = $topic('terms', 'condition', 'Terms'), 66_000, 'Only if you pay 7,531 first.'),
        // A promise whose day is over.
        '3 December' => packSaid($this->calls['second'], $topic('contract', 'promise', 'Contract'), 65_000, 'You get the contract by the third.', ['value' => ['kind' => 'date', 'value' => '3-12', 'unit' => '2026', 'due' => '2026-12-03']]),
    ];
    packSaid($this->calls['second'], $terms, 67_000, 'We start on the tenth.', ['kind' => 'promise', 'verdict' => 'right', 'confirmed_at' => $this->calls['second']->started_at->copy()->addHour(),
        'value' => ['kind' => 'date', 'value' => '10-1', 'unit' => '2027', 'due' => '2027-01-10']]);
});

/** @return array<string, Testable> every page of the website that shows a fact, by its name */
function notCheckedPages(string $file): array
{
    return [
        'the list of people' => Livewire::test(People::class),
        ...array_combine(array_map(static fn (string $tab): string => "one person, {$tab}", Person::TABS),
            array_map(static fn (string $tab): Testable => Livewire::withQueryParams(['tab' => $tab])->test(Person::class, ['project' => $file]), Person::TABS)),
    ];
}

function notCheckedDom(string $html): DOMXPath
{
    $page = new DOMDocument;
    @$page->loadHTML('<?xml encoding="utf-8"?>'.preg_replace('/[\x{2066}-\x{2069}]/u', '', $html));

    return new DOMXPath($page);
}

/**
 * Where [$value] stands on the page: the nearest place that says it is not checked, or null for one that says nothing.
 *
 * @return list<DOMElement|null>
 */
function notCheckedPlaces(DOMXPath $page, string $value): array
{
    $places = [];
    foreach ($page->query('//text()[not(ancestor::script or ancestor::style or ancestor::template)]') as $text) {
        if (str_contains((string) preg_replace('/[\s\x{a0}]+/u', ' ', $text->textContent), $value)) {
            $place = $page->query('ancestor::*[@data-unchecked][1]', $text)->item(0);
            $places[] = $place instanceof DOMElement ? $place : null;
        }
    }

    return $places;
}

it('says at every value that nobody has looked at it, on every page', function (string $language): void {
    app()->setLocale($language);
    $mark = PeopleWords::in($language)->w('fact.notChecked');
    $seen = [];
    foreach (notCheckedPages($this->file->id) as $name => $page) {
        $dom = notCheckedDom($page->assertOk()->html());
        foreach ($this->planted as $value => $fact) {
            $value = $value === '3 December' ? ['en' => '3 December', 'ar' => '3 ديسمبر', 'ur' => '3 دسمبر'][$language] : (string) $value;
            foreach (notCheckedPlaces($dom, $value) as $place) {
                expect($place)->not->toBeNull("{$name} shows {$value} and does not say that nobody has looked at it")
                    // The words themselves, not only a colour or a sign.
                    ->and($place->textContent)->toContain($mark);
                $seen[$fact->id][] = $name;
            }
        }
    }
    // The page of a person has all of them, the list the most urgent ones.
    expect(count($seen))->toBe(count($this->planted))->and(array_merge(...array_values($seen)))->toContain('the list of people')->toContain('one person, facts');
})->with(['en', 'ar', 'ur']);

it('puts nothing of it under "Last agreed", in the number of deals or in a promise that is due', function (): void {
    $list = notCheckedDom(Livewire::test(People::class)->html());
    $under = static fn (string $head): string => $list->query("//dl/div[dt[normalize-space()='{$head}']]/dd")->item(0)->textContent;
    expect($under('Last agreed'))->toContain('5,000')->and($under('To settle'))->toContain('Contract');
    foreach (array_keys($this->planted) as $value) {
        expect($under('Last agreed'))->not->toContain((string) $value);
    }
    expect($list->query("//*[contains(@class, 'pp-foot')]")->item(0)->textContent)->toContain('1 agreed');

    $page = Livewire::test(Person::class, ['project' => $this->file->id])->html();
    expect($page)->not->toContain('it was due')->and(notCheckedDom($page)->query("//li[@data-unchecked]//*[@data-state='agreed' or @data-state='changed']")->length)->toBe(0);
    // Once the person said that it was promised, its day counts.
    Livewire::test(Person::class, ['project' => $this->file->id])->call('right', $this->planted['3 December']->id);
    expect((string) preg_replace('/[\x{2066}-\x{2069}]/u', '', Livewire::test(Person::class, ['project' => $this->file->id])->html()))->toContain('it was due Thursday 3 December');
});

it('has Right, Fix, Not important and the minute or the page behind one press', function (): void {
    $page = notCheckedDom(Livewire::test(Person::class, ['project' => $this->file->id])->html());
    $ways = static fn (ClientFact $fact): string => html_entity_decode($page->document->saveHTML($page->query("//*[@data-look='{$fact->id}']")->item(0)));

    foreach ($this->planted as $fact) {
        expect($ways($fact))->toContain("right('{$fact->id}')")->toContain("mountAction('fix', { fact: '{$fact->id}' })")->toContain("notImportant('{$fact->id}')");
    }
    expect($ways($this->planted['8,421']))->toContain($this->calls['third']->id.'?t=61000')
        ->and($ways($this->planted['4,876']))->toContain($this->calls['third']->id.'?t=64000')
        ->and($ways($this->planted['7,313']))->toContain("mountAction('paper', { file: '{$this->paper->id}', page: 2 })");
    // In the list the mark leads to that place.
    expect(Livewire::test(People::class)->html())->toContain("/app/people/{$this->file->id}#look-{$this->planted['3 December']->id}");
});

it('takes the mark away with Right and with Fix, on every page and for good, and leaves out what is not important', function (): void {
    $marks = fn (ClientFact $fact): int => array_sum(array_map(static fn (Testable $page): int => preg_match_all('/look-'.$fact->id.'"/', $page->html()), notCheckedPages($this->file->id)));
    $page = Livewire::test(Person::class, ['project' => $this->file->id]);

    $page->call('right', $this->planted['8,421']->id);
    expect($this->planted['8,421']->refresh()->isChecked())->toBeTrue()->and(notCheckedPlaces(notCheckedDom($page->html()), '8,421'))->toContain(null)
        ->and($marks($this->planted['8,421']))->toBe(0);

    // A yes becomes a deal only now.
    $page->call('right', $this->planted['9,238']->id);
    expect($this->planted['9,238']->refresh()->status)->toBe('agreed')->and(Livewire::test(People::class)->html())->toContain('9,238')->toContain('2 agreed');

    $page->callAction('fix', ['text' => '7,000'], ['fact' => $this->planted['7,313']->id])->assertHasNoActionErrors();
    $words = $page->html();
    expect($this->planted['7,313']->refresh()->verdict)->toBe('fixed')->and($words)->toContain('7,000')->not->toContain('7,313')
        ->and(notCheckedPlaces(notCheckedDom($words), '7,000'))->each->toBeNull();

    $page->call('notImportant', $this->planted['6,617']->id);
    expect($page->html())->not->toContain('6,617')->and(Livewire::test(People::class)->html())->not->toContain('6,617');
});

it('says in the page\'s own words what is missing in a correction, and saves nothing', function (string $language, string $says): void {
    app()->setLocale($language);
    $page = Livewire::test(Person::class, ['project' => $this->file->id])->callAction('fix', ['text' => 'about 7,000 or 8,000'], ['fact' => $this->planted['7,313']->id])->assertHasActionErrors(['text']);
    expect($page->errors()->all())->toBe([$says])->and($this->planted['7,313']->refresh()->verdict)->toBeNull();
})->with([['en', 'Please type one clear number, for example 4,500.'], ['ar', 'اكتب رقمًا واحدًا واضحًا، مثل 4,500.'], ['ur', 'ایک واضح رقم لکھیں، جیسے 4,500۔']]);

it('begins a correction with what stands there, a day too, and takes it back as it was', function (string $language, string $price, string $day): void {
    app()->setLocale($language);
    foreach (['7,313' => $price, '3 December' => $day] as $value => $says) {
        $page = Livewire::test(Person::class, ['project' => $this->file->id])->mountAction('fix', ['fact' => $this->planted[$value]->id])->assertActionDataSet(['text' => $says]);
        $page->callMountedAction()->assertHasNoActionErrors();
        expect($this->planted[$value]->refresh()->verdict)->toBe('fixed')
            ->and(ClientFact::query()->where('made_by', 'user')->where('topic_id', $this->planted[$value]->topic_id)->sole()->value['value'])->toBe($this->planted[$value]->value['value']);
    }
})->with([['en', '7,313 riyals', '3 December 2026'], ['ar', '7,313 ريالًا', '3 ديسمبر 2026'], ['ur', '7,313 ریال', '3 دسمبر 2026']]);

it('answers only a fact of this file and of this person', function (): void {
    $other = Client::factory()->create(['user_id' => $this->person->id, 'name' => 'Sara']);
    $theirs = packSaid(packCall($other, '2026-12-10 10:00'), packTopic($other, 'secret', 'price', ['en' => 'Clinic page']), 1000, 'Three thousand.', ['value' => ['kind' => 'amount', 'value' => 3000, 'unit' => 'riyal']]);
    foreach (['right', 'notImportant'] as $answer) {
        Livewire::test(Person::class, ['project' => $this->file->id])->call($answer, $theirs->id)->assertNotified('Not saved. Please try again.');
    }
    expect($theirs->refresh()->verdict)->toBeNull();
});

it('says in the export which facts nobody has looked at', function (): void {
    $facts = array_column(KnownForExport::of($this->file)['files']['facts.json']['facts'], null, 'id');
    foreach ($this->planted as $fact) {
        expect($facts[$fact->id]['checked'])->toBeFalse();
    }
    expect($facts[ClientFact::query()->where('status', 'agreed')->sole()->id]['checked'])->toBeTrue();
});

it('knows every place of the website that can show a fact', function (): void {
    // What a new place has to do: mark what nobody has looked at, stand in notCheckedPages() above, and be named here.
    $known = [
        'app/Filament/Pages/Madad/Concerns/IsOwnPeoplePage.php' => 'makes the view of both pages',
        'app/Filament/Pages/Madad/OnTheScreen.php' => 'the lines of one call beside its transcript, no kept fact',
        'app/Filament/Pages/Madad/People.php' => 'walked over', 'app/Filament/Pages/Madad/Person.php' => 'walked over',
        'app/Filament/Support/PeoplePages.php' => 'finds the file and the door for the answers, draws nothing',
        'app/Livewire/Madad/OwnRules.php' => 'the person\'s own rules, no fact',
        'resources/views/filament/madad/people.blade.php' => 'walked over',
        'resources/views/filament/madad/person.blade.php' => 'prints the facts of Person.php with their mark, walked over; itself it only shortens a name',
        'app/Mail/PageAfterCallMail.php' => 'the client\'s page: the person sends each line of it themselves',
    ];
    $shows = [];
    foreach (['app/Filament', 'app/Livewire', 'app/Mail', 'app/Notifications', 'app/View', 'resources/views'] as $folder) {
        if (! is_dir(base_path($folder))) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($folder), FilesystemIterator::SKIP_DOTS)) as $file) {
            if (preg_match('/\b(PeopleView|ProjectFacts|ClientFact|KnownForExport|BeforeCall|AfterCall)::|Pack\\\\Known\b|Madad\\\\People;/', (string) file_get_contents($file->getPathname())) === 1) {
                $shows[] = substr($file->getPathname(), strlen(base_path()) + 1);
            }
        }
    }
    expect(array_values(array_diff($shows, array_keys($known))))->toBe([], 'a new place that can show a fact: does it say "Not checked yet"?');
});
