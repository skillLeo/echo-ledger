<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\SttProviderKey;
use App\Filament\Admin\SttRefusalBanner;
use App\Services\ActivityFeed;
use App\Services\Health\AlarmKind;
use App\Services\Health\Alarms;
use App\Services\Health\ErrorAlerts;
use App\Stt\SttRefusals;
use Illuminate\Console\Command;

/**
 * ADM-01: AssemblyAI refuses live sessions for no credit or a bad key: one mail to the super admins for each of the two, and
 * one when it is over: somebody said on the admin Overview that it is fixed, a text came from AssemblyAI again, or it was
 * quiet for a day (Alarms). The scheduler runs it every 15 minutes, so the first refusal is known within a quarter of an hour.
 * While no mail can be sent the super admins find it in their Activity, as a server problem.
 */
final class SttRefusalAlert extends Command
{
    protected $signature = 'stt:refusal-alert';

    protected $description = 'Tells the super admins, one time, that AssemblyAI refuses live sessions for no credit or a bad key, and when it is over';

    public function handle(SttRefusals $refusals, ActivityFeed $activity): int
    {
        $alert = $refusals->alert();
        $told = true;
        foreach (['no_credit' => AlarmKind::NoCredit, 'bad_key' => AlarmKind::BadKey] as $refusal => $kind) {
            $key = Alarms::companyKey(SttProviderKey::AssemblyAi->value, $kind);
            if (! isset($alert['kinds'][$refusal])) {
                // Only somebody who says that it is fixed ends it here. That nobody was refused for a day the alarms see themselves.
                if (($fixed = $refusals->clearedAt()) !== null) {
                    ErrorAlerts::over($key, seenBy: $fixed->getTimestamp());
                }

                continue;
            }
            // The Overview shows a refusal for a day. One from before the problem ended does not open it again.
            $last = $refusals->lastAt($refusal)?->getTimestamp() ?? 0;
            $known = ErrorAlerts::safely(static fn (Alarms $alarms): ?array => $alarms->knows($key, $last));
            if ($known !== null) {
                $told = $known['told'] && $told;

                continue;
            }
            $told = ErrorAlerts::problem($key, SttRefusalBanner::heading([$refusal => $alert['kinds'][$refusal]]),
                SttRefusalBanner::kindLines([$refusal => $alert['kinds'][$refusal]], $alert['server']), $kind, AlarmKind::company(SttProviderKey::AssemblyAi->value)) && $told;
        }
        if ($alert === null || $told) {
            // Over, or told by mail: an Activity item about a mail that could not be sent goes.
            $activity->sttRefusalsResolved();
            $this->line($alert === null ? 'No refused live session to tell.' : 'The super admins have been told.');

            return self::SUCCESS;
        }
        // The bell says it meanwhile; the mail is tried again by itself (echoledger:alarms).
        $activity->sttRefusals(SttRefusalBanner::heading($alert['kinds']),
            SttRefusalBanner::refused($alert['kinds'], $refusals->when($alert['first_at'], $alert['last_at'], $alert['count']))
            .' The email about it could not be sent: check Settings → Email. The alert is on the admin Overview.');
        $this->line('No email could be sent; it is tried again.');

        return self::SUCCESS;
    }
}
