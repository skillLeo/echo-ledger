<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Health\DeployPreflight;
use Illuminate\Console\Command;

/**
 * The deploy's check before it turns flags on (docs/ADMIN_GUIDE.md "Before turning on flags"): one plain line per check,
 * OK or what is missing, and exit 1 when anything is. It says whether a key is set, never the key.
 */
final class Preflight extends Command
{
    protected $signature = 'echoledger:preflight';

    protected $description = 'Checks what the Call Assistant and its flags need on this server before a deploy turns them on';

    public function handle(DeployPreflight $preflight): int
    {
        $checks = $preflight->checks();
        foreach ($checks as $check) {
            $this->line($check['line']);
        }
        $passed = DeployPreflight::passed($checks);
        $this->line($passed ? 'Ready: every check passed.' : 'Not ready: fix what is missing, then run php artisan echoledger:preflight again.');

        return $passed ? self::SUCCESS : self::FAILURE;
    }
}
