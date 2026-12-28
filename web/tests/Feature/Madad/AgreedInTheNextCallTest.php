<?php

declare(strict_types=1);

require_once __DIR__.'/Support/agreed_calls.php';

/*
| What the next call gets of a page that both sides said yes to (AG-12). The packs in services/madad-checks/data/page_calls.json are those
| of the server, word for word: with them `tests/pages.rs` of that folder plays the calls through the real checks. After a wanted change
| of the pack, write what this test shows into that file and run both again.
*/

function agreedCallRows(): array
{
    $table = json_decode((string) file_get_contents(base_path('../services/madad-checks/data/page_calls.json')), true, flags: JSON_THROW_ON_ERROR);

    return array_column([...$table['calls'], ...$table['after_launch']], null, 'id');
}

it('gives the real checks the pack that they are tested with', function (string $name) {
    $call = agreedCalls()[$name];
    $why = agreedCallsForLater()[$name] ?? null;
    expect(agreedCallRows()[$name])->toEqual(['id' => $name, ...($why === null ? [] : ['why' => $why]), 'pack' => agreedCallPack($name), 'lines' => $call['lines'], 'cards' => $call['cards'], 'proof' => $call['proof']]);
})->with(fn () => array_keys(agreedCalls()));

it('has at least forty calls, and quotes no page in them that is not agreed, not theirs or not shown', function () {
    $rows = agreedCallRows();
    expect(array_diff(array_keys(agreedCalls()), array_keys($rows)))->toBe([])->and(count($rows))->toBe(count(agreedCalls()))->toBeGreaterThanOrEqual(40);
    foreach (['a draft', 'only sent', 'James said no', 'James asks for another price', 'taken back', 'James said it, nobody agreed', 'the page of another client', 'the page of another person', 'its call was filed elsewhere', 'a page that was only sent, over a deal of a call', 'the pages are switched off'] as $name) {
        expect($rows[$name]['pack'])->not->toHaveKey('page')->and(json_encode($rows[$name]['pack']))->not->toMatch('/"n-(yes|page)\d/');
    }
    foreach (['old price, summary, English', 'signed, then a summary with less', 'its call was deleted for good'] as $name) {
        expect($rows[$name]['pack']['page']['lines'])->not->toBe([]);
    }
});

it('says what is agreed only in the quote: no topic, no deal and no word of the pack names a page', function () {
    foreach (agreedCallRows() as $name => $row) {
        $rest = array_diff_key($row['pack'], ['page' => 0]);
        expect(json_encode($rest))->not->toMatch('/confirmed|signed|"strength"|page_id|Summary|Agreement, version/', $name);
    }
});
