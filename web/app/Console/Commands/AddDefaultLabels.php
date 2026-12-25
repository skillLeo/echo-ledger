<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\InterfaceFlags;
use App\Services\Lists\DefaultLabels;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * The default labels for the accounts there are (contract 2.0.0-ce, docs/API.md "Labels v2"): run once by the admin when
 * labels_v2 goes on for everyone, never as part of an update. People with no labels at all get Urgent, Pending, In
 * progress, Follow up and Done in their language, in every workspace they belong to; people with labels are left as they
 * are. Each account is settled once, so running it again only reaches accounts made since without sign-up's defaults.
 * `--dry-run` counts and changes nothing, flag or no flag.
 */
final class AddDefaultLabels extends Command
{
    protected $signature = 'echoledger:default-labels
        {--dry-run : Count who would get the default labels; change nothing}';

    protected $description = 'Give the default labels once to every person with no labels yet (run when labels_v2 is on for everyone)';

    public function handle(DefaultLabels $defaults, InterfaceFlags $flags): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun && ! $flags->forEveryone(InterfaceFlags::LABELS_V2)) {
            $this->error('labels_v2 is not on for everyone. Turn it on in Admin › Interface flags first, or use --dry-run.');

            return self::FAILURE;
        }
        $result = $defaults->fill($dryRun);
        $this->line(sprintf('%s the default labels: %d %s. Left as they are, with labels of their own: %d.',
            $dryRun ? 'Would get' : 'Got', $result['given'], $result['given'] === 1 ? 'person' : 'people', $result['kept']));
        if ($dryRun) {
            $this->info('Dry run: nothing was changed.');
        }
        // Counts only: never a person or a label in the log.
        Log::info('Default labels', ['dry_run' => $dryRun, ...$result]);

        return self::SUCCESS;
    }
}
