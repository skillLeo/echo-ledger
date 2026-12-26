<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\KeyFacts\Book;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Unit\Madad\Agreed\Support\Story;

/*
 * A page that is read from the heads of its presses, and opens what somebody said only when it counts, is the same page as one
 * that opens everything.
 */

/** The page [$page] as it is read again from its heads. [$opened] gets the number of each press that was opened. */
function shutPage(Page $page, ?ArrayObject $opened = null): Page
{
    $events = $page->events();

    return Page::savedInPart($page->versions(), array_map(Page::head(...), $events), function (int $n) use ($events, $opened): array {
        $opened?->append($n);

        return $events[$n - 1];
    }, $page->owner, $page->others, $page->kind);
}

it('answers like the whole page in 600 random lives, also to a press that comes again', function () {
    $dice = new Randomizer(new Mt19937(11));
    $one = fn (array $of): mixed => $of[$dice->getInt(0, count($of) - 1)];
    $body = Book::table('agreed_page')['pages']['choice'];
    $reached = ['agreed' => 0, 'agreed at once' => 0, 'again' => 0, 'version 3' => 0, 'left shut' => 0];

    for ($life = 0; $life < 600; $life++) {
        $people = $one([['james'], ['james', 'helen']]);
        $whole = Page::draft($body, 'khalid', $people, Kind::Confirm);
        $whole->send($whole->fingerprint(), 0);
        $old = [];
        for ($press = 1; $press < 14; $press++) {
            $who = $one($people);
            $at = $press * 3600;
            $seen = $whole->fingerprint();
            $open = array_merge(...array_map(fn (string $person): array => $whole->answerOf($person)['data']['changes'] ?? [], $people));
            $standing = $whole->standing();
            $answers = array_map(fn (): string => $dice->getInt(1, 4) > 1 ? 'accept' : 'keep', array_column($open, null, 'id'));
            $new = $whole->body();
            $new['points'][2]['value'] = ['date' => '2027-01-'.$dice->getInt(14, 17)];
            $changes = [['id' => "c{$press}", 'kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => '2027-01-'.$dice->getInt(14, 17)]]];
            $does = match ($what = $one(['yes', 'ask', 'ask', 'no', 'no', 'back', 'reply', 'reply', 'reply', 'new', 'opened', 'again', 'again'])) {
                'yes' => fn (Page $page) => $page->yes($who, $seen, 'A Name', "p{$press}", $at),
                'ask' => fn (Page $page) => $page->ask($who, $seen, $changes, 'A Name', "p{$press}", $at),
                'no' => fn (Page $page) => $page->no($who, $seen, 'more time', "p{$press}", $at, 'Words'),
                'back' => fn (Page $page) => $page->takeAnswerBack($who, $at),
                'reply' => fn (Page $page) => $page->reply($answers, $standing, $at),
                'new' => fn (Page $page) => $page->sendNewVersion($new, $standing, $at),
                'opened' => fn (Page $page) => $page->opened($who, $at),
                'again' => $old === [] ? fn (Page $page) => $page->state() : $one($old),
            };
            $shut = shutPage($whole);
            [$got, $gotShut] = [Story::attempt(fn () => $does($whole)), Story::attempt(fn () => $does($shut))];
            expect([$life, $press, $what, $gotShut, $shut->state(), $shut->standing(), array_column($shut->events(), 'hash')])
                ->toBe([$life, $press, $what, $got, $whole->state(), $whole->standing(), array_column($whole->events(), 'hash')])
                ->and(array_map($shut->answerOf(...), $people))->toBe(array_map($whole->answerOf(...), $people));
            if (in_array($what, ['yes', 'ask', 'no'], true) && ! str_starts_with((string) $got, 'refused')) {
                $old[] = $does;
            }
            $reached['again'] += $what === 'again' && $old !== [] ? 1 : 0;
            if ($whole->state()->isAgreed()) {
                expect(shutPage($whole)->agreedBody())->toBe($whole->agreedBody())->and(shutPage($whole)->forMemory())->toBe($whole->forMemory());
                $reached['agreed']++;
                $reached['agreed at once'] += $what === 'reply' ? 1 : 0;
            }
        }
        $page = shutPage($whole);
        $page->state();
        $reached['left shut'] += count(array_filter($page->events(), fn (array $event): bool => isset($event['shut'])));
        $reached['version 3'] += $whole->version() > 2 ? 1 : 0;
        expect($page->isWhole())->toBeTrue();
    }
    // The dice must really reach every end, or the test says nothing.
    expect(array_filter($reached, fn (int $n): bool => $n < 25))->toBe([]);
});

it('opens the answer that counts and none of those before it', function () {
    $whole = Page::draft(Book::table('agreed_page')['pages']['website'], 'khalid', ['james']);
    $whole->send($whole->fingerprint(), 0);
    foreach (range(1, 9) as $n) {
        $whole->no('james', $whole->fingerprint(), 'more time', "p{$n}", $n);
    }
    $opened = new ArrayObject;
    $page = shutPage($whole, $opened);
    $page->state();
    $page->standing();
    expect($page->answerOf('james')['data'])->toBe(['reason' => 'more time'])->and($opened->getArrayCopy())->toBe([10]);
});

it('is refused when a press was changed, moved, taken out or cannot be opened', function (Closure $change) {
    $whole = Page::draft(Book::table('agreed_page')['pages']['website'], 'khalid', ['james']);
    $whole->send($whole->fingerprint(), 0);
    $whole->no('james', $whole->fingerprint(), 'more time', 'p1', 1);
    $whole->no('james', $whole->fingerprint(), 'talk first', 'p2', 2);
    $events = $whole->events();
    [$heads, $open] = $change(array_map(Page::head(...), $events), $events);

    expect(fn () => Page::savedInPart($whole->versions(), $heads, fn (int $n): ?array => $open[$n - 1] ?? null, 'khalid', ['james'])->state())->toThrow(Refused::class);
})->with([
    'no press' => [fn (array $heads, array $events): array => [array_slice($heads, 1), $events]],
    'another order' => [fn (array $heads, array $events): array => [[$heads[1], $heads[0], $heads[2]], $events]],
    'another time' => [fn (array $heads, array $events): array => [[[...$heads[0], 'at' => 5], ...array_slice($heads, 1)], $events]],
    'another version' => [fn (array $heads, array $events): array => [[...array_slice($heads, 0, 2), [...$heads[2], 'version' => 2]], $events]],
    'other words' => [fn (array $heads, array $events): array => [$heads, [$events[0], $events[1], [...$events[2], 'data' => ['reason' => 'do not want']]]]],
    'the answer before' => [fn (array $heads, array $events): array => [$heads, [$events[0], $events[1], $events[1]]]],
    'nothing there' => [fn (array $heads, array $events): array => [$heads, array_slice($events, 0, 2)]],
]);
