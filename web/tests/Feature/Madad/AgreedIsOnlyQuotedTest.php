<?php

declare(strict_types=1);

use App\Models\Client;
use App\Models\ClientTopic;
use App\Services\Madad\Pack\AgreedQuote;
use App\Services\Madad\Pack\BeforeCall;
use App\Services\Madad\Pack\CallPack;
use App\Services\Madad\Pack\Known;
use Illuminate\Support\Facades\Exceptions;

require_once __DIR__.'/Support/agreed_calls.php';

/*
| A page that both sides said yes to is a document (AG-12): the next call and the page before it get its newest one as a quote, and
| everything that the calls say stays exactly as it was before there were pages.
*/

/** @return array{projects: array<string, array<string, int>>, texts: list<string>} */
function agreedAs99(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/Support/agreed_as_99.json'), true, flags: JSON_THROW_ON_ERROR);
}

/** @return array<string, mixed>|null */
function agreedQuoteIn(Client $file): ?array
{
    return CallPack::of($file->fresh())['page'] ?? null;
}

/** @return array{file: Client, topics: array<string, ClientTopic>} */
function agreedProject(): array
{
    pageSwitch(true);
    $story = packStory();

    return ['file' => $story['file'], 'topics' => $story['topics']];
}

it('says of every fact, deal and question what version 99 said, letter by letter, with ten agreed pages in the project', function (string $project) {
    $was = agreedAs99();
    $file = agreedProjects()[$project]();
    $says = agreedKnowledge($file);

    expect(array_keys($says))->toBe(array_keys($was['projects'][$project]));
    foreach ($says as $view => $text) {
        expect($text)->toBe($was['texts'][$was['projects'][$project][$view]], $view);
    }
    // And the pages are really there, but not while they are switched off.
    $project === 'the pages are switched off' ? expect(agreedQuoteIn($file))->toBeNull() : expect(agreedQuoteIn($file)['lines'])->not->toBe([])->and(count(Known::of($file)->pages))->toBeGreaterThanOrEqual(6);
})->with(fn () => array_keys(agreedProjects()));

it('compares projects that have something to say', function () {
    $was = agreedAs99();
    $sum = fn (string $view): int => array_sum(array_map(fn (array $views): int => count(json_decode($was['texts'][$views[$view]], true)), $was['projects']));
    expect(array_keys($was['projects']))->toBe(array_keys(agreedProjects()))->and(count($was['projects']))->toBe(45)
        ->and($sum('facts'))->toBeGreaterThanOrEqual(20)->and($sum('deals'))->toBeGreaterThanOrEqual(12)->and($sum('promises'))->toBeGreaterThanOrEqual(1);
});

it('quotes prices, days and tasks of the newest page word for word, with its day, and nothing else of it', function () {
    ['file' => $file, 'topics' => $topics] = agreedProject();
    agreedYesPage($file, null, [agreedLine('a', $topics['website'], agreedMoney(4000))], '2026-12-10 10:00');
    $page = agreedYesPage($file, null, [
        agreedLine('p', $topics['website'], agreedMoney(5000), more: ['note' => ['en' => 'without VAT']]),
        agreedLine('d', null, ['date' => '2027-01-14'], 'Launch'),
        agreedLine('t', null, ['date' => '2027-01-03'], more: ['group' => 'tasks', 'who' => 'them', 'label' => [], 'text' => ['en' => 'Sends the photos']]),
        agreedLine('n', null, [], more: ['group' => 'not_included', 'label' => [], 'text' => ['en' => 'Texts for the website']]),
        agreedLine('q', null, [], more: ['group' => 'open', 'label' => [], 'text' => ['en' => 'Who pays for the hosting?']]),
    ], '2026-12-14 10:00');

    $quote = agreedQuoteIn($file);
    expect($quote)->toMatchArray(['id' => $page, 'version' => 1, 'at' => '2026-12-14T11:00:00+03:00', 'about' => 'On the page of 14 Dec'])
        ->and(array_column($quote['lines'], 'group'))->toBe(['price_dates', 'price_dates', 'tasks'])
        ->and($quote['lines'][0]['text'])->toBe('Website: 5,000 SAR · without VAT')->and($quote['lines'][1]['text'])->toStartWith('Launch: ')->toContain('14 January')
        ->and($quote['lines'][2])->toMatchArray(['by' => 'them'])->and($quote['lines'][2]['text'])->toContain('Sends the photos')
        ->and(array_keys($quote))->toBe(['id', 'version', 'at', 'about', 'lines'])
        ->and(json_encode($quote))->not->toContain('4,000')->not->toMatch('/topic|strength|confirmed|signed/')
        // The page before a call has the same quote.
        ->and(BeforeCall::of($file->fresh())['agreed_page'])->toBe($quote);

    $file->user->forceFill(['console_preferences' => ['shell' => ['app_language' => 'ur']]])->save();
    // Without the marks and the space that keep a day together in a line from the right.
    expect(preg_replace(['/[\x{2066}-\x{2069}]/u', '/\x{a0}/u'], ['', ' '], agreedQuoteIn($file)['about']))->toBe('14 دسمبر کے صفحے پر');
});

it('puts what the other side asks for since beside the quote, word for word, until its owner answers', function () {
    ['file' => $file, 'topics' => $topics] = agreedProject();
    agreedYesPage($file, null, [agreedLine('a', $topics['website'], agreedMoney(5000))], '2026-12-14 10:00');
    $older = agreedYesPage($file, null, [agreedLine('a', $topics['website'], agreedMoney(6000))], '2026-12-13 10:00', 'changes');
    expect(agreedQuoteIn($file))->not->toHaveKey('asked');

    $asked = agreedYesPage($file, null, [agreedLine('a', $topics['website'], agreedMoney(5000))], '2026-12-15 10:00', 'changes');
    expect(agreedQuoteIn($file)['asked'])->toBe([['by' => 'James', 'text' => 'Website: 4,500 SAR', 'lang' => 'en', 'page' => $asked]])
        ->and(agreedQuoteIn($file)['lines'][0]['text'])->toBe('Website: 5,000 SAR')->and($older)->not->toBe($asked);

    agreedDoor($file)->press($asked, fn ($page, int $at) => $page->takeBack($at));
    expect(agreedQuoteIn($file))->not->toHaveKey('asked');
});

it('quotes changes that fit only together, and a line that they want out', function () {
    ['file' => $file, 'topics' => $topics] = agreedProject();
    $lines = [agreedLine('price', $topics['website'], agreedMoney(5000)), agreedLine('first', null, ['percent' => 50, 'of' => 'price'], 'First payment'), agreedLine('rest', null, ['percent' => 50, 'of' => 'price'], 'Last payment'), agreedLine('logo', null, agreedMoney(500), 'Logo')];
    agreedYesPage($file, null, $lines, '2026-12-14 10:00');
    $asked = agreedYesPage($file, null, $lines, '2026-12-15 10:00', 'sent');
    $change = fn (string $id, string $line, array $more): array => ['id' => $id, 'line' => $line, 'why' => 'want', 'kind' => 'change', ...$more];
    agreedDoor($file)->press($asked, fn ($page, int $at) => $page->ask('them', $page->fingerprint(), [$change('c1', 'first', ['value' => ['percent' => 60]]), $change('c2', 'rest', ['value' => ['percent' => 40]]), $change('c3', 'logo', ['kind' => 'remove'])], 'James', 'press-of-james', $at));

    $quote = agreedQuoteIn($file);
    expect(count($quote['asked']))->toBe(3)->and($quote['asked'][0]['text'])->toStartWith('First payment: ')->toContain('60')
        ->and($quote['asked'][1]['text'])->toStartWith('Last payment: ')->toContain('40')->and($quote['asked'][2])->toMatchArray(['out' => true, 'text' => 'Logo: 500 SAR']);
});

it('leaves out the quote and reports it when a page cannot be quoted: nothing else falls with it', function () {
    ['file' => $file, 'topics' => $topics] = agreedProject();
    agreedYesPage($file, null, [agreedLine('a', $topics['website'], agreedMoney(5000))], '2026-12-14 10:00');
    // A file of which only the pages are there: its clock is missing.
    $class = new ReflectionClass(Known::class);
    $broken = $class->newInstanceWithoutConstructor();
    foreach (['pages', 'asked'] as $part) {
        $class->getProperty($part)->setValue($broken, Known::of($file)->{$part});
    }
    Exceptions::fake();

    expect(AgreedQuote::of($broken, 'en'))->toBeNull();
    Exceptions::assertReportedCount(1);
});

it('leaves the rest of the pack its room, however long the page is', function () {
    ['file' => $file] = agreedProject();
    $lines = array_map(fn (int $n): array => agreedLine("l{$n}", null, agreedMoney(100 + $n), 'Thing '.str_repeat('x', $n)), range(1, 40));
    $rest = array_diff_key(CallPack::of($file->fresh()), ['page' => 0, 'names' => 0, 'version' => 0]);
    agreedYesPage($file, null, $lines, '2026-12-14 10:00');
    $pack = CallPack::of($file->fresh());
    expect(array_diff_key($pack, ['page' => 0, 'names' => 0, 'version' => 0]))->toEqual($rest)->and(count($pack['page']['lines']))->toBe(40)->and(strlen((string) json_encode($pack['page'])))->toBeLessThan(32 * 1024);
});
