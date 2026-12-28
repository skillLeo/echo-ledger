<?php

declare(strict_types=1);

require_once __DIR__.'/Support/agreed_calls.php';

/*
| What the next call knows of a page that both sides said yes to (AG-12). The packs in services/madad-checks/data/page_calls.json are
| those of the server, word for word: with them `tests/pages.rs` of that folder plays the calls through the real checks. After a wanted
| change of the pack, write what this test shows into that file and run both again.
*/

function agreedCallRows(): array
{
    return array_column(json_decode((string) file_get_contents(base_path('../services/madad-checks/data/page_calls.json')), true, flags: JSON_THROW_ON_ERROR)['calls'], null, 'id');
}

it('gives the real checks the pack that they are tested with', function (string $name) {
    $call = agreedCalls()[$name];
    expect(agreedCallRows()[$name])->toEqual(['id' => $name, 'pack' => agreedCallPack($name), 'lines' => $call['lines'], 'cards' => $call['cards'], 'proof' => $call['proof']]);
})->with(fn () => array_keys(agreedCalls()));

it('has at least twenty calls, and nobody else\'s page in any of them', function () {
    $rows = agreedCallRows();
    expect(array_keys($rows))->toBe(array_keys(agreedCalls()))->and(count($rows))->toBeGreaterThanOrEqual(20);
    foreach (['a draft', 'only sent', 'James said no', 'James asks for another price', 'taken back', 'James said it, nobody agreed', 'the page of another client', 'the page of another person', 'its call was filed elsewhere', 'the pages are switched off'] as $name) {
        expect(json_encode($rows[$name]['pack']))->not->toContain('"closed_by":"page"')->not->toContain('"page_id"')->not->toContain('"strength":"confirmed"');
    }
});
