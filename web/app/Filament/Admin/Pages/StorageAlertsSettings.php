<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Services\AuditLog;
use App\Services\SettingsRepository;
use App\Services\Staff\StaffAccess;
use App\Services\Storage\StorageAlertSettings as Alerts;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

/**
 * Admin panel → Storage alerts (STO-B, docs/PLAN_STORAGE.md §3, §6): the levels, how often each is told by push and
 * email, the quiet hours, the admin's own disk alert and each level's email words in English and Urdu.
 *
 * @property-read Schema $form
 */
class StorageAlertsSettings extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::BellAlert;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 6;

    protected static ?string $title = 'Storage alerts';

    protected static ?string $slug = 'storage-alerts';

    public const LEVEL_NAMES = ['notice' => 'Notice', 'warning' => 'Warning', 'urgent' => 'Urgent', 'full' => 'Full'];

    public const PER_NAMES = [Alerts::PER_ONCE => 'while the level lasts', Alerts::PER_DAY => 'a day'];

    /** @var array<string, mixed> */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return StaffAccess::can('settings.manage');
    }

    public function getSubheading(): ?string
    {
        return 'When people\'s storage fills up, they are told in the apps, by notification and by email. Nothing is sent in the quiet hours, and each message goes as soon as space is freed.';
    }

    public function mount(Alerts $alerts): void
    {
        $state = [];
        foreach ($alerts->percents() as $level => $percent) {
            $state["percent_{$level}"] = $percent;
        }
        foreach ($alerts->counts() as $level => $channels) {
            foreach ($channels as $channel => $count) {
                $state["{$level}_{$channel}_times"] = $count['times'];
                $state["{$level}_{$channel}_per"] = $count['per'];
            }
        }
        $quiet = $alerts->quiet();
        $state['quiet_on'] = $quiet['on'];
        $state['quiet_start'] = $quiet['start'];
        $state['quiet_end'] = $quiet['end'];
        $state['quiet_timezone'] = $quiet['timezone'];
        $state['disk_percent'] = $alerts->diskPercent();
        $stored = (array) (app(SettingsRepository::class)->get(Alerts::KEY_TEMPLATES) ?? []);
        foreach (Alerts::LANGUAGES as $language) {
            foreach (Alerts::LEVELS as $level) {
                $state["template_{$language}_{$level}_subject"] = $stored[$language][$level]['subject'] ?? null;
                $state["template_{$language}_{$level}_intro"] = $stored[$language][$level]['intro'] ?? null;
            }
        }
        $this->form->fill($state);
    }

    /** Four fields in a row on a wide screen, two from 640 px, one under the other on a phone (BW-72). */
    private const FOUR_ACROSS = ['default' => 1, 'sm' => 2, 'lg' => 4];

    public function form(Schema $schema): Schema
    {
        $times = fn (string $name, string $label): TextInput => TextInput::make($name)->label($label)->integer()->required()->minValue(0)->maxValue(Alerts::MAX_TIMES);
        $per = fn (string $name): Select => Select::make($name)->hiddenLabel()->options(self::PER_NAMES)->selectablePlaceholder(false)->required();

        return $schema->statePath('data')->components([
            Section::make('Levels')->description('How full the storage is when each level starts. Full is the limit itself: from there new recordings are not saved to the account.')
                ->columns(self::FOUR_ACROSS)->schema([
                    TextInput::make('percent_notice')->label('Notice (%)')->integer()->required()->minValue(1)->maxValue(97)
                        ->rule(fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                            if ((int) $value >= (int) $get('percent_warning')) {
                                $fail('Notice starts below Warning.');
                            }
                        }),
                    TextInput::make('percent_warning')->label('Warning (%)')->integer()->required()->minValue(2)->maxValue(98)
                        ->rule(fn (Get $get): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($get): void {
                            if ((int) $value >= (int) $get('percent_urgent')) {
                                $fail('Warning starts below Urgent.');
                            }
                        }),
                    TextInput::make('percent_urgent')->label('Urgent (%)')->integer()->required()->minValue(3)->maxValue(99),
                    TextInput::make('percent_full')->label('Full (%)')->disabled()->dehydrated(false)->helperText('Always the limit.'),
                ]),
            Section::make('How often')->description('At most this many notifications and emails per level. "A day" spreads them over the hours outside the quiet hours (3 a day: morning, afternoon, evening). 0 sends none.')
                ->schema(array_map(fn (string $level): Grid => Grid::make(self::FOUR_ACROSS)->schema([
                    $times("{$level}_push_times", self::LEVEL_NAMES[$level].': notifications'),
                    $per("{$level}_push_per"),
                    $times("{$level}_email_times", self::LEVEL_NAMES[$level].': emails'),
                    $per("{$level}_email_per"),
                ]), Alerts::LEVELS)),
            Section::make('Quiet hours')->description('No storage notification or email is sent in these hours. A recording refused because storage is full is still told at once.')
                ->columns(self::FOUR_ACROSS)->schema([
                    Toggle::make('quiet_on')->label('Quiet hours on'),
                    TextInput::make('quiet_start')->label('From (HH:MM)')->required()->regex('/^([01]\d|2[0-3]):[0-5]\d$/')->placeholder('22:00'),
                    TextInput::make('quiet_end')->label('Until (HH:MM)')->required()->regex('/^([01]\d|2[0-3]):[0-5]\d$/')->placeholder('08:00'),
                    Select::make('quiet_timezone')->label('Time zone')->searchable()->required()
                        ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list())),
                ]),
            Section::make('Server disk')->description('The super admins are emailed once a day while the disk holding the recordings is this full.')
                ->schema([TextInput::make('disk_percent')->label('Alert at (%)')->integer()->required()->minValue(1)->maxValue(100)]),
            ...array_map(fn (string $language): Section => Section::make($language === 'ur' ? 'Email templates: Urdu' : 'Email templates: English')
                ->description('Each level\'s subject and opening words. Empty: the built-in words shown in grey. {used}, {total} and {percent} are filled in. The bar, what happens next and the buttons are always there.')
                ->collapsible()->collapsed()
                ->schema(array_merge(...array_map(fn (string $level): array => [
                    TextInput::make("template_{$language}_{$level}_subject")->label(self::LEVEL_NAMES[$level].': subject')->maxLength(150)
                        ->placeholder(Alerts::defaultTemplate($level, $language)['subject'])->extraInputAttributes(['dir' => 'auto']),
                    Textarea::make("template_{$language}_{$level}_intro")->label(self::LEVEL_NAMES[$level].': opening words')->maxLength(1000)->rows(2)
                        ->placeholder(Alerts::defaultTemplate($level, $language)['intro'])->extraInputAttributes(['dir' => 'auto']),
                ], Alerts::LEVELS))), Alerts::LANGUAGES),
            // "Confirm it's you" before the save (ConfirmItsYou): shown until this browser gave the proof in 10 minutes.
            ConfirmItsYou::field(),
        ]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save')->submit('save')])]),
        ]);
    }

    public function save(SettingsRepository $settings): void
    {
        abort_unless(StaffAccess::can('settings.manage'), 403);
        $data = $this->form->getState();
        ConfirmItsYou::confirm($data, $this->form);
        $counts = [];
        foreach (Alerts::LEVELS as $level) {
            foreach (Alerts::CHANNELS as $channel) {
                $counts[$level][$channel] = [
                    'times' => max(0, min(Alerts::MAX_TIMES, (int) ($data["{$level}_{$channel}_times"] ?? 0))),
                    'per' => ($data["{$level}_{$channel}_per"] ?? null) === Alerts::PER_DAY ? Alerts::PER_DAY : Alerts::PER_ONCE,
                ];
            }
        }
        $templates = [];
        foreach (Alerts::LANGUAGES as $language) {
            foreach (Alerts::LEVELS as $level) {
                $subject = trim((string) ($data["template_{$language}_{$level}_subject"] ?? ''));
                $intro = trim((string) ($data["template_{$language}_{$level}_intro"] ?? ''));
                if ($subject !== '' || $intro !== '') {
                    $templates[$language][$level] = ['subject' => $subject !== '' ? $subject : null, 'intro' => $intro !== '' ? $intro : null];
                }
            }
        }
        $settings->setMany([
            Alerts::KEY_PERCENTS => ['notice' => (int) $data['percent_notice'], 'warning' => (int) $data['percent_warning'], 'urgent' => (int) $data['percent_urgent']],
            Alerts::KEY_COUNTS => $counts,
            Alerts::KEY_QUIET => ['on' => (bool) ($data['quiet_on'] ?? false), 'start' => (string) $data['quiet_start'], 'end' => (string) $data['quiet_end'], 'timezone' => (string) $data['quiet_timezone']],
            Alerts::KEY_DISK_PERCENT => (int) $data['disk_percent'],
            Alerts::KEY_TEMPLATES => $templates === [] ? null : $templates,
        ]);
        app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, 'Storage alert settings changed');
        Notification::make()->title('Saved')->success()->send();
    }
}
