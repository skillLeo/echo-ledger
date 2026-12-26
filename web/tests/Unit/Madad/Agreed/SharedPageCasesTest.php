<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Lock;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Agreed\Strength;
use App\Services\Madad\KeyFacts\Book;
use Tests\Unit\Madad\Agreed\Support\Story;

/*
 * The page after a call passes the shared table agreed_page.json. The table is the truth: a new mistake becomes a new row
 * first. Everything here is plain PHP: no database, no clock, no network.
 */

/** @return array<string, array{0: array<string, mixed>}> the rows of one group, named by their id and name */
function pageRows(string $group): array
{
    $rows = [];
    foreach (Book::table('agreed_page')[$group] as $row) {
        $rows[trim($row['id'].' '.($row['name'] ?? ''))] = [$row];
    }

    return $rows;
}

it('writes money', function (array $row) {
    expect(PageMoney::write($row['coins'], $row['unit'], $row['lang']))->toBe($row['text']);
})->with(pageRows('money'));

it('reads an amount that somebody typed', function (array $row) {
    expect(Story::attempt(fn (): int => PageMoney::toCoins($row['amount'], $row['unit'])))->toBe($row['coins']);
})->with(pageRows('to_coins'));

it('writes a day with its own weekday', function (array $row) {
    expect(Story::attempt(fn (): string => PageDay::write($row['day'], $row['lang'])))->toBe($row['text']);
})->with(pageRows('days'));

it('writes a page as one exact text, and gives it its fingerprint', function (string $id) {
    // {} and [] are the same to PHP once an array is made of them, so this group is read as it stands in the file.
    $table = json_decode((string) file_get_contents(dirname(__DIR__, 4).'/resources/madad/data/agreed_page.json'), false, flags: JSON_THROW_ON_ERROR);
    $row = array_find($table->fingerprint, fn (stdClass $one): bool => $one->id === $id);
    $text = Story::attempt(fn (): string => PageText::of($row->body));
    if (isset($row->refused)) {
        expect($text)->toBe('refused: '.$row->refused)->and(Story::attempt(fn (): mixed => PageText::read(json_encode($row->body, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION))))->toBe($text);

        return;
    }
    expect($text)->toBe($row->text ?? $text)
        ->and(PageText::fingerprint($row->same_as ?? $row->body))->toBe(hash('sha256', $text))
        ->and(isset($row->not_as) && PageText::fingerprint($row->not_as) === hash('sha256', $text))->toBeFalse();
})->with(array_map(fn (array $row): array => [$row[0]['id']], pageRows('fingerprint')));

it('gives every page of the table its known fingerprint', function () {
    ['pages' => $pages, 'page_fingerprints' => $known] = Book::table('agreed_page');
    expect(array_map(PageText::fingerprint(...), $pages))->toBe($known);
});

it('begins a page with only what may be on one', function (array $row) {
    $pages = Book::table('agreed_page')['pages'];
    $body = [...$pages[$row['page']], ...array_intersect_key($row, ['title' => 0])];
    foreach ($body['points'] as &$line) {
        $line = array_filter([...$line, ...($row['set'][$line['id']] ?? [])], fn (mixed $is): bool => $is !== null);
    }
    unset($line);
    $got = Story::attempt(fn (): array => Body::checked($body));
    if (isset($row['refused'])) {
        expect($got)->toBe('refused: '.$row['refused']);
    } elseif (isset($row['same_as'])) {
        expect($got)->toBe(Body::checked($pages[$row['same_as']]));
    } else {
        expect(array_map(fn (array $value): int => $value['money'], array_column($got['points'], 'value', 'id')))->toBe($row['money']);
    }
})->with(pageRows('checked'));

it('cleans what somebody typed', function (array $row) {
    expect(PageText::typed($row['typed']))->toBe($row['text']);
})->with(pageRows('typed'));

it('takes no line whose words say another value than it has', function (array $row) {
    $people = [['id' => 'khalid', 'name' => ['en' => 'Khalid']], ['id' => 'james', 'name' => ['en' => 'James']]];
    $field = $row['field'] ?? 'text';
    $line = ['id' => 'line', 'group' => 'price_dates', ...($field === 'note' ? ['label' => ['en' => 'Website']] : []), $field => [$row['lang'] => $row['text']], ...array_intersect_key($row, ['value' => 0])];
    $page = fn (array ...$points): array => ['people' => $people, 'points' => [['id' => 'price', 'group' => 'price_dates', 'label' => ['en' => 'Website'], 'value' => ['money' => 500000, 'unit' => 'SAR']], ...$points]];
    $refused = $row['ok'] ? null : 'refused: words and value differ';
    $got = Story::attempt(fn (): array => Body::checked($page($line)));
    expect(is_array($got) ? null : $got)->toBe($refused);
    if ($field !== 'text' || isset($row['value']['of']) || isset($row['value']['rest_of'])) {
        return; // the other side writes neither
    }
    // The same words, written by the other side into a line of their own.
    $changes = Body::changes([['id' => 'c1', 'kind' => 'add', 'why' => 'said', 'line' => $line]]);
    $got = Story::attempt(fn (): array => Body::withChanges(Body::checked($page()), $changes));
    expect(is_array($got) ? null : $got)->toBe($refused);
})->with(pageRows('words'));

it('takes no line that is made from a value and a no', function (array $row) {
    $texts = [''];
    foreach ($row['parts'] as $parts) {
        $texts = array_merge(...array_map(fn (string $text): array => array_map(fn (string $part): string => trim(str_replace(' ,', ',', $text.' '.$part)), $parts), $texts));
    }
    $taken = fn (string $text): bool => is_array(Story::attempt(fn (): array => Body::checked(['people' => [], 'points' => [['id' => 'line', 'group' => 'price_dates', 'text' => [$row['lang'] => $text], 'value' => $row['value']]]])));
    expect(array_values(array_filter($texts, $taken)))->toBe([])->and(count($texts) > 20)->toBeTrue();
})->with(pageRows('words_made'));

it('still takes an answer to a page that our reader would refuse today', function () {
    $body = Body::checked(Book::table('agreed_page')['pages']['website']);
    $body['points'][4]['text']['en'] = 'Confirms the 4,000 SAR in writing'; // sent before the reader knew these words
    $change = fn (string $line, array $what): array => Body::changes([['id' => 'c1', 'kind' => 'change', 'why' => 'want', 'line' => $line, ...$what]]);
    $date = fn (string $line): ?string => array_column(Body::withChanges($body, $change('live', ['value' => ['date' => '2027-01-18']]))['points'], 'value', 'id')[$line]['date'] ?? null;
    expect($date('live'))->toBe('2027-01-18')
        ->and(array_column(Body::withPicks($body, ['logo' => ['date' => '2027-01-08']])['points'], 'group', 'id')['logo'])->toBe('price_dates')
        ->and(Story::attempt(fn (): array => Body::withChanges($body, $change('vat', ['value' => ['date' => '2027-01-18']]))))->toBe('refused: words and value differ');
});

it('remembers a line of the other side under what our own code found, never under their word', function () {
    $page = Page::draft(Book::table('agreed_page')['pages']['website'], 'khalid', ['james']);
    $page->send($page->fingerprint(), 0);
    $line = ['id' => 'host', 'group' => 'price_dates', 'topic' => 'website price', 'text' => ['en' => 'Hosting for a year'], 'value' => ['money' => 30000, 'unit' => 'SAR']];
    $page->ask('james', $page->fingerprint(), [['id' => 'c1', 'kind' => 'add', 'why' => 'said', 'line' => $line]], 'James Carter', 'p1', 10);
    $page->reply(['c1' => 'accept'], $page->standing(), 20);
    $about = fn (array $topics): array => array_column($page->forMemory($topics), 'topic', 'line');
    expect($about([])['host'] ?? null)->toBeNull()
        ->and($about(['host' => 'hosting', 'price' => 'something else']))->toBe([...$about([]), 'host' => 'hosting'])
        ->and($about([])['price'])->toBe('website price');
});

it('finds what no page may say', function (array $row) {
    expect(PageWords::forbidden($row['text']) === [])->toBe($row['ok']);
})->with(pageRows('forbidden'));

it('knows what replaces what in the memory', function (array $row) {
    expect(Strength::from($row['old'])->canBeReplacedBy(Strength::from($row['new'])) ? 'replace' : 'open change')->toBe($row['what']);
})->with(pageRows('strength'));

it('locks a link', function (array $row) {
    [$wrong, $pause] = [0, 0];
    foreach ($row['steps'] as $n => $step) {
        $want = array_pop($step);
        // A new lock for every press, from what was kept: so it is on a server.
        $lock = new Lock(0, $row['last4'], $wrong, $pause);
        $got = match ($step[0]) {
            'look' => $lock->look($step[1]),
            'known' => $lock->look($step[1], isKnown: true),
            'try' => $lock->tryDigits($step[1], $step[2]),
            'wrong' => array_map(fn () => $lock->tryDigits('0000', $step[2]), range(1, $step[1]))[$step[1] - 1],
        };
        expect([$n, $got->value])->toBe([$n, $want]);
        [$wrong, $pause] = [$lock->wrong(), $lock->pauseUntil()];
    }
})->with(pageRows('lock'));

it('lives every life of the table', function (array $row) {
    $story = new Story(Book::table('agreed_page')['pages'], $row['page'], $row['owner'], $row['others'], $row['kind']);
    foreach ($row['steps'] as $n => [$what, $with, $want]) {
        $before = $story->page->events();
        expect([$n + 1, $what, $story->press($what, $with)])->toBe([$n + 1, $what, $want]);
        // A refused press leaves no trace, and no press changes what was written before.
        $after = $story->page->events();
        expect(str_starts_with($want, 'refused') ? $after : array_slice($after, 0, count($before)))->toBe($before);
    }
    $page = $story->page;
    // Only an agreed page is remembered; and a page that is saved and opened again is the same one.
    expect($story->end($row['end']))->toBe($row['end'])
        ->and($page->forMemory() !== [])->toBe($page->state()->isAgreed())
        ->and(Page::areWhole($page->events()))->toBeTrue();
    $again = Page::saved(...json_decode(json_encode([$page->versions(), $page->events()], JSON_THROW_ON_ERROR), true), owner: $page->owner, others: $page->others, kind: $page->kind);
    expect([$again->state(), $again->standing(), $again->forMemory() == $page->forMemory()])->toBe([$page->state(), $page->standing(), true]);
})->with(pageRows('stories'));

it('runs every group of the table, or says whose it is', function () {
    $groups = array_keys(array_filter(Book::table('agreed_page'), is_array(...)));
    $here = ['money', 'to_coins', 'days', 'fingerprint', 'forbidden', 'strength', 'lock', 'pages', 'page_fingerprints', 'checked', 'typed', 'words', 'words_made', 'stories'];
    // Which day was meant, what Madad offers, what an AI may put on a page, and two languages that say the same: the rules that
    // prepare a page read these, not the page itself.
    $preparing = ['possible_days', 'recommend', 'gates', 'two_languages'];
    expect(array_values(array_diff($groups, $here, $preparing)))->toBe([])->and(array_values(array_diff([...$here, ...$preparing], $groups)))->toBe([]);
    foreach (array_diff($here, ['pages', 'page_fingerprints']) as $group) {
        $ids = array_column(Book::table('agreed_page')[$group], 'id');
        expect(array_values(array_unique($ids)))->toBe($ids);
    }
});
