<?php

declare(strict_types=1);

// The router of `php -S`: every request goes to the server, as web/public/index.php does it.

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

// Style, script, font and picture files of the website are served as they lie there, as every web server does it.
$public = realpath((string) $_SERVER['DOCUMENT_ROOT']);
$file = realpath($public.rawurldecode((string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH)));
if ($public !== false && $file !== false && is_file($file) && str_starts_with($file, $public.'/') && ! str_ends_with($file, '.php')) {
    return false;
}

define('LARAVEL_START', microtime(true));

/** @var Application $app */
$app = require __DIR__.'/start.php';
$app->handleRequest(Request::capture());
