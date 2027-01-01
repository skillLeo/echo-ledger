<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Accounts\ErasedPeople;
use Illuminate\Console\Command;

/**
 * The accounts erased before others' items were cleaned with them: what is left of those people in the bells of others, and
 * the invitations and resets of addresses without an account (ErasedPeople::cleanUp()). The update runs it once; by hand it
 * is safe to run again, in small steps, and then changes nothing.
 */
final class ForgetErased extends Command
{
    protected $signature = 'echoledger:forget-erased {--step=500 : How many items are read at a time}';

    protected $description = 'Take the people of accounts erased before out of what others still have (safe to run again)';

    public function handle(ErasedPeople $people): int
    {
        $about = $people->cleanUp((int) $this->option('step'));
        $this->info($about === 0 ? 'Nothing is left of an erased account.' : "{$about} items and rows were about an account that is gone.");

        return self::SUCCESS;
    }
}
