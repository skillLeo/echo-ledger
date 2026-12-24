<?php

declare(strict_types=1);

/*
| The browser tests (tests/e2e) start `php artisan serve` and wait for it before global setup makes their database. So
| the wait asks for a file the PHP server sends itself: an app address needs the database (sessions, rate limits) and
| on a fresh checkout answers 500 until the wait times out. At the end Playwright must stop the server with a signal
| `artisan serve` can catch, or its PHP workers keep running and the run never finishes.
*/

it('waits for the e2e web server with a file it sends without the app', function () {
    $config = (string) file_get_contents(base_path('tests/e2e/playwright.config.ts'));
    preg_match('/webServer:\s*\{.*?\burl:\s*`\$\{baseURL\}(\/[^`]*)`/s', $config, $wait);

    expect($wait[1] ?? null)->toBeString()
        ->and(is_file(public_path(ltrim($wait[1] ?? '', '/'))))->toBeTrue();
});

it('stops the e2e web server with a signal artisan serve passes on to its PHP workers', function () {
    $config = (string) file_get_contents(base_path('tests/e2e/playwright.config.ts'));
    preg_match('/webServer:\s*\{.*?\bgracefulShutdown:\s*\{\s*signal:\s*\'([A-Z]+)\'/s', $config, $stop);

    // ServeCommand traps these and stops the workers' process group; SIGKILL (the default) cannot be trapped.
    expect($stop[1] ?? null)->toBeIn(['SIGTERM', 'SIGINT']);
});
