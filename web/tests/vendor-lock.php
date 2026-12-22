<?php

declare(strict_types=1);

/*
 * The tests (phpunit.xml's bootstrap) and the static analysis (phpstan.neon's bootstrapFiles) run only on the packages
 * composer.lock names, at their locked versions. A vendor/ copied from an older checkout (an older Filament, no mPDF)
 * changes pages, forms and whole classes, and its failures read like the code's. So a vendor/ that is not the lock's
 * stops the run at once, naming each package and the fix, instead of failing tests one by one.
 */

(static function (): void {
    $web = dirname(__DIR__);
    $lock = json_decode((string) @file_get_contents($web.'/composer.lock'), true);
    $installed = json_decode((string) @file_get_contents($web.'/vendor/composer/installed.json'), true);
    $stale = [];
    if (! is_array($lock) || ! is_array($installed)) {
        $stale[] = 'vendor/composer/installed.json or composer.lock could not be read';
    } else {
        $have = [];
        foreach ((array) ($installed['packages'] ?? $installed) as $package) {
            if (is_array($package) && isset($package['name'], $package['version'])) {
                $have[(string) $package['name']] = (string) $package['version'];
            }
        }
        foreach ([...(array) ($lock['packages'] ?? []), ...(array) ($lock['packages-dev'] ?? [])] as $package) {
            $name = (string) ($package['name'] ?? '');
            $locked = (string) ($package['version'] ?? '');
            if ($name !== '' && ($have[$name] ?? null) !== $locked) {
                $stale[] = $name.' '.($have[$name] ?? 'not installed').', composer.lock has '.$locked;
            }
        }
    }
    if ($stale === []) {
        return;
    }
    // A package that is not there at all first (mpdf/mpdf on an older vendor/).
    usort($stale, fn (string $a, string $b): int => [! str_contains($a, ' not installed,'), $a] <=> [! str_contains($b, ' not installed,'), $b]);
    $shown = array_slice($stale, 0, 10);
    $more = count($stale) - count($shown);
    fwrite(STDERR, "\nweb/vendor is not what web/composer.lock names, so the tests and the analysis would not be of this code:\n  - "
        .implode("\n  - ", $shown).($more > 0 ? "\n  - and {$more} more" : '')
        ."\nRun `composer install` in web/ (or copy vendor/ from a checkout where it was run), then run again.\n\n");
    exit(1);
})();
