<?php

declare(strict_types=1);

/*
 * One health check in a PHP of its own, for a host that has a function of PHP switched off (RelayAsksAgainTest starts it
 * so). Prints the check's report, and whether that PHP can ask two questions at a time.
 */

use App\Services\Assist\RelayHealth;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Tests\Support\PretendRelay\PretendRelay;

$web = dirname(__DIR__, 3);
require $web.'/vendor/autoload.php';

Facade::setFacadeApplication(new Application($web));
Http::globalOptions(json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR)); // PretendRelay::options()
RelayHealth::$resolveUsing = fn (): array => ['93.184.215.14'];
echo json_encode(['two_at_a_time' => function_exists('curl_multi_exec'), ...RelayHealth::probe(PretendRelay::HOST)], JSON_THROW_ON_ERROR);
