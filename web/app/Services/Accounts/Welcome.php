<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Enums\WorkspaceRole;
use App\Filament\Pages\Help;
use App\Mail\WelcomeMail;
use App\Models\AuditEvent;
use App\Models\Plan;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AuditLog;
use App\Services\Entitlements\Trials;
use App\Support\Formats;
use App\Support\MailDates;
use App\Support\ServerNames;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * The welcome email, once per account, to someone who made the account themselves: when it starts with a proven
 * address (an email code, Google) right after it is made, else when its address is first confirmed. Someone who
 * came in through an invitation or an invite link has the invitation and gets none. In the person's language, queued
 * for after the sign-up's transaction, so signing up never waits on it and a sign-up that goes back sends nothing.
 * The audit row it leaves is what makes it once.
 */
final class Welcome
{
    public const EVENT = 'welcome_sent';

    public function __construct(private readonly AuditLog $audit) {}

    /** Queues the welcome for [$user] when it is due; returns whether it did. */
    public function send(User $user): bool
    {
        if (! $user->hasVerifiedEmail() || $user->isSuspended() || $this->invited($user)) {
            return false;
        }

        return DB::transaction(function () use ($user): bool {
            // Two confirmations at the same moment (a link and a code) send one email: the person's row is the lock.
            User::query()->whereKey($user->id)->lockForUpdate()->first(['id']);
            if (AuditEvent::query()->where('user_id', $user->id)->where('event', self::EVENT)->exists()) {
                return false;
            }
            if ($this->audit->record(self::EVENT, $user->id, $user) === null) {
                return false;
            }
            Mail::to($user->email)->locale($user->preferredLocale())->queue($this->mail($user)->afterCommit());

            return true;
        });
    }

    /** Whether [$user] joined someone else's workspace: an invitation or an invite link brought them. */
    private function invited(User $user): bool
    {
        return $user->workspaces()->wherePivot('role', '!=', WorkspaceRole::Owner->value)->exists();
    }

    private function mail(User $user): WelcomeMail
    {
        $workspace = app(Trials::class)->ownWorkspace($user);
        $trial = $workspace instanceof Workspace && $workspace->trial_ends_at?->isFuture() === true ? Trials::plan() : null;
        $plan = $trial ?? ($workspace instanceof Workspace ? $workspace->plan : null) ?? Plan::defaultPlan();
        $minutes = $plan->limit('monthly_minutes');
        $storage = $plan->limit('storage_bytes');
        [$apps, $help, $contact] = ServerNames::onMain(fn (): array => [route('downloads'), Help::getUrl(panel: 'app'), route('site.contact')]);

        return new WelcomeMail($plan->name, $minutes === null ? null : (int) $minutes, $storage === null ? null : Formats::size((int) $storage),
            $trial !== null ? Trials::days() : null, $trial !== null ? MailDates::date($workspace->trial_ends_at, $user) : null, $apps, $help, $contact);
    }
}
