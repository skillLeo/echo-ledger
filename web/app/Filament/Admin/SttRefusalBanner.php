<?php

declare(strict_types=1);

namespace App\Filament\Admin;

use App\Filament\Admin\Pages\ApiCredentials;
use App\Filament\Admin\Resources\Customers\CustomerResource;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Services\AuditLog;
use App\Services\Staff\StaffAccess;
use App\Stt\SttRefusals;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Component;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\HtmlString;

/**
 * ADM-01: the red banner on the admin dashboard and on Settings while AssemblyAI refused a live session for no credit
 * or a bad key in the last 24 hours (App\Stt\SttRefusals::alert): how many, since when, the last one, how many accounts
 * reported it (and, for a super admin, which), and the buttons to fix it and to hide it until the next refusal. For the
 * staff who manage settings only; it is added only while there is something to say. The Activity uses its words
 * while no mail can be sent (stt:refusal-alert).
 */
final class SttRefusalBanner
{
    public const DASHBOARD = 'Open AssemblyAI dashboard';

    public const CREDENTIALS = 'API Credentials';

    /** Accounts named in the banner; the rest are counted. */
    private const NAMED_ACCOUNTS = 10;

    /** @param  array<string, int>  $kinds */
    public static function reason(array $kinds): string
    {
        return match (true) {
            isset($kinds['no_credit'], $kinds['bad_key']) => 'no AssemblyAI credit, and the key is not accepted',
            isset($kinds['no_credit']) => 'no AssemblyAI credit',
            default => 'AssemblyAI does not accept the key',
        };
    }

    /** @param  array<string, int>  $kinds */
    public static function heading(array $kinds): string
    {
        return 'Live sessions refused: '.self::reason($kinds);
    }

    /**
     * The button that hides the alert, named by what was fixed.
     *
     * @param  array<string, int>  $kinds
     */
    public static function fixedLabel(array $kinds): string
    {
        return match (true) {
            isset($kinds['no_credit'], $kinds['bad_key']) => 'I\'ve added credit and fixed the key',
            isset($kinds['no_credit']) => 'I\'ve added credit',
            default => 'I\'ve fixed the key',
        };
    }

    /**
     * What to do about each kind, and whether the server saw it itself. No credit reaches only the app: AssemblyAI
     * gives the server a token and then closes the live session with code 1008, so the server cannot see it.
     *
     * @param  array<string, int>  $kinds
     * @param  list<string>  $server  the kinds the server's own request was refused for
     * @return list<string>
     */
    public static function kindLines(array $kinds, array $server): array
    {
        $lines = [];
        if (isset($kinds['no_credit'])) {
            $lines[] = 'No credit: live captions, dictation and Call Assistant can\'t start until credit is added, in the AssemblyAI dashboard under Workspace › Settings › Billing. '
                .(in_array('no_credit', $server, true) ? 'The server\'s own request to AssemblyAI was refused too.'
                    : 'The server can\'t see this refusal itself: AssemblyAI tells only the app, when it closes the live session (code 1008).');
        }
        if (isset($kinds['bad_key'])) {
            $lines[] = 'Key not accepted: AssemblyAI does not accept the server\'s key; check it on API Credentials. '
                .(in_array('bad_key', $server, true) ? 'The server\'s own request to AssemblyAI was refused too.'
                    : 'Only the apps reported it so far; the server\'s own requests to AssemblyAI have not been refused.');
        }

        return $lines;
    }

    /**
     * "5 live sessions refused (3 for no credit, 2 for the key), the first at … and the last at … (… ago).": [$when] as
     * SttRefusals::when says it, [$ago] only on the banner.
     *
     * @param  array<string, int>  $kinds
     */
    public static function refused(array $kinds, string $when, ?string $ago = null): string
    {
        $noCredit = $kinds['no_credit'] ?? 0;
        $badKey = $kinds['bad_key'] ?? 0;
        $count = $noCredit + $badKey;

        return $count.' live '.($count === 1 ? 'session' : 'sessions').' refused'
            .($noCredit > 0 && $badKey > 0 ? ' ('.$noCredit.' for no credit, '.$badKey.' for the key)' : '')
            .$when.($ago !== null ? ' ('.$ago.')' : '').'.';
    }

    /** "Reported by 2 accounts.", or null when no account reported it (the server's own refusals only). */
    public static function reportedBy(int $accounts): ?string
    {
        return $accounts === 0 ? null : 'Reported by '.$accounts.' '.($accounts === 1 ? 'account' : 'accounts').'.';
    }

    /** @return list<Component> */
    public static function components(): array
    {
        if (! StaffAccess::can('settings.manage')) {
            return [];
        }
        $refusals = app(SttRefusals::class);
        $alert = $refusals->alert();
        if ($alert === null) {
            return [];
        }
        $kinds = $alert['kinds'];
        $noCredit = $kinds['no_credit'] ?? 0;
        $badKey = $kinds['bad_key'] ?? 0;
        $summary = implode(' ', array_filter([
            self::refused($kinds, $refusals->when($alert['first_at'], $alert['last_at'], $alert['count']), $alert['last_at']->diffForHumans()),
            self::reportedBy(count($alert['accounts'])),
        ]));
        $lines = array_map(fn (string $line): string => e($line), [$summary, ...self::kindLines($kinds, $alert['server'])]);
        $viewer = auth()->user();
        $list = $viewer instanceof User && $viewer->is_super_admin ? self::accountList($alert['accounts']) : null;
        if ($list !== null) {
            $lines[] = $list;
        }

        $dashboard = Action::make('openAssemblyAiDashboard')->label(self::DASHBOARD)->icon(Heroicon::OutlinedArrowTopRightOnSquare)
            ->url(SttRefusals::DASHBOARD_URL, shouldOpenInNewTab: true);
        $credentials = StaffAccess::can('credentials.manage')
            ? [Action::make('openApiCredentials')->label(self::CREDENTIALS)->icon(Heroicon::OutlinedKey)->url(ApiCredentials::getUrl(panel: 'admin'))]
            : [];
        // The main button is the one that fixes what is open: credit, or the key when only the key is refused.
        $buttons = $noCredit > 0 ? [$dashboard, ...($badKey > 0 ? $credentials : [])] : [...$credentials, $dashboard];
        foreach ($buttons as $i => $button) {
            $button->color($i === 0 ? 'danger' : 'gray');
        }

        return [
            Callout::make(self::heading($kinds))
                ->danger()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->description(new HtmlString(implode('<br>', $lines)))
                ->key('stt-refusals')
                ->extraAttributes(['data-stt-refusals' => true, 'role' => 'alert'])
                ->actions([
                    ...$buttons,
                    Action::make('sttCreditAdded')->label(self::fixedLabel($kinds))->color('gray')
                        ->requiresConfirmation()
                        ->modalHeading('Hide this alert?')
                        ->modalDescription('It comes back with the next refused live session.')
                        ->modalSubmitActionLabel('Hide it')
                        ->visible(fn (): bool => StaffAccess::can('settings.manage'))
                        ->action(function (): void {
                            app(SttRefusals::class)->clear();
                            app(ActivityFeed::class)->sttRefusalsResolved();
                            app(AuditLog::class)->record('stt_refusals_cleared', (int) auth()->id(), null, 'Hid the refused live sessions alert');
                            Notification::make()->title('Alert hidden. It comes back with the next refused live session.')->success()->send();
                        }),
                ]),
        ];
    }

    /**
     * The accounts that reported it, each a link to its page, so one whose reports were not true can be found and
     * suspended. For super admins only.
     *
     * @param  list<int>  $ids  the latest first
     */
    private static function accountList(array $ids): ?string
    {
        $named = User::query()->whereIn('id', array_slice($ids, 0, self::NAMED_ACCOUNTS))->get()->keyBy('id');
        $links = [];
        foreach (array_slice($ids, 0, self::NAMED_ACCOUNTS) as $id) {
            $user = $named->get($id);
            if ($user instanceof User) {
                $links[] = '<a href="'.e(CustomerResource::getUrl('view', ['record' => $user], panel: 'admin')).'" style="text-decoration:underline">'.e($user->email).'</a>';
            }
        }
        if ($links === []) {
            return null;
        }
        $more = count($ids) - self::NAMED_ACCOUNTS;

        return 'Accounts: '.implode(', ', $links).($more > 0 ? e(' and '.$more.' more') : '');
    }
}
