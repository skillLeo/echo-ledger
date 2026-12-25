<?php

declare(strict_types=1);

// Where two servers differ. Each folder holds what NothingChangesTest wrote down of one (NOTHING_CHANGES_TO=<folder>):
//   php tools/compare-answers.php <folder of the server before> <folder of the server after> [--short]
// Prints one line for each difference (its place, what it was, what it is) and ends with 1 when there is one. --short: the
// same difference in many places stands once, with how often it was found.

[$before, $after] = [$argv[1] ?? '', $argv[2] ?? ''];
if (! is_dir($before) || ! is_dir($after)) {
    fwrite(STDERR, "php tools/compare-answers.php <before> <after> [--short]\n");
    exit(2);
}

/** @return iterable<array{string, string}> the place of each difference, and what it is */
function differences(mixed $was, mixed $is, string $at): iterable
{
    if ($was === $is) {
        return;
    }
    if (! is_array($was) || ! is_array($is)) {
        $say = static fn (mixed $v): string => mb_strimwidth((string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300, '…');
        yield [$at, $say($was).' → '.$say($is)];

        return;
    }
    if (array_is_list($was) && array_is_list($is) && ($was === [] || $is === [] || is_string($was[0]) && is_string($is[0]))) {
        // Words and links: which are new and which are gone, wherever they stand.
        foreach (['gone' => array_diff_all($was, $is), 'new' => array_diff_all($is, $was)] as $what => $some) {
            foreach ($some as $one) {
                yield [$at, $what.': '.mb_strimwidth(is_string($one) ? $one : (string) json_encode($one, JSON_UNESCAPED_UNICODE), 0, 300, '…')];
            }
        }

        return;
    }
    foreach ($was + $is as $key => $_) {
        $place = "{$at} › {$key}";
        if (! array_key_exists($key, $is)) {
            yield [$place, 'gone'];
        } elseif (! array_key_exists($key, $was)) {
            yield [$place, 'new: '.mb_strimwidth((string) json_encode($is[$key], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 0, 300, '…')];
        } else {
            yield from differences($was[$key], $is[$key], $place);
        }
    }
}

/**
 * What of [$all] is not in [$other], counted: a word that stands twice and once there is left once.
 *
 * @param  list<mixed>  $all
 * @param  list<mixed>  $other
 * @return list<mixed>
 */
function array_diff_all(array $all, array $other): array
{
    $left = array_count_values(array_map(json_encode(...), $other));

    return array_values(array_filter($all, static function (mixed $one) use (&$left): bool {
        $key = json_encode($one);

        return ($left[$key] = ($left[$key] ?? 0) - 1) < 0;
    }));
}

$read = static fn (string $file): mixed => is_file($file) ? json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR) : [];
$files = array_unique(array_map(basename(...), [...glob("{$before}/*.json") ?: [], ...glob("{$after}/*.json") ?: []]));
sort($files);
$found = [];
foreach ($files as $file) {
    foreach (differences($read("{$before}/{$file}"), $read("{$after}/{$file}"), basename($file, '.json')) as [$place, $what]) {
        $found[$what][] = $place;
    }
}
foreach ($found as $what => $places) {
    foreach (in_array('--short', $argv, true) ? [$places[0].(count($places) > 1 ? ' (and '.(count($places) - 1).' more)' : '')] : $places as $place) {
        echo "{$place}: {$what}\n";
    }
}
echo array_sum(array_map(count(...), $found))." differences\n";
exit($found === [] ? 0 : 1);
