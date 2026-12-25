<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Filament\Auth\EditProfile;
use App\Filament\Concerns\FullConsoleOnly;
use App\Filament\Support\ConsoleDates;
use App\Models\AuditEvent;
use App\Models\Device;
use App\Services\AuditLog;
use App\Support\Brand;
use Filament\Actions\Action;
use Filament\Pages\Page;
use Filament\Panel;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Settings › Sign-in & security › Sign-in activity (the security centre's log since plan B16; its passkeys and
 * browsers moved to Settings in v1.7): sign-ins, deletes, exports, share links and credential changes. Each event once:
 * its name, in the console's language, with under it only what the name doesn't already say (details()); who did it
 * and the IP address from a tablet's width up, so a phone has the time and the event side by side.
 */
class Security extends Page implements HasTable
{
    use FullConsoleOnly;
    use InteractsWithTable;

    protected static ?string $slug = 'settings/security/activity';

    protected static bool $shouldRegisterNavigation = false;

    protected static ?string $title = 'Sign-in activity';

    public function getTitle(): string
    {
        return __('Sign-in activity');
    }

    public static function getRelativeRouteName(Panel $panel): string
    {
        return 'security';
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Text::make(__('Sign-ins, deleted recordings, exports, share links and credential changes from the last :days days.', ['days' => AuditEvent::KEEP_DAYS])),
            EmbeddedTable::make(),
        ]);
    }

    /** @return array<string, string> */
    public function getBreadcrumbs(): array
    {
        return [EditProfile::settingsUrl() => __('Settings'), EditProfile::settingsUrl('security') => __('Sign-in & security'), __('Sign-in activity')];
    }

    public function table(Table $table): Table
    {
        return $table
            ->pluralModelLabel(fn (): string => (string) $this->getTitle()) // what a screen reader calls the list
            // On a phone the day and the event's name take a second line (theme.css), so the table fits the screen.
            ->extraAttributes(['class' => 'el-sign-in-activity'])
            ->query(fn (): Builder => AuditEvent::query()->where('user_id', auth()->id()))
            ->defaultSort('id', 'desc')
            ->columns([
                // The day in the reader's order: "Dec 22, 2026 · 3:32 PM", "22 دسمبر 2026 · سہ پہر 3:32". On a phone it may
                // take a second line, only after the dot: the day and the time each stay whole (no-break spaces).
                TextColumn::make('created_at')->label(__('When'))->wrap()
                    ->formatStateUsing(fn (TextColumn $column, mixed $state): ?string => blank($state) ? null : self::when(Carbon::parse($state)->setTimezone($column->getTimezone()))),
                TextColumn::make('event')->label(__('Event'))->badge()->formatStateUsing(fn (string $state): string => __(AuditLog::label($state)))
                    ->color(fn (string $state): string => match ($state) {
                        'login_failed', 'session_deleted', 'device_revoked', 'mfa_disabled', 'passkey_removed', 'connector_token_reused' => 'danger',
                        'credentials_changed', 'password_changed', 'share_created', 'connector_connected' => 'warning',
                        default => 'gray',
                    })
                    // A device's name or a recording's title keeps its own direction in an Urdu page.
                    ->description(fn (AuditEvent $record): ?HtmlString => ($details = self::details($record)) !== null ? new HtmlString('<bdi>'.e(Str::limit($details, 80)).'</bdi>') : null)
                    ->wrap(),
                TextColumn::make('actor')->label(__('settings_context.col_by'))->formatStateUsing(fn (AuditEvent $record): string => self::actorLabel($record))->visibleFrom('md'),
                TextColumn::make('ip')->label(__('IP address'))->placeholder('—')->toggleable()->visibleFrom('md'),
            ])
            // The filter button's badge shows once a filter is on, not as a 0 (see the theme); its name carries the number.
            ->filtersTriggerAction(fn (Action $action, Table $table): Action => $action
                ->extraAttributes(fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()])
                ->label(fn (): string => __('Filters, :count active', ['count' => $table->getActiveFiltersCount()])))
            ->filters([
                SelectFilter::make('event')->label(__('Event'))->options(array_map(fn (string $label): string => __($label), AuditLog::EVENTS)),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateIcon(Heroicon::OutlinedShieldCheck)
            ->emptyStateHeading(__('Nothing recorded yet'));
    }

    /** The sign-ins to the console: written before the browser holds the person, so their actor reads as the system. */
    private const CONSOLE_SIGN_INS = ['login', 'login_failed'];

    /** How the desktop and phone apps' failed sign-in reads (DeviceSignIn): also written with nobody signed in, but not the console. */
    private const APP_SIGN_IN_FAILED = 'App sign-in failed for ';

    public static function actorLabel(AuditEvent $event): string
    {
        return match (true) {
            $event->actor === 'device' => Device::query()->whereKey($event->device_id)->value('name') ?? __('A removed device'),
            $event->actor === 'web', in_array($event->event, self::CONSOLE_SIGN_INS, true) && ! str_starts_with((string) $event->summary, self::APP_SIGN_IN_FAILED) => __('Console'),
            // Since v1.5: the app the connector's call came from ("Claude").
            $event->actor === 'connector' => (string) ($event->meta['client'] ?? __('A connected app')),
            // Written before anyone is signed in: the app that connected (at its token) and the device that signed in
            // with a code were the ones acting, not EchoLedger.
            $event->event === 'connector_connected' && is_string($event->meta['client'] ?? null) => $event->meta['client'],
            $event->event === 'device_paired' && $event->subject_type === 'device' => Device::query()->whereKey($event->subject_id)->value('name') ?? __('A removed device'),
            default => Brand::name(),
        };
    }

    /**
     * Lines the log writes in other words than the event's name, by how they start: only what follows is shown
     * ("Work laptop (Windows) with a password" of "Signed in on Work laptop (Windows) with a password", under Device
     * signed in).
     */
    private const LEADS = [
        'device_signed_in' => ['Signed in on '],
        'login_failed' => [self::APP_SIGN_IN_FAILED, 'Google sign-in not confirmed for '],
        'transcript_exported' => ['Transcript exported as '],
        'upgrade_requested' => ['Asked for the '],
        'upgrade_paid' => ['Receipt sent for '],
        'upgrade_receipt_requested' => ['New receipt asked for '],
    ];

    /**
     * What an event's line says beyond its name: "Galaxy S25 Ultra" of "Device signed in with a code: Galaxy S25 Ultra",
     * "Acme kickoff" of "Share link made for Acme kickoff", "PDF" of "Transcript exported as pdf" (LEADS); nothing when
     * the line is the name ("Signed in"). A line in other words with nothing to take off (a connected app's call) is
     * shown whole.
     */
    public static function details(AuditEvent $event): ?string
    {
        $summary = trim((string) $event->summary);
        $name = AuditLog::EVENTS[$event->event] ?? null;
        if ($summary === '' || $summary === $name) {
            return null;
        }
        $leads = [...($name !== null ? [$name.': ', $name.' for ', $name.' to '] : []), ...(self::LEADS[$event->event] ?? [])];
        foreach ($leads as $lead) {
            $rest = str_starts_with($summary, $lead) ? trim(substr($summary, strlen($lead))) : '';
            if ($rest !== '') {
                // A file's format as the export menu writes it: PDF, not pdf.
                return $event->event === 'transcript_exported' && preg_match('/^[a-z]{2,4}$/', $rest) === 1 ? Str::upper($rest) : $rest;
            }
        }

        return $summary;
    }

    /** "Dec 22, 2026 · 3:32 PM" · "22 دسمبر 2026 · سہ پہر 3:32": the day and the time each kept whole (no-break spaces). */
    private static function when(Carbon $at): string
    {
        return str_replace(' ', "\u{00A0}", ConsoleDates::date($at)).' · '.str_replace(' ', "\u{00A0}", ConsoleDates::time($at, 'g:i A'));
    }
}
