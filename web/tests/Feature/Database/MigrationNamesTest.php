<?php

declare(strict_types=1);

// Two migrations with the same date and number run in an order that depends on the rest of the name, so a
// later one can land before one already live. Each gets its own prefix.
it('gives every migration its own date and number', function () {
    $prefixes = array_map(fn (string $path): string => substr(basename($path), 0, 17), glob(database_path('migrations/*.php')) ?: []);
    $shared = array_keys(array_filter(array_count_values($prefixes), fn (int $count): bool => $count > 1));

    expect($prefixes)->not->toBeEmpty()
        ->and($shared)->toBe([]);
});
