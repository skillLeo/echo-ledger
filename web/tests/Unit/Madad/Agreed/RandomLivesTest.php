<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\KeyFacts\Book;
use Random\Engine\Mt19937;
use Random\Randomizer;
use Tests\Unit\Madad\Agreed\Support\Story;

/*
 * People press anything at any time: old pages, the same press again, days nobody offered, two people at once. Beside each page
 * this test keeps its own simple book of who said yes to which price and which days. The page is agreed when the book says so,
 * and never else.
 */

/** The price, the days and the picked day of a page, as the book knows them. */
function pageSays(array $body): array
{
    $lines = array_column($body['points'], 'value', 'id');

    return ['price' => $lines['price']['money'], 'first' => $lines['first']['money'], 'live' => $lines['live']['date'] ?? null, 'logo' => $lines['logo']['date'] ?? null];
}

/** The fingerprint, written a second time and in another way. */
function pagePrint(array $body): string
{
    $sorted = function (mixed $x) use (&$sorted): mixed {
        if (is_array($x) && ! array_is_list($x)) {
            uksort($x, strcmp(...));
        }

        return is_array($x) ? array_map($sorted, $x) : $x;
    };

    return hash('sha256', (string) json_encode($sorted($body), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

it('is agreed only when everybody said yes to exactly this page, in 3,000 random lives', function () {
    $dice = new Randomizer(new Mt19937(7));
    $one = fn (array $of): mixed => $of[$dice->getInt(0, count($of) - 1)];
    $chance = fn (int $percent): bool => $dice->getInt(1, 100) <= $percent;
    $pages = Book::table('agreed_page')['pages'];
    $day = fn (): string => '2027-01-'.$dice->getInt(14, 17);
    $with = function (array $says, array $changes): array {
        foreach ($changes as $change) {
            $says = $change['line'] === 'price' ? [...$says, 'price' => $change['value']['money'], 'first' => intdiv($change['value']['money'] + 1, 2)] : [...$says, $change['line'] => $change['value']['date'] ?? null];
        }

        return $says;
    };
    $count = ['agreed' => 0, 'signed' => 0, 'at once' => 0, 'with a picked day' => 0, 'after a change' => 0, 'refused' => 0];

    for ($life = 0; $life < 3000; $life++) {
        $kind = $one([Kind::Confirm, Kind::Confirm, Kind::Agreement]);
        $people = $one([['james'], ['james', 'helen']]);
        $page = Page::draft($pages['choice'], 'khalid', $people, $kind);
        $now = pageSays($page->body());
        $none = array_fill_keys($people, null);
        // The book: what the owner sent and signed, what everybody said yes to, asked for and picked, and when.
        [$sent, $signed, $sentAt, $yes, $asked, $picked, $ended] = [null, null, 0, $none, $none, $none, false];
        [$at, $stood, $last] = [0, [$page->standing()], null];

        for ($press = 0, $most = $dice->getInt(4, 16); $press < $most; $press++) {
            $at += $one([0, 1, 60, 3600, 86400, 86400 * 5, 86400 * 9]);
            $who = $chance(3) ? 'nobody' : $one($people);
            $old = $chance(12);
            $seen = $old ? pagePrint($page->versions()[0]) : pagePrint($page->body());
            $standing = $chance(12) ? $one($stood) : $page->standing();
            $id = $chance(5) ? 'p'.max(0, $press - 1) : 'p'.$press;
            $pick = $chance(40) ? ['logo' => ['date' => $one(['2027-01-08', '2027-01-08', '2027-01-10', '2027-01-31'])]] : [];
            $changes = [['id' => $chance(95) ? "{$who}-{$press}" : 'same', 'kind' => 'change', 'why' => 'want', 'line' => 'live', 'value' => ['date' => $day()]]];
            if ($chance(30)) {
                $changes[] = ['id' => "{$who}-{$press}-b", 'kind' => 'change', 'why' => 'want', 'line' => 'price', 'value' => ['money' => $dice->getInt(300_000, 300_003), 'unit' => 'SAR']];
            }
            $open = array_merge(...array_map(fn (string $person): array => ($page->answerOf($person)['what'] ?? '') === 'changes' ? $page->answerOf($person)['data']['changes'] : [], $people));
            $all = $chance(60);
            $answers = array_combine(array_column($open, 'id'), array_map(fn (): string => $all || $chance(50) ? 'accept' : 'keep', $open));
            $code = $chance(90);
            $body = $page->body();
            $body['points'][2]['value'] = ['date' => $day()];

            $what = $one(['send', 'send', 'send', 'own sign', 'own sign', 'opened', 'yes', 'yes', 'yes', 'yes', 'ask', 'ask', 'ask', 'reply', 'reply', 'reply', 'reply', 'no', 'answer back', 'new version', 'take back or close', 'again']);
            $before = $page->events();
            if ($what === 'again') {
                // The phone sends the last answer once more: nothing is written, whatever stands there now.
                if ($last !== null) {
                    expect(str_starts_with(Story::attempt(fn () => $last($page, $at)), 'refused'))->toBeFalse()->and($page->events())->toBe($before);
                }

                continue;
            }
            $answer = match ($what) {
                'own sign' => fn (Page $page, int $at) => $page->sign('khalid', $seen, 'Khalid Al Amri', $id, $at, codeOk: $code),
                'yes' => $kind === Kind::Confirm ? fn (Page $page, int $at) => $page->yes($who, $seen, 'A Name', $id, $at, $pick) : fn (Page $page, int $at) => $page->sign($who, $seen, 'A Name', $id, $at, codeOk: $code),
                'ask' => fn (Page $page, int $at) => $page->ask($who, $seen, $changes, 'A Name', $id, $at, $pick),
                'no' => fn (Page $page, int $at) => $page->no($who, $seen, 'more time', $id, $at),
                default => null,
            };
            $got = Story::attempt(match ($what) {
                'send' => fn () => $page->send($seen, $at),
                'opened' => fn () => $page->opened($who, $at),
                'reply' => fn () => $page->reply($answers, $standing, $at),
                'answer back' => fn () => $page->takeAnswerBack($who, $at),
                'new version' => fn () => $page->sendNewVersion($body, $standing, $at),
                'take back or close' => $chance(30) ? fn () => $page->takeBack($at) : fn () => $page->close($at),
                default => fn () => $answer($page, $at),
            });
            $events = $page->events();
            if (str_starts_with($got, 'refused')) {
                expect($events)->toBe($before);
                $count['refused']++;

                continue;
            }
            expect(array_slice($events, 0, count($before)))->toBe($before);
            if (count($events) === count($before)) {
                continue; // opened twice, or a press that was there already
            }

            // Somebody's press was written. None of these may be: after the end, by a stranger, on another page than they saw.
            expect($ended)->toBeFalse()->and($what === 'opened' || in_array($events[count($before)]['who'], ['khalid', ...$people], true))->toBeTrue();
            if (in_array($what, ['send', 'own sign', 'yes', 'ask', 'no'], true)) {
                expect($seen)->toBe(pagePrint($page->body()))->and($events[count($before)]['fingerprint'])->toBe($seen);
            }
            if (in_array($what, ['reply', 'new version'], true)) {
                expect($standing)->toBe($stood[count($stood) - 1]);
            }
            $last = $answer ?? $last;
            match ($what) {
                'send' => [$sent, $sentAt] = [$now, $at],
                'own sign' => $signed = $code ? $now : null,
                'yes' => [$yes[$who], $asked[$who], $picked[$who]] = [$at - $sentAt <= 30 * 86400 && ($code || $kind === Kind::Confirm) ? $now : null, null, $kind === Kind::Confirm ? $pick['logo']['date'] ?? null : null], // a signature picks nothing
                'ask' => [$yes[$who], $asked[$who], $picked[$who]] = [null, ['says' => $with($now, $changes), 'at' => $at], $pick['logo']['date'] ?? null],
                'no', 'answer back' => [$yes[$who], $asked[$who], $picked[$who]] = [null, null, null],
                'take back or close' => $ended = true,
                default => null,
            };
            if ($what === 'reply' || $what === 'new version') {
                $picks = array_unique(array_filter(array_intersect_key($picked, array_filter($asked))));
                $now = $what === 'reply' ? $with($now, array_values(array_filter($open, fn (array $change): bool => $answers[$change['id']] === 'accept'))) : [...$now, 'live' => $body['points'][2]['value']['date']];
                if ($what === 'reply' && count($picks) === 1) {
                    $now['logo'] = array_values($picks)[0];
                }
                // "Yes, if you accept my changes": their yes is to the page they asked for, with the day they picked in it. In an
                // agreement both sign again.
                foreach ($people as $person) {
                    $wanted = $asked[$person] === null || $what !== 'reply' || $kind === Kind::Agreement || $at - $asked[$person]['at'] > 7 * 86400 ? null : [...$asked[$person]['says'], ...($picked[$person] === null ? [] : ['logo' => $picked[$person]])];
                    $yes[$person] = $wanted === $now ? $now : null;
                }
                [$asked, $picked, $sent, $signed, $sentAt] = [$none, $none, $kind === Kind::Confirm ? $now : null, null, $at];
            }
            $stood[] = $page->standing();

            // The heart of it: agreed exactly when the book says so, and the page holds what the book holds.
            $isAgreed = ! $ended && $sent === $now && ($kind === Kind::Confirm || $signed === $now) && ! in_array(null, $yes, true) && array_all($yes, fn (array $says): bool => $says === $now);
            expect([$life, $press, $what, $page->state()->isAgreed()])->toBe([$life, $press, $what, $isAgreed])->and(pageSays($page->body()))->toBe($now);
            if ($isAgreed) {
                $ended = true;
                $same = count(array_unique($picked)) === 1 ? $picked[$people[0]] : null;
                expect(pageSays($page->agreedBody()))->toBe([...$now, 'logo' => $now['logo'] ?? $same]);
                $count[$kind === Kind::Confirm ? 'agreed' : 'signed']++;
                $count['at once'] += $what === 'reply' ? 1 : 0;
                $count['with a picked day'] += pageSays($page->agreedBody())['logo'] === null ? 0 : 1;
                $count['after a change'] += $page->version() > 1 ? 1 : 0;
            }
        }
        expect(Page::areWhole($page->events()))->toBeTrue()->and($page->forMemory() !== [])->toBe($page->state()->isAgreed());
    }
    // The dice must really reach every end, or the test says nothing.
    expect(array_filter($count, fn (int $n): bool => $n < 25))->toBe([]);
    if (getenv('SHOW_LIVES')) {
        fwrite(STDERR, json_encode($count).PHP_EOL);
    }
});
