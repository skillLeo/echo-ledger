<?php

declare(strict_types=1);

/*
 * One health check in a PHP of its own, for a host that has functions of PHP switched off (RelayAsksAgainTest starts it
 * so). Prints the check's report, what it wrote to the log, and which functions for two at a time that PHP has.
 */

use App\Services\Assist\RelayHealth;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Tests\Support\PretendRelay\PretendRelay;

$web = dirname(__DIR__, 3);
require $web.'/vendor/autoload.php';

Facade::setFacadeApplication(new Application($web));
Log::swap(new Logger('probe', [$log = new TestHandler]));
Http::globalOptions(json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR)); // PretendRelay::options()
RelayHealth::$resolveUsing = fn (): array => ['93.184.215.14'];
echo json_encode([...RelayHealth::probe(PretendRelay::HOST), 'logged' => array_column($log->getRecords(), 'message'),
    'has' => array_values(preg_grep('/^curl_multi_/', get_extension_funcs('curl')))], JSON_THROW_ON_ERROR);
