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
            ->query(fn (): Builder => AuditEvent::query()->where('user_id', auth()->id()))
            ->defaultSort('id', 'desc')
            ->columns([
                // The day in the reader's order: "Dec 22, 2026 · 3:32 PM", "22 دسمبر 2026 · 3:32 شام".
                TextColumn::make('created_at')->label(__('When'))->dateTime(fn (): string => ConsoleDates::urdu() ? 'j F Y · g:i A' : 'M j, Y · g:i A'),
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
            // The filter button's badge shows once a filter is on, not as a 0 (see the theme).
            ->filtersTriggerAction(fn (Action $action, Table $table): Action => $action
                ->extraAttributes(fn (): array => ['data-active-filters' => (string) $table->getActiveFiltersCount()]))
            ->filters([
                SelectFilter::make('event')->label(__('Event'))->options(array_map(fn (string $label): string => __($label), AuditLog::EVENTS)),
            ])
            ->paginated([25, 50, 100])
            ->emptyStateIcon(Heroicon::OutlinedShieldCheck)
            ->emptyStateHeading(__('Nothing recorded yet'));
    }

    /** The sign-ins to the console: written before the browser holds the person, so their actor reads as the system. */
    private const CONSOLE_SIGN_INS = ['login', 'login_failed'];

    public static function actorLabel(AuditEvent $event): string
    {
        return match (true) {
            $event->actor === 'device' => Device::query()->whereKey($event->device_id)->value('name') ?? __('A removed device'),
            $event->actor === 'web', in_array($event->event, self::CONSOLE_SIGN_INS, true) => __('Console'),
            // Since v1.5: the app the connector's call came from ("Claude").
            $event->actor === 'connector' => (string) ($event->meta['client'] ?? __('A connected app')),
            default => Brand::name(),
        };
    }

    /**
     * What an event's line says beyond its name: "Galaxy S25 Ultra" of "Device signed in with a code: Galaxy S25 Ultra",
     * "Acme kickoff" of "Share link made for Acme kickoff"; nothing when the line is the name ("Signed in"). A line in
     * other words (a connected app's call) is shown whole.
     */
    public static function details(AuditEvent $event): ?string
    {
        $summary = trim((string) $event->summary);
        $name = AuditLog::EVENTS[$event->event] ?? null;
        if ($summary === '' || $summary === $name) {
            return null;
        }
        foreach ([': ', ' for ', ' to '] as $join) {
            if ($name !== null && str_starts_with($summary, $name.$join) && trim(substr($summary, strlen($name.$join))) !== '') {
                return trim(substr($summary, strlen($name.$join)));
            }
        }

        return $summary;
    }
}
