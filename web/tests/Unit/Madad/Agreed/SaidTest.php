<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\KeyFacts\Book;

/*
| Page::said: a press to an earlier version is read again, whole, and nothing is changed by it.
*/

/** A page that James asked to change, and the owner answered with a note: version 2 is open. */
$answered = static function (): Page {
    $page = Page::draft(Book::table('agreed_page')['pages']['website'], 'khalid', ['james']);
    $page->send($page->fingerprint(), 0);
    $page->ask('james', $page->fingerprint(), [['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => '2027-01-18']]], 'James Carter', 'p1', 60);
    $page->reply(['c1' => 'keep'], $page->standing(), 120, 'The day stays.');

    return $page;
};
/** The same page read from its heads; [$change] is done to each press when it is opened. */
$shut = static fn (Page $page, ?Closure $change = null): Page => Page::savedInPart($page->versions(), array_map(Page::head(...), $page->events()),
    static fn (int $n): array => ($change ?? static fn (array $event): array => $event)($page->events()[$n - 1]), $page->owner, $page->others, $page->kind);

it('gives what was asked for and what was answered to an earlier version', function () use ($answered, $shut) {
    foreach ([$answered(), $shut($answered())] as $page) {
        $before = $page->events();
        expect($page->said(2)['data']['changes'][0]['value'])->toBe(['date' => '2027-01-18'])->and($page->said(2)['who'])->toBe('james')->and($page->said(2)['version'])->toBe(1)
            ->and($page->said(3)['what'])->toBe('replied')->and($page->said(3)['data'])->toEqual(['answers' => ['c1' => 'keep'], 'to' => ['james' => 2], 'note' => 'The day stays.'])
            ->and($page->said(1)['what'])->toBe('sent')->and($page->events())->toBe($before);
    }
});

it('knows no press with another number', function (int $n) use ($answered, $shut) {
    expect($answered()->said($n))->toBeNull()->and($shut($answered())->said($n))->toBeNull();
})->with([0, -1, 5, 999]);

it('refuses a press that is not the one that was saved', function () use ($answered, $shut) {
    $page = $shut($answered(), static fn (array $event): array => $event['what'] === 'replied' ? ['data' => [...$event['data'], 'note' => 'Something else.']] + $event : $event);
    expect($page->said(2)['what'])->toBe('changes')->and(fn () => $page->said(3))->toThrow(Refused::class);
});
