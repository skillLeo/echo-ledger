<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Models\ConnectedApp;
use App\Models\Device;
use App\Models\DevicePairingCode;
use App\Models\DeviceSignInCode;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\WebSessions;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Laravel\Sanctum\Sanctum;

/**
 * Every account signed out everywhere at once, as "Sign out everywhere" does for one person (AccountSessions): website and
 * console sessions, remember-me tokens, device tokens, unused QR and sign-in codes, and the connector apps' tokens. For an
 * incident (echoledger:sign-out-everyone), and after a backup was restored, in which everyone signed out since is signed in
 * again (echoledger:after-restore). Recordings, settings and accounts are not touched; people sign in again.
 */
final class EverySignIn
{
    public function __construct(private readonly AuditLog $audit) {}

    /** @return array<string, int> how many there are, by what they are */
    public function counts(): array
    {
        return array_map(static fn (callable $query): int => $query()->count(), $this->parts());
    }

    /** Ends them all and writes one audit line, which it returns. */
    public function end(): string
    {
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
        $this->audit->record('signed_out_everyone', null, null, $summary);

        return $summary;
    }

    /**
     * What is signed out, each as a fresh query (counted first, changed later).
     *
     * @return array<string, callable(): (Builder<*>|QueryBuilder)>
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
