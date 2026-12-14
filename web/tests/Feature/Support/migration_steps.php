<?php

declare(strict_types=1);

if (! function_exists('migrationStepsFrom')) {
    /**
     * The rollback steps that take [$file]'s migration away: it and every migration after it, counted, so a later
     * migration needs no change in the tests that use it.
     */
    function migrationStepsFrom(string $file): int
    {
        $names = array_map('basename', glob(database_path('migrations/*.php')) ?: []);

        return count(array_filter($names, fn (string $name): bool => strcmp($name, $file) >= 0));
    }
}
