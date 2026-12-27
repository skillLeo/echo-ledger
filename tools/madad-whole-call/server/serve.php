<?php

declare(strict_types=1);

// The router of `php -S`: every request goes to the server, as web/public/index.php does it.

use Illuminate\Foundation\Application;
use Illuminate\Http\Request;

define('LARAVEL_START', microtime(true));

/** @var Application $app */
$app = require __DIR__.'/start.php';
$app->handleRequest(Request::capture());
