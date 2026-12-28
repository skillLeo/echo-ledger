<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Enums\SttUseCase;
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
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Admin panel → Engines for calls: each engine, judge and model that may check what was said in a call (Engines), with its
 * switch, its time limit and what is still missing. A row with something missing cannot be switched on; one that is on can
 * always be switched off. A switch counts with the relay's next question. What hears a call live is not switched here: the
 * page only says who that is, what it gets and where it is set.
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

    /** The page every company has to stand on before it gets anything. */
    private const PRIVACY_PAGE = 'views/legal/privacy.blade.php';

    /** What this page itself fills in. */
    private const OWN_PARTS = ['timeout_ms', 'on'];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedAdjustmentsHorizontal;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::AdjustmentsHorizontal;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Engines for calls';

    protected static ?string $slug = 'engines-for-calls';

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

    /** How a switch counts; or, while the list of closed companies cannot be trusted, that nothing is open. */
    public function getSubheading(): string
    {
        return self::closedListFault()
            ?? 'The engines, judges and models that may check a call. One that is switched off is gone from running calls within a minute. One that is switched on is there for new calls; a running call may get it later, or not at all.';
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
                ...self::points(fn (Engines $engines): array => self::sentences($ids[0], array_intersect($engines->missing($ids[0]), self::COMPANY_PARTS), $engines)),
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
            self::heardLive(),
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
        $rows = $switchedOn = [];
        app(SettingsRepository::class)->flush();
        foreach ($this->shown['rows'] as $id => $before) {
            $typed = (array) ($state['rows'][self::key($id)] ?? []);
            // A switch that cannot be used is not in the state. What the browser sent for it is looked at all the same, so
            // that it is refused with its reason.
            $now = [
                'on' => (bool) ($typed['on'] ?? $this->data['rows'][self::key($id)]['on'] ?? $before['on']),
                'seconds' => (int) ($typed['seconds'] ?? $before['seconds']),
            ];
            // Only what was changed here, over the row as it is saved now: somebody else may have changed the rest since.
            $saved = self::saved($id, $engines);
            $row = array_replace($saved, array_diff_assoc($now, $before));
            if ($row === $saved) {
                continue;
            }
            $rows[$id] = $row;
            if ($row['on'] && ! $saved['on']) {
                $switchedOn[] = $id;
            }
        }
        if (($faults = self::faults($switchedOn, $since, $engines)) !== []) {
            foreach ($faults as $id => $fault) {
                $this->addError('data.rows.'.self::key($id).'.on', $fault);
                // A switch that cannot be used goes back, or it would refuse the next save too.
                if (self::isShut($id, $engines)) {
                    $this->data['rows'][self::key($id)]['on'] = false;
                }
            }
            Notification::make()->title('Nothing saved')->body('Correct what is marked in red.')->danger()->send();

            return;
        }

        $by = (int) auth()->id();
        // A line for each change, right after it is saved: all of them in one are longer than a line of the log can be.
        $log = static fn (string $what) => app(AuditLog::class)->record('settings_changed', $by, null, 'Engines for calls: '.$what);
        foreach ($since as $company => $day) {
            $engines->setTrainingOff($company, $day, $by);
            $log(self::COMPANIES[$company].($day === null ? ': training is not confirmed as off any more' : ": training off since {$day}"));
        }
        foreach ($rows as $id => $row) {
            $engines->set($id, $row['on'], $row['seconds'] * 1000, $by);
            $log(($engines->row($id)['model'] ?? $id).' '.($row['on'] ? 'on' : 'off').", {$row['seconds']} s");
        }
        $this->fillForm($engines);
        Notification::make()->title($since === [] && $rows === [] ? 'Nothing to save' : 'Saved')->success()->send();
    }

    /**
     * Those of [$ids] that may not be switched on, each with what it still needs.
     *
     * @param  list<string>  $ids
     * @param  array<string, string|null>  $since  the days that change with the same save
     * @return array<string, string>
     */
    private static function faults(array $ids, array $since, Engines $engines): array
    {
        $faults = [];
        foreach ($ids as $id) {
            $row = (array) $engines->row($id);
            $missing = array_diff($engines->missing($id), self::OWN_PARTS);
            if ($row['needs_opt_out'] && array_key_exists($row['company'], $since)) {
                $missing = [...array_diff($missing, ['opted_out']), ...($since[$row['company']] === null ? ['opted_out'] : [])];
            }
            if ($missing !== []) {
                $faults[$id] = 'It cannot be switched on yet. '.implode(' ', self::sentences($id, $missing, $engines));
            }
        }

        return $faults;
    }

    /** Whether something is missing in the row [$id] that is not filled in on this page. */
    private static function isShut(string $id, Engines $engines): bool
    {
        return array_diff($engines->missing($id), self::OWN_PARTS) !== [];
    }

    /** Who hears a call while it runs. That is set elsewhere, so there is no switch: only what it gets, and the way there. */
    private static function heardLive(): Section
    {
        $sides = ['both' => 'both sides', 'client_only' => 'the other people'][app(SettingsRepository::class)->captionChannels()] ?? null;
        $gets = static fn (string $when): string => $sides === null
            ? 'Captions are off for everybody now, so no live sound of a call goes there.'
            : "{$when} it gets the live sound of {$sides}, and the names and words it should know.";
        $captions = app(SettingsRepository::class)->providerFor(SttUseCase::LiveCaptions);
        $instead = implode(' or ', array_diff([self::COMPANIES['assemblyai'], self::COMPANIES['soniox']], [self::COMPANIES[$captions->value] ?? '']));

        return Section::make('Heard live, not switched here')->columns(['default' => 1, 'lg' => 2])
            ->description('They get this whatever is switched below. The Call Assistant and the transcripts have settings of their own too.')
            ->schema([
                Fieldset::make('Live captions: '.(self::COMPANIES[$captions->value] ?? $captions->getLabel()))->columns(1)->schema([
                    Text::make($gets('While captions run').($sides === null ? '' : " When it cannot take a call, {$instead} can get the sound in its place.")),
                    Text::make('Set in Settings › Captions.'),
                    Actions::make([Action::make('openCaptions')->label('Open Settings')->color('gray')->url(fn (): string => Settings::getUrl(panel: 'admin'))]),
                ]),
                Fieldset::make('Translated calls: '.self::COMPANIES['soniox'])->columns(1)->schema([
                    Text::make($gets('While a call is translated')),
                    Text::make('Set in Interface flags, "Madad: translated captions in calls" and "Madad: the new call window". Which plans have it is set in Plans.'),
                    Actions::make([Action::make('openFlags')->label('Open Interface flags')->color('gray')->url(fn (): string => InterfaceFlagsPage::getUrl(panel: 'admin'))]),
                ]),
            ]);
    }

    private function rowOf(string $id): Fieldset
    {
        $row = (array) app(Engines::class)->row($id);
        $key = self::key($id);

        return Fieldset::make((string) $row['model'])->columns(2)->schema([
            Toggle::make("rows.{$key}.on")->label('On')
                // Off and with something missing: it cannot be switched on. One that is on can always be switched off.
                ->disabled(fn (Engines $engines): bool => ! ($this->shown['rows'][$id]['on'] ?? false) && self::isShut($id, $engines))
                ->helperText(self::KINDS[(string) $row['kind']] ?? null),
            TextInput::make("rows.{$key}.seconds")->label('Time limit')->suffix('seconds')->integer()->required()
                ->minValue(Engines::MIN_SECONDS)->maxValue(Engines::MAX_SECONDS)
                ->helperText('Slower answers are not used.'),
            // The theme greys every text; this one has to be seen.
            Text::make('On, but shut: no check goes there while something is missing.')->extraAttributes(['style' => 'color: var(--text)'])->columnSpanFull()
                ->visible(fn (Engines $engines): bool => ($engines->row($id)['on'] ?? false) && self::isShut($id, $engines)),
            ...self::points(fn (Engines $engines): array => self::sentences($id, array_diff($engines->missing($id), self::COMPANY_PARTS, self::OWN_PARTS), $engines)),
            Text::make(fn (Engines $engines): string => self::changed($engines->row($id) ?? []))
                ->visible(fn (Engines $engines): bool => ($engines->row($id)['at'] ?? null) !== null)->columnSpanFull(),
        ]);
    }

    private function trainingOff(string $company): DatePicker
    {
        return DatePicker::make("since.{$company}")->label('Training is switched off in our account since')
            ->native()->maxDate(today())
            ->helperText('Look in the account first. Empty: not confirmed, and no clip for a check goes there.');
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

    /**
     * What each of [$parts] of the row [$id] still needs, in plain words.
     *
     * @param  array<int, string>  $parts  of Engines::PARTS
     * @return list<string>
     */
    private static function sentences(string $id, array $parts, Engines $engines): array
    {
        $row = (array) $engines->row($id);
        $company = (string) ($row['company'] ?? '');

        return array_merge(...array_values(array_map(fn (string $part): array => match ($part) {
            'allowed' => self::notAllowed($company),
            'opted_out' => ['Somebody has to confirm that training is switched off in our account.'],
            'key' => self::keyNeeds($company),
            'driver' => [match (true) {
                ! $row['built'] => 'It is not built yet.',
                $row['needs'] !== [] => 'It still needs: '.implode(', ', $row['needs']).'.',
                default => 'It names no model.',
            }],
            'price' => ['Its price is not known.'],
            'keeps' => ['It is not known how long the company keeps what it gets.'],
            'deletes' => ['It is not known how the company deletes what it got.'],
            'trains' => [$row['trains'] === true ? 'The company trains on what it gets.' : 'It is not known whether the company trains on what it gets.'],
            'privacy_page' => [self::isOnOurPage($company) ? 'Our privacy page names it, but does not say yet all that it has to say.' : 'Our privacy page does not name it.'],
            default => ['It is not in the list of engines.'],
        }, $parts)));
    }

    /** @return list<string> what must be done before [$company] may get anything for a check */
    private static function notAllowed(string $company): array
    {
        $toDo = Engines::toDo($company);

        return match (true) {
            app(EngineKeys::class)->mayBeUsed($company) => $toDo,
            self::closedListFault() !== null => [...$toDo, 'Shut like all others until the list of closed companies is right (top of this page).'],
            ! in_array($company, (array) config('madad.MA-04d.engines_not_allowed'), true) => [...$toDo, 'It may not hear customers now (Settings, '.(self::COMPANIES[$company] ?? $company).').'],
            default => $toDo ?: ['It is on the list of closed companies (config/madad.php).'],
        };
    }

    /** What is wrong with the list of closed companies itself, which shuts every engine; null when it can be trusted. */
    private static function closedListFault(): ?string
    {
        if (! is_array(config('madad.MA-04d.engines_not_allowed'))) {
            return 'Every engine is shut: the list of closed companies is missing in config/madad.php.';
        }
        $unknown = app(EngineKeys::class)->unknownNames();

        return $unknown === [] ? null
            : 'Every engine is shut: the list of closed companies names "'.implode('", "', $unknown).'", and no company here has that name. Correct it in config/madad.php.';
    }

    /** @return list<string> what is missing at the key of [$company] */
    private static function keyNeeds(string $company): array
    {
        $keys = app(EngineKeys::class);
        $key = $keys->key($company);
        $noRegion = EngineKeys::places($company) !== [] && $keys->place($company) === null;
        if ($key === null) {
            return [$noRegion ? 'It has no key of its own for calls, and no region (Keys for calls).' : 'It has no key of its own for calls (Keys for calls).'];
        }

        return [
            ...($keys->isTranscriptsKey($company, $key) ? ['Its key for calls is one the server uses for something else too. It needs one of its own (Keys for calls).'] : []),
            ...($noRegion ? ['Its key for calls has no region (Keys for calls).'] : []),
        ];
    }

    /** Whether our privacy page has [$company] in its table of who gets what, whatever it says there. */
    private static function isOnOurPage(string $company): bool
    {
        return str_contains((string) file_get_contents(resource_path(self::PRIVACY_PAGE)), '<td>'.Str::before(self::COMPANIES[$company] ?? '?', ' ('));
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
