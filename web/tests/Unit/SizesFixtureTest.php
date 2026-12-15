<?php

declare(strict_types=1);

use App\Support\Formats;

/*
 * Every size the server and the console write (mails, Settings › Storage, a project's files, the downloads page), against
 * the cases the desktop and the phone check too (tests/Fixtures/sizes.json): one 1024-based rule, MB under 1 GB, else GB.
 */
it('writes every size by the one rule the apps share', function (): void {
    $cases = json_decode((string) file_get_contents(__DIR__.'/../Fixtures/sizes.json'), true)['cases'];
    expect($cases)->not->toBeEmpty();
    foreach ($cases as $case) {
        expect(Formats::size($case['bytes']))->toBe($case['text'], $case['bytes'].' bytes');
    }
});

it('has one size helper: the old KB one is gone', function (): void {
    expect(method_exists(Formats::class, 'bytes'))->toBeFalse();
});
