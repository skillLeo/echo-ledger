<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\SttRefusalBanner;
use App\Mail\SttRefusalMail;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Stt\SttRefusals;
use App\Support\Brand;
use Illuminate\Console\Command;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * ADM-01: emails the super admins when AssemblyAI refused live sessions for no credit or a bad key, at most once a
 * calendar day in the console's time zone and only when a refusal came after the last email (SttRefusals::mailDue). The
 * scheduler runs it every 15 minutes, so the first refusal is known within a quarter of an hour. Never to a fixed
 * address: the active super admins' own. When no email can be sent it is tried again an hour later, and meanwhile the
 * super admins find it in their Activity, as a server problem.
 *
 * And one email of its own when Soniox says that our account is empty, at most once in 24 hours (SttRefusals::sonioxMailDue).
 */
final class SttRefusalAlert extends Command
{
    protected $signature = 'stt:refusal-alert';

    protected $description = 'Emails the super admins, at most once a calendar day, while AssemblyAI refuses live sessions for no credit or a bad key, or Soniox has no credit or budget left';

    public function handle(SttRefusals $refusals, ActivityFeed $activity): int
    {
        rescue(fn () => $this->sonioxEmpty($refusals));

        // Over (hidden, or no refusal in the last day): an Activity item about an email that could not be sent goes too.
        $alert = $refusals->alert();
        if ($alert === null) {
            $activity->sttRefusalsResolved();
            $this->line('No refused live session to tell.');

            return self::SUCCESS;
        }
        if ($refusals->mailDue($alert) === null) {
            $this->line('No new refusal to tell.');

            return self::SUCCESS;
        }
        // At most one try an hour, claimed: a mailer that fails is not asked every quarter of an hour, and of two runs at
        // the same moment only one goes on.
        if (! Cache::add(SttRefusals::MAIL_TRIED, true, now()->addHour())) {
            $this->line('An email was tried less than an hour ago.');

            return self::SUCCESS;
        }
        // The day's email, claimed before it is sent (as CheckServerHealth's hourly one).
        $day = $refusals->mailDayKey();
        if (! Cache::add($day, true, now()->addDays(2))) {
            $this->line('The super admins were emailed today.');

            return self::SUCCESS;
        }
        $when = $refusals->when($alert['first_at'], $alert['last_at'], $alert['count']);
        $mail = new SttRefusalMail($alert['kinds'], $alert['server'], count($alert['accounts']), $when,
            SttRefusals::DASHBOARD_URL, ApiCredentials::getUrl(panel: 'admin'), url('/admin'));
        $sent = false;
        User::query()->where('is_super_admin', true)->whereNull('suspended_at')->get()->each(function (User $admin) use ($mail, &$sent): void {
            try {
                Mail::to($admin->email)->send(clone $mail);
                $sent = true;
            } catch (Throwable $e) {
                report($e);
            }
        });
        if (! $sent) {
            // Not mailed: the day stays open for the next try, an hour from now, and the bell says it meanwhile.
            Cache::forget($day);
            $activity->sttRefusals(SttRefusalBanner::heading($alert['kinds']),
                SttRefusalBanner::refused($alert['kinds'], $when)
                .' The email about it could not be sent: check Settings → Email. The alert is on the admin Overview.');
            $this->line('No email could be sent; it is tried again in an hour.');

            return self::SUCCESS;
        }
        $refusals->markMailed();
        $activity->sttRefusalsResolved();
        $this->line('Emailed the super admins.');

        return self::SUCCESS;
    }

    /** Three lines, as every alarm: what is broken, what the customer sees, what to do. A failed send is tried again in an hour. */
    private function sonioxEmpty(SttRefusals $refusals): void
    {
        $at = $refusals->sonioxMailDue();
        // Claimed before it is sent, so of two runs at the same moment only one goes on.
        if ($at === null || ! Cache::add(SttRefusals::SONIOX_TRIED, true, now()->addHour())) {
            return;
        }
        $text = implode("\n", [
            'What is broken: Soniox takes nothing from us, our account there has no credit left or its monthly budget is reached (last time: '.$refusals->shown($at).').',
            'What the customer sees: finished recordings still get their text, from the next engine. Live captions and translations that need Soniox may not start.',
            'What to do: at https://console.soniox.com add credit, or raise the monthly budget if that is reached. The next recording goes to Soniox again by itself. This email comes at most once in 24 hours.',
        ]);
        $sent = false;
        User::query()->where('is_super_admin', true)->whereNull('suspended_at')->get()->each(function (User $admin) use ($text, &$sent): void {
            try {
                Mail::raw($text, fn (Message $mail) => $mail->to($admin->email)->subject('['.Brand::name().'] Soniox has no credit or budget left'));
                $sent = true;
            } catch (Throwable $e) {
                report($e);
            }
        });
        if ($sent) {
            $refusals->markSonioxMailed();
        }
    }
}
