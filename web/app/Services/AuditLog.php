<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditEvent;
use App\Models\CaptureSession;
use App\Models\Credential;
use App\Models\Device;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\Accounts\SignInGuard;
use App\Support\Api\AccountRules;
use Illuminate\Auth\Events\CurrentDeviceLogout;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes the audit log (plan B16). Who did it comes from the request: a paired device, a signed-in console user,
 * an app connected through the connector (since v1.5), or the system (scheduled jobs). Recording the event never breaks
 * the action it describes.
 */
final class AuditLog
{
    /** Every event with how the console names it. */
    public const EVENTS = [
        'login' => 'Signed in',
        'passkey_login' => 'Signed in with a passkey',
        'login_failed' => 'Sign-in failed',
        'logout' => 'Signed out',
        'web_session_revoked' => 'Signed out a browser',
        'session_deleted' => 'Recording deleted',
        'transcript_exported' => 'Transcript exported',
        'sessions_exported' => 'Transcripts exported',
        'share_created' => 'Share link made',
        'share_revoked' => 'Share link revoked',
        'device_paired' => 'Device signed in with a code',
        'device_revoked' => 'Device revoked',
        'device_token_rotated' => 'Device key renewed',
        'password_changed' => 'Password changed',
        'mfa_enabled' => 'Two-step sign-in turned on',
        'mfa_disabled' => 'Two-step sign-in turned off',
        'passkey_added' => 'Passkey added',
        'passkey_removed' => 'Passkey removed',
        // Since 2.0.0-l (docs/API.md "Account and security from the apps"): changes to the account from the apps and console.
        'name_changed' => 'Name changed',
        'email_change_requested' => 'Email change asked for',
        'email_changed' => 'Email changed',
        'email_change_cancelled' => 'Email change cancelled',
        'email_change_blocked' => 'Email change blocked',
        'email_change_reverted' => 'Email change undone from the original address',
        'avatar_changed' => 'Profile picture changed',
        'avatar_removed' => 'Profile picture removed',
        'recovery_codes_regenerated' => 'Recovery codes made again',
        'passkey_renamed' => 'Passkey renamed',
        'credentials_changed' => 'Provider credentials changed',
        // Since v1.5: accounts, sign-in from the apps, teams and the settings.
        'account_created' => 'Account made',
        'welcome_sent' => 'Welcome email sent',
        'google_login' => 'Signed in with Google',
        'google_linked' => 'Google account linked',
        'google_unlinked' => 'Google account unlinked',
        'google_confirmed' => 'Confirmed with Google',
        'device_signed_in' => 'Device signed in',
        'sign_in_locked' => 'Sign-in locked after failures',
        'two_step_paused' => 'Password sign-in paused after wrong two-step codes',
        'signed_out_everywhere' => 'Signed out everywhere',
        'account_deletion_requested' => 'Account deletion asked for',
        'account_deletion_cancelled' => 'Account kept',
        'account_erased' => 'Account erased',
        'account_exported' => 'Data exported',
        'sent_to_teammate' => 'Sent to a teammate',
        'member_invited' => 'Invitation sent',
        'member_added' => 'Member added',
        'member_removed' => 'Member removed',
        'role_changed' => 'Role changed',
        'workspace_renamed' => 'Workspace renamed',
        'workspace_ai_apps' => 'AI apps turned on or off',
        'settings_changed' => 'Settings changed',
        'assist_connection_changed' => 'Call Assistant connection changed',
        // Since V23-15.
        'trial_counts_changed' => 'Trial counts changed',
        'light_line_changed' => 'Light line changed',
        'assist_view_as_changed' => 'Call Assistant View as changed',
        'test_email_sent' => 'Test email sent',
        'mail_server_changed' => 'Mail server changed',
        // Since v1.6: plans and a person's own features and limits.
        'entitlements_changed' => 'Features and limits changed for a person',
        'transcription_key_set' => 'Own transcription key saved',
        'transcription_key_removed' => 'Own transcription key removed',
        'upgrade_requested' => 'Upgrade asked for',
        'upgrade_approved' => 'Upgrade approved',
        'upgrade_declined' => 'Upgrade declined',
        // Since QA-M01: a paid plan approved with no end date, by choice.
        'plan_no_end_date' => 'Paid plan given with no end date',
        // Since v1.7: payment receipts.
        'upgrade_paid' => 'Payment receipt sent',
        'upgrade_cancelled' => 'Upgrade request cancelled',
        'upgrade_receipt_requested' => 'New payment receipt asked for',
        'payment_proof_added' => 'Payment receipt added',
        'payment_proof_viewed' => 'Payment receipt opened by staff',
        'payment_details_changed' => 'Payment details changed',
        // An account is deleted with a payment nobody has looked at.
        'payment_check_asked' => 'Staff asked to check a payment',
        // Since v1.6.2: promo codes.
        'promo_code_used' => 'Promo code used',
        // Since the launch check: a request sent with a code that is not valid.
        'promo_code_refused' => 'Promo code refused',
        // Since PR-H06: the free trial and the student offer.
        'trial_started' => 'Free trial started',
        'trial_ended' => 'Free trial ended',
        'student_email_sent' => 'Student email link sent',
        'student_verified' => 'Student email confirmed',
        'student_removed' => 'Student offer removed',
        'promo_code_created' => 'Promo code made',
        'promo_code_changed' => 'Promo code changed',
        'unusual_usage' => 'Unusual use',
        'device_signed_in_again' => 'Signed in again',
        'device_signed_out' => 'Device signed out',
        'device_removed' => 'Device removed from the list',
        'device_renamed' => 'Device renamed',
        'account_suspended' => 'Account suspended',
        'account_unsuspended' => 'Account suspension lifted',
        // Since MX-70: our own test account, in no number about customers.
        'test_account_changed' => 'Test account set',
        // Since v1.6 (P2): the admin panel and the people it serves.
        'plan_created' => 'Plan made',
        'plan_changed' => 'Plan changed',
        'plan_assigned' => 'Plan assigned',
        'plan_deleted' => 'Plan deleted',
        'prices_changed' => 'Usage prices changed',
        // Since the launch check: a file taken out of the admin panel, by its name only.
        'staff_download' => 'File downloaded by staff',
        'invitation_revoked' => 'Invitation taken back',
        'member_left' => 'Left a workspace',
        'workspace_deleted' => 'Workspace deleted',
        'workspace_transferred' => 'Workspace handed over',
        'admin_note_added' => 'Staff note added',
        'verification_resent' => 'Confirmation email sent again',
        'mfa_reset_by_staff' => 'Two-step sign-in reset by staff',
        'signed_out_by_staff' => 'Signed out everywhere by staff',
        'account_deletion_by_staff' => 'Deletion started by staff',
        'support_access_granted' => 'Support access turned on',
        'support_access_ended' => 'Support access turned off',
        'support_content_viewed' => 'Support opened a recording',
        'staff_role_changed' => 'Staff or their roles changed',
        // Since v1.5: the Claude and ChatGPT connector.
        'connector_connected' => 'App connected',
        'connector_disconnected' => 'App disconnected',
        'connector_token_reused' => 'App disconnected: used token came back',
        'connector_tool_call' => 'Read by a connected app',
        // Since 2.0.0-m: the person's lists.
        'list_created' => 'List made',
        'list_renamed' => 'List renamed',
        'list_deleted' => 'List deleted',
        // Since 2.0.0-ce: a deleted list brought back within its minute (Undo).
        'list_restored' => 'List brought back',
        // Since 2.0.0-ad (ADM-01): an admin hid the alert of live sessions the speech engine refused.
        'stt_refusals_cleared' => 'Refused live sessions alert hidden',
        // Since STO-D: storage add-ons, their packs and what people bought.
        'storage_addon_created' => 'Storage add-on made',
        'storage_addon_changed' => 'Storage add-on changed',
        'storage_addon_requested' => 'Storage add-on asked for',
        'storage_addon_approved' => 'Storage add-on approved',
        'storage_addon_declined' => 'Storage add-on declined',
        'storage_addon_refunded' => 'Storage add-on refunded',
        'storage_addon_ended' => 'Storage add-on ended by staff',
        'storage_addon_expired' => 'Storage add-on ended',
        // The daily retention run (recordings:retention), dry or real: counts and the first ids, never content.
        'retention_run' => 'Retention run',
        // Since launch: a restored backup, in which what was deleted since was deleted again (echoledger:after-restore).
        'restored_backup_opened' => 'Restored backup brought up to date',
    ];

    /** Events whose summary names a recording or a project (its title): staff read the event's name instead. */
    public const NAMES_CONTENT = ['session_deleted', 'share_created', 'share_revoked', 'sent_to_teammate', 'support_content_viewed', 'list_created', 'list_renamed', 'list_deleted', 'list_restored'];

    /**
     * How the admin panel shows an event (since v1.6, P2.2): metadata only, so an event that names a recording or a
     * project by its title shows what happened, not the title.
     */
    public static function forStaff(AuditEvent $event): string
    {
        return in_array($event->event, self::NAMES_CONTENT, true) ? self::EVENTS[$event->event] : $event->summary;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function record(string $event, ?int $userId = null, ?Model $subject = null, string $summary = '', array $meta = []): ?AuditEvent
    {
        try {
            [$actor, $deviceId, $owner] = $this->actor();

            return AuditEvent::query()->create([
                'user_id' => $userId ?? $owner,
                'event' => $event,
                'actor' => $actor,
                'device_id' => $deviceId,
                'subject_type' => $subject === null ? null : Str::snake(class_basename($subject)),
                'subject_id' => $subject === null ? null : Str::limit((string) $subject->getKey(), 40, ''),
                // Bytes that are no letters are refused as well, so they become "?" (a browser sends its name as it likes).
                // 254 and the three dots, which are one letter: the column takes 255, and a longer line is refused and lost.
                'summary' => Str::limit(mb_scrub($summary !== '' ? $summary : (self::EVENTS[$event] ?? $event), 'UTF-8'), 254, '…'),
                'ip' => app()->runningInConsole() && ! app()->runningUnitTests() ? null : request()->ip(),
                'user_agent' => Str::limit(mb_scrub((string) request()->userAgent(), 'UTF-8'), 255, ''),
                'meta' => $meta === [] ? null : $meta,
            ]);
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }

    /**
     * Takes the recording out of every entry about [$session], one deleted for good before anything of it was saved, also
     * out of a teammate's or staff's: who did what and when stays (and whose account staff opened), its name and id go.
     * Only entries since it was made are read (created_at has an index; an hour more, for a clock that differs), and they
     * are changed by their ids, so no other entry is locked meanwhile.
     */
    public function forget(CaptureSession $session): void
    {
        $entries = AuditEvent::query()->where('created_at', '>=', $session->created_at->copy()->subHour())
            ->where('subject_type', 'capture_session')->where('subject_id', $session->id)->get(['id', 'event', 'meta']);
        foreach ($entries as $entry) {
            $customer = $entry->meta['customer_id'] ?? null;
            $entry->forceFill(['subject_id' => null, 'summary' => self::label($entry->event), 'meta' => $customer === null ? null : ['customer_id' => $customer]])->save();
        }
    }

    /**
     * Only users the request has already authenticated count: resolving a guard here would sign someone in as a side
     * effect of writing the log.
     *
     * @return array{0: string, 1: string|null, 2: int|null}
     */
    private function actor(): array
    {
        // The connector's guard is only asked once /mcp has made it the guard of the request: making it needs the keys.
        if (auth()->getDefaultDriver() === 'api' && auth()->guard('api')->hasUser()) {
            $person = auth()->guard('api')->user();

            return ['connector', null, $person instanceof User ? (int) $person->getAuthIdentifier() : null];
        }
        $device = auth()->guard('sanctum');
        if ($device->hasUser() && $device->user() instanceof Device) {
            return ['device', $device->user()->id, $device->user()->user_id];
        }
        $web = auth()->guard('web');
        if ($web->hasUser() && $web->user() instanceof User) {
            return ['web', null, (int) $web->user()->getAuthIdentifier()];
        }

        return ['system', null, null];
    }

    /**
     * Records sign-ins and the model changes worth auditing. Called once at boot; exports are recorded where they
     * happen.
     */
    public static function listen(): void
    {
        $log = fn (): self => app(self::class);
        Event::listen(Login::class, function (Login $e) use ($log): void {
            // Passkey and Google sign-ins record their own event.
            $own = session()->pull('audit.passkey_login', false) || session()->pull('audit.google_login', false);
            if ($e->guard === 'web' && $e->user instanceof User && ! $own) {
                $log()->record('login', (int) $e->user->getAuthIdentifier());
            }
        });
        Event::listen(Failed::class, function (Failed $e) use ($log): void {
            if ($e->guard === 'web') {
                // The account's own stored address when the email matched one.
                $email = Str::limit($e->user instanceof User ? (string) $e->user->email : (string) ($e->credentials['email'] ?? ''), 120, '');
                $userId = $e->user instanceof User ? (int) $e->user->getAuthIdentifier() : null;
                $log()->record('login_failed', $userId, null, "Sign-in failed for {$email}");
                // Since v1.5 the console's failures count with the apps' sign-ins: a burst locks the email for a while.
                if ($email !== '') {
                    app(SignInGuard::class)->fail($email, $userId);
                }
            }
        });
        // Signing out one browser only (the admin panel's 12-hour rule) is a sign-out too.
        Event::listen([Logout::class, CurrentDeviceLogout::class], function (Logout|CurrentDeviceLogout $e) use ($log): void {
            if ($e->guard === 'web' && $e->user instanceof User) {
                $log()->record('logout', (int) $e->user->getAuthIdentifier());
            }
        });

        CaptureSession::deleted(fn (CaptureSession $s) => $log()->record('session_deleted', $s->user_id, $s, 'Recording deleted: '.$s->outsideTitle()));
        Device::created(fn (Device $d) => $d->signedInWith === null
            ? $log()->record('device_paired', $d->user_id, $d, "Device signed in with a code: {$d->name}")
            : $log()->record('device_signed_in', $d->user_id, $d, "Signed in on {$d->name} ({$d->platform->getLabel()}) ".($d->signedInWith === 'browser' ? 'through the browser' : 'with a password'), ['via' => $d->signedInWith]));
        // Since v1.6 a revoke signs the device out (Device::signOut); deleting the row is "Remove from list".
        Device::deleted(fn (Device $d) => $log()->record($d->signed_out_at !== null ? 'device_removed' : 'device_revoked', $d->user_id, $d, ($d->signed_out_at !== null ? 'Device removed from the list: ' : 'Device revoked: ').$d->name));
        // A link opens a recording or (since v1.5) a project: the log names whichever it is.
        $shared = fn (ShareLink $l): array => $l->client_id !== null
            ? [$l->client?->user_id, $l->client, 'project '.$l->client?->name]
            : [$l->captureSession?->user_id, $l->captureSession, (string) $l->captureSession?->outsideTitle()];
        ShareLink::created(function (ShareLink $l) use ($log, $shared): void {
            [$owner, $subject, $what] = $shared($l);
            $log()->record('share_created', $owner, $subject, 'Share link made for '.$what);
        });
        ShareLink::updated(function (ShareLink $l) use ($log, $shared): void {
            if ($l->wasChanged('revoked_at') && $l->revoked_at !== null) {
                [$owner, $subject, $what] = $shared($l);
                $log()->record('share_revoked', $owner, $subject, 'Share link revoked for '.$what);
            }
        });
        User::updated(function (User $u) use ($log): void {
            if ($u->wasChanged('password')) {
                $log()->record('password_changed', $u->id, $u);
            }
            // Since 2.0.0-l: a new address, by the console's link, an app's code or staff; never the address in full.
            if ($u->wasChanged('email')) {
                $log()->record('email_changed', $u->id, $u, 'Email changed to '.AccountRules::maskEmail($u->email));
            }
            if ($u->wasChanged('app_authentication_secret')) {
                $log()->record($u->app_authentication_secret ? 'mfa_enabled' : 'mfa_disabled', $u->id, $u);
            }
        });
        $credential = fn (Credential $c) => $log()->record('credentials_changed', $c->updated_by, null, "Provider credentials changed: {$c->provider}", ['provider' => $c->provider, 'key' => $c->key]);
        Credential::saved($credential);
        Credential::deleted($credential);
    }

    public static function label(string $event): string
    {
        return self::EVENTS[$event] ?? Str::headline($event);
    }
}
