<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\Madad\EngineKeys;
use App\Services\Madad\Engines;
use App\Services\SettingsRepository;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\UnorderedList;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Admin panel → Engines for calls: each engine, judge and model that gets something of a call (Engines), with its switch, its
 * time limit and what is still missing. A row with something missing cannot be switched on; one that is on can always be
 * switched off. A switch counts with the relay's next question, within seconds.
 *
 * @property-read Schema $form
 */
class CallEngines extends Page
{
    private const COMPANIES = [
        'soniox' => 'Soniox', 'groq' => 'Groq', 'azure_mai' => 'Microsoft (Azure Speech)', 'anthropic' => 'Anthropic (Claude)', 'elevenlabs' => 'ElevenLabs',
        'assemblyai' => 'AssemblyAI', 'gemini' => 'Google Gemini', 'openai' => 'OpenAI', 'echonova' => 'EchoNova (Sada)', 'munsit' => 'Munsit',
    ];

    private const KINDS = [
        'engine' => 'Listens to a sentence a second time',
        'judge' => 'Listens and decides between two versions',
        'model' => 'Reads the words of a call',
    ];

    /** What is missing at the company, for all its rows together; the other parts are named at each row. */
    private const COMPANY_PARTS = ['allowed', 'opted_out', 'key'];

    /** What this page itself fills in. */
    private const OWN_PARTS = ['timeout_ms', 'on'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::AdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Engines for calls';

    protected static ?string $slug = 'engines-for-calls';

    protected ?string $subheading = 'What may get something of a call. A switch counts within seconds, for running calls too.';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * What the page showed when it was opened: only what was changed here is written, so that an open page never brings back
     * what somebody else switched off in the meantime.
     *
     * @var array{rows: array<string, array{on: bool, seconds: int}>, since: array<string, string|null>}
     */
    #[Locked]
    public array $shown = ['rows' => [], 'since' => []];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return config('madad.open') === true && $user instanceof User && $user->is_super_admin;
    }

    public function mount(Engines $engines): void
    {
        $this->fillForm($engines);
    }

    public function form(Schema $schema): Schema
    {
        $engines = app(Engines::class);
        $sections = [];
        foreach (self::COMPANIES as $company => $name) {
            $ids = array_values(array_filter($engines->ids(), fn (string $id): bool => ($engines->row($id)['company'] ?? null) === $company));
            if ($ids === []) {
                continue;
            }
            $sections[] = Section::make($name)->schema([
                ...self::points(fn (Engines $engines): array => self::missingAt($company, $ids[0], $engines)),
                ...($engines->asksOptOut($company) ? [$this->trainingOff($company)] : []),
                ...array_map($this->rowOf(...), $ids),
            ]);
        }

        // "Confirm it's you" before a switch changes (ConfirmItsYou): shown until this browser gave the proof in 10 minutes.
        return $schema->statePath('data')->components([...$sections, ConfirmItsYou::field()]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save')->submit('save')->keyBindings(['mod+s'])])]),
        ]);
    }

    public function save(Engines $engines): void
    {
        abort_unless(self::canAccess(), 403);
        $state = $this->form->getState();
        ConfirmItsYou::confirm($state, $this->form);

        $since = [];
        foreach ($this->shown['since'] as $company => $before) {
            $day = ($state['since'][$company] ?? null) === null ? null : Carbon::parse((string) $state['since'][$company])->toDateString();
            if ($day !== $before) {
                $since[$company] = $day;
            }
        }
        $rows = [];
        app(SettingsRepository::class)->flush();
        foreach ($this->shown['rows'] as $id => $before) {
            $typed = (array) ($state['rows'][self::key($id)] ?? []);
            // A switch that cannot be used is not sent: it stays as it was.
            $now = ['on' => (bool) ($typed['on'] ?? $before['on']), 'seconds' => (int) ($typed['seconds'] ?? $before['seconds'])];
            // Only what was changed here, over the row as it is saved now: somebody else may have changed the rest since.
            $saved = self::saved($id, $engines);
            $row = array_replace($saved, array_diff_assoc($now, $before));
            if ($row !== $saved) {
                $rows[$id] = $row;
            }
        }
        if (($faults = self::faults($rows, $since, $engines)) !== []) {
            foreach ($faults as $id => $fault) {
                $this->addError('data.rows.'.self::key($id).'.on', $fault);
            }
            Notification::make()->title('Nothing saved')->body('Correct what is marked in red.')->danger()->send();

            return;
        }

        $by = (int) auth()->id();
        $log = [];
        foreach ($since as $company => $day) {
            $engines->setTrainingOff($company, $day, $by);
            $log[] = self::COMPANIES[$company].($day === null ? ': training is not confirmed as off any more' : ": training off since {$day}");
        }
        foreach ($rows as $id => $row) {
            $engines->set($id, $row['on'], $row['seconds'] * 1000, $by);
            $log[] = "{$id} ".($row['on'] ? 'on' : 'off').", {$row['seconds']} s";
        }
        if ($log !== []) {
            app(AuditLog::class)->record('settings_changed', $by, null, 'Engines for calls: '.implode(' · ', $log));
        }
        $this->fillForm($engines);
        Notification::make()->title($log === [] ? 'Nothing to save' : 'Saved')->success()->send();
    }

    /**
     * The rows that may not be switched on, with the reason.
     *
     * @param  array<string, array{on: bool, seconds: int}>  $rows  only those that change
     * @param  array<string, string|null>  $since  only what changes
     * @return array<string, string>
     */
    private static function faults(array $rows, array $since, Engines $engines): array
    {
        $faults = [];
        foreach ($rows as $id => $row) {
            if (! $row['on']) {
                continue;
            }
            $company = (string) ($engines->row($id)['company'] ?? '');
            $missing = array_diff($engines->missing($id), self::OWN_PARTS);
            if (array_key_exists($company, $since)) {
                $missing = $since[$company] === null && $engines->asksOptOut($company) ? [...$missing, 'opted_out'] : array_diff($missing, $since[$company] === null ? [] : ['opted_out']);
            }
            if ($missing !== []) {
                $faults[$id] = 'It cannot be switched on: something is still missing.';
            }
        }

        return $faults;
    }

    private function rowOf(string $id): Fieldset
    {
        $row = (array) app(Engines::class)->row($id);
        $key = self::key($id);
        $isShut = fn (Engines $engines): bool => array_diff($engines->missing($id), self::OWN_PARTS) !== [];

        return Fieldset::make((string) $row['model'])->columns(2)->schema([
            Toggle::make("rows.{$key}.on")->label('On')
                // Off and with something missing: it cannot be switched on. One that is on can always be switched off.
                ->disabled(fn (Engines $engines): bool => ! ($this->shown['rows'][$id]['on'] ?? false) && $isShut($engines))
                ->helperText(self::KINDS[(string) $row['kind']] ?? null),
            TextInput::make("rows.{$key}.seconds")->label('Time limit')->suffix('seconds')->integer()->required()
                ->minValue(Engines::MIN_SECONDS)->maxValue(Engines::MAX_SECONDS)
                ->helperText('Slower answers are not used.'),
            ...self::points(fn (Engines $engines): array => self::missingIn($id, $engines)),
            Text::make(fn (Engines $engines): string => self::changed($engines->row($id) ?? []))
                ->visible(fn (Engines $engines): bool => ($engines->row($id)['at'] ?? null) !== null)->columnSpanFull(),
        ]);
    }

    private function trainingOff(string $company): DatePicker
    {
        return DatePicker::make("since.{$company}")->label('Training is switched off in our account since')
            ->native()->maxDate(today())
            ->helperText('Look in the account first. Empty: not confirmed, and nothing of a call goes there.');
    }

    /**
     * "Still missing" and the points below it, one below the other; nothing when nothing is. The text is inline: as a block of
     * its own the list would set its point at the last line of a long one.
     *
     * @param  callable(Engines): list<string>  $points
     * @return list<Component>
     */
    private static function points(callable $points): array
    {
        $isThere = fn (Engines $engines): bool => $points($engines) !== [];

        return [
            Text::make('Still missing:')->visible($isThere)->columnSpanFull(),
            UnorderedList::make(fn (Engines $engines): array => array_map(fn (string $point): Text => Text::make($point)->extraAttributes(['style' => 'display: inline']), $points($engines)))
                ->columns(['default' => 1, 'sm' => 1, 'lg' => 1])->visible($isThere)->columnSpanFull(),
        ];
    }

    /** @return list<string> what is missing at [$company], for all its rows; [$id] is one of them */
    private static function missingAt(string $company, string $id, Engines $engines): array
    {
        $points = [];
        foreach (array_intersect(self::COMPANY_PARTS, $engines->missing($id)) as $part) {
            array_push($points, ...match ($part) {
                'allowed' => Engines::toDo($company) ?: ['This company may not get anything of a call for now.'],
                'opted_out' => ['Somebody has to confirm below that training is switched off in our account.'],
                default => [EngineKeys::places($company) === [] ? 'It has no key of its own for calls (Keys for calls).' : 'It has no key of its own for calls, or no region (Keys for calls).'],
            });
        }

        return $points;
    }

    /** @return list<string> what is missing in the row [$id] itself */
    private static function missingIn(string $id, Engines $engines): array
    {
        $trains = $engines->row($id)['trains'] ?? null;

        return array_values(array_map(fn (string $part): string => match ($part) {
            'driver' => 'It is not built yet.',
            'price' => 'Its price is not known.',
            'keeps' => 'It is not known how long the company keeps what it gets.',
            'deletes' => 'It is not known how the company deletes what it got.',
            'trains' => $trains === true ? 'The company trains on what it gets.' : 'It is not known whether the company trains on what it gets.',
            'privacy_page' => 'Our privacy page does not name it.',
            default => 'It is not in the list of engines.',
        }, array_diff($engines->missing($id), self::COMPANY_PARTS, self::OWN_PARTS)));
    }

    /** @param  array<string, mixed>  $row */
    private static function changed(array $row): string
    {
        $at = Carbon::parse((string) ($row['at'] ?? 'now'))->setTimezone(app(SettingsRepository::class)->consoleTimezone());

        return 'Changed by '.(User::query()->whereKey($row['by'] ?? 0)->value('name') ?? 'somebody who is gone').' on '.$at->format('j M Y, g:i A');
    }

    /** @return array{on: bool, seconds: int} the row [$id] as it is saved now, with the usual time limit where it has none */
    private static function saved(string $id, Engines $engines): array
    {
        $row = (array) $engines->row($id);

        return ['on' => $row['on'], 'seconds' => intdiv($row['timeout_ms'] ?? (Engines::USUAL_SECONDS[$row['kind']] ?? Engines::MIN_SECONDS) * 1000, 1000)];
    }

    private function fillForm(Engines $engines): void
    {
        $this->shown = ['rows' => [], 'since' => []];
        foreach ($engines->ids() as $id) {
            $row = (array) $engines->row($id);
            $this->shown['rows'][$id] = self::saved($id, $engines);
            if ($engines->asksOptOut((string) $row['company'])) {
                $this->shown['since'][(string) $row['company']] = $engines->trainingOff((string) $row['company']);
            }
        }
        $this->form->fill([
            'rows' => array_combine(array_map(self::key(...), array_keys($this->shown['rows'])), array_values($this->shown['rows'])),
            'since' => $this->shown['since'],
        ]);
    }

    /** An engine's id as a form key: a state path reads the dot in "mai-2.5" as nesting. */
    private static function key(string $id): string
    {
        return str_replace('.', '__', $id);
    }
}
