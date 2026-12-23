<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\ConnectedApp;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\DeviceSignInCode;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\WebSessions;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Sanctum;

/**
 * For an incident (docs/runbooks/INCIDENT.md "Changing keys"): signs every account out everywhere at once, as "Sign
 * out everywhere" does for one person (AccountSessions): website and console sessions, remember-me tokens, device
 * tokens, unused QR and sign-in codes, and the connector apps' tokens. Without --apply it only counts; with it, it
 * asks first and writes one audit line. Recordings, settings and accounts are not touched; people sign in again.
 */
final class SignOutEveryone extends Command
{
    protected $signature = 'echoledger:sign-out-everyone {--apply : Sign everyone out (asks first); without it nothing changes}';

    protected $description = 'Signs every account out of every browser, device and connected app (a dry run without --apply)';

    public function handle(AuditLog $audit): int
    {
        $parts = $this->parts();
        if (! WebSessions::available()) {
            $this->warn('Browser sessions are not kept in the database (SESSION_DRIVER is not "database"): they are not counted or ended here.');
        }
        foreach ($parts as $label => $query) {
            $this->line(sprintf('%s: %d', $label, $query()->count()));
        }
        if (! $this->option('apply')) {
            $this->info('Nothing changed. Run again with --apply to sign everyone out.');

            return self::SUCCESS;
        }
        if (! $this->confirm('Sign every account out of every browser, device and connected app now?')) {
            $this->info('Nothing changed.');

            return self::FAILURE;
        }

        $now = now();
        $done = DB::transaction(function () use ($now): array {
            $parts = $this->parts();

            return [
                'browsers' => WebSessions::available() ? $parts['Browser sessions']()->delete() : 0,
                'remember' => $parts['Remember-me tokens']()->update(['remember_token' => null]),
                'devices' => $parts['Signed-in devices']()->update(['signed_out_at' => $now, 'signed_out_by' => 'admin']),
                'tokens' => $parts['Device and API tokens']()->delete(),
                'codes' => $parts['Unused QR sign-in codes']()->delete() + $parts['Unused sign-in codes']()->delete(),
                'apps' => $parts['Connected apps']()->update(['disconnected_at' => $now]),
                'connector' => Passport::refreshToken()->newQuery()->where('revoked', false)->update(['revoked' => true])
                    + $parts['Connector tokens']()->update(['revoked' => true])
                    + Passport::authCode()->newQuery()->where('revoked', false)->update(['revoked' => true]),
            ];
        });

        $summary = sprintf('Everyone signed out: %d browsers, %d devices, %d connected apps', $done['browsers'], $done['devices'], $done['apps']);
        $audit->record('signed_out_everyone', null, null, $summary);
        $this->info($summary.'. People sign in again; nothing else changed.');

        return self::SUCCESS;
    }

    /**
     * What is signed out, each as a fresh query (counted first, changed later).
     *
     * @return array<string, callable(): (Builder|QueryBuilder)>
     */
    private function parts(): array
    {
        $parts = [];
        if (WebSessions::available()) {
            $parts['Browser sessions'] = fn (): QueryBuilder => DB::table((string) config('session.table', 'sessions'));
        }

        return $parts + [
            'Remember-me tokens' => fn (): QueryBuilder => DB::table((new User)->getTable())->whereNotNull('remember_token'),
            'Signed-in devices' => fn (): Builder => Device::query()->withoutGlobalScopes()->whereNull('signed_out_at'),
            'Device and API tokens' => fn (): Builder => Sanctum::personalAccessTokenModel()::query(),
            'Unused QR sign-in codes' => fn (): Builder => DevicePairingCode::query()->withoutGlobalScopes()->whereNull('used_at'),
            'Unused sign-in codes' => fn (): Builder => DeviceSignInCode::query()->withoutGlobalScopes()->whereNull('used_at'),
            'Connected apps' => fn (): Builder => ConnectedApp::query()->connected(),
            'Connector tokens' => fn (): Builder => Passport::token()->newQuery()->where('revoked', false),
        ];
    }
}
