<?php

declare(strict_types=1);

/**
 * The files like [$pattern] in the folder for temporary files that were not there [$before] and that stay. Tests beside this one
 * have such files too, each for a moment: those are waited for. One that was left behind stays.
 *
 * @param  array<string>  $before  what temporaryFiles() said at the start
 * @return list<string>
 */
function leftBehind(string $pattern, array $before): array
{
    $left = array_diff(temporaryFiles($pattern), $before);
    for ($tries = 0; $tries < 600 && ($left = array_filter($left, 'file_exists')) !== []; $tries++) {
        usleep(50_000);
        clearstatcache();
    }

    return array_values($left);
}

/** @return list<string> */
function temporaryFiles(string $pattern): array
{
    return glob(sys_get_temp_dir().'/'.$pattern) ?: [];
}
