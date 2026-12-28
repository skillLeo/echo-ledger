<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\Madad\AiSteps;
use App\Services\Madad\CallSwitch;
use App\Services\Madad\LanguageSwitch;
use App\Services\SettingsRepository;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Carbon;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Admin panel → AI in calls: each kind of question a call may ask a model (AiSteps), with its switch, its time limit, and how
 * many questions and how much money one call may take of it. A kind whose model is not open cannot be switched on; one that is
 * on can always be switched off. Above them stands the one switch for all of Madad in calls (CallSwitch), and under it which
 * languages are open for customers (LanguageSwitch).
 *
 * @property-read Schema $form
 */
class CallAiSteps extends Page
{
    /** What a kind is for, and what is left when it is off. */
    private const ABOUT = [
        'translation' => 'Translates a line again after its words were corrected. Off: the corrected line stands there without a translation.',
        'first_look' => 'Reads each new line together with the file. Off: only the checks by code look at it.',
        'second_look' => 'Reads a line a second time.',
        'sentence' => 'Writes the sentence to say when something does not fit. Off: the card shows what does not fit, without a sentence.',
        'short_reply' => 'Writes a short reply after each line, for people who chose “Every line”. Off: they get none.',
        'answer' => 'Looks a question up on the web. Off: only the call and the file are asked.',
        'before_call' => 'Writes the sentences to prepare a call. Off: the file is shown without them.',
        'missed' => 'Chooses the lines for “What did I miss?”. Off: the newest lines with a clear number or day are shown.',
        'after_call' => 'Reads a finished call, or a document, for new facts. Off: nothing new is learned from it.',
        'keep_warm' => 'Small questions that keep the file ready while nobody speaks. Off: the next answer after a pause is slower and costs more.',
    ];

    /** The first row: its name, what stops when it is off and what goes on, and what its switch says. */
    public const IN_CALLS = [
        'name' => 'Madad in calls',
        'about' => 'This switch stops more than the ones below: the translated captions and the checks by code too. Off: no call starts with them, and none of the questions below is asked. Calls that run now lose the checks within a minute and the translated captions after 15 minutes at the latest. The normal captions and the recording go on.',
        'help' => 'While it is off, the switches below do nothing. They stay as they are.',
    ];

    /** The row of the languages: what a closed one stops and for whom, and why a mixed kind counts beside its language. */
    public const LANGUAGES = [
        'name' => 'Languages open for customers',
        'about' => 'Open a language only when its quality was measured and is good enough. Closed: a customer’s call in it gets no translated captions and no checks, and a call that runs now loses the checks within a minute and the translated captions after 15 minutes at the latest. The normal captions and the recording go on. A finished call in it is not read for its file until the language is open. You and our test accounts keep every language.',
        'mixed' => 'English words can come into a call in Arabic or Urdu at any time. So a call in Urdu needs “Urdu” and “Urdu with English”, and a call in Arabic needs “Arabic” and “Arabic with English”. While nobody knows the language of a call, it needs all five. On the phone every call of a customer needs all five, because nobody listens for the language there.',
    ];

    /** The third row: what a limit does and what all of them together can cost; and why a kind that was saved as on is off. */
    public const LIMITS = [
        'name' => 'The limits of one call',
        'reached' => 'When a kind has used up its questions or its money, it is quiet for the rest of that call. The other kinds, the captions and the checks by code go on.',
        'cost' => 'One call costs :call at the most, all together: when that is used up, every kind below is quiet, and the captions go on. The limits of all kinds together: :all. The kinds that are on now: :on. What the engines that listen cost is in the :call too.',
        'range' => 'It was saved as on, but calls do not ask it, because what is saved is out of its range (:fields): the usual number stands there now.',
    ];

    /**
     * Beside a kind whose saved numbers are not the usual ones: those may have changed since it was saved. Nothing is raised
     * by itself, because it is money.
     */
    public const USUAL = 'Other numbers than the usual ones are saved here. The usual ones: :seconds seconds, :asks questions, :cents US cents. To use them, write them here and save.';

    /** The fields of a row, as the form and the log name them. */
    private const FIELDS = ['on', 'seconds', 'asks', 'cents', 'fast'];

    /** The switch for the fast way of a kind that has one (AiSteps::FAST), and what it costs. */
    public const FAST = [
        'name' => 'Fast mode',
        'help' => 'Off: the usual price. On: the sentence comes sooner and costs twice as much, so the money of a call is used up after half as many.',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleBottomCenterText;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::ChatBubbleBottomCenterText;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'AI in calls';

    protected static ?string $slug = 'ai-in-calls';

    protected ?string $subheading = 'What a call may ask an AI model for. A switch counts within seconds, for running calls too. The captions, the live translation and the checks by code go on without any of it.';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /**
     * What the page showed when it was opened: only what was changed here is written, so that an open page never brings back
     * what somebody else switched off in the meantime.
     *
     * @var array<string, array{on: bool, seconds: float|null, asks: int|null, cents: int|null, fast?: bool}>
     */
    #[Locked]
    public array $shown = [];

    /** The first row's switch, as the page showed it when it was opened. */
    #[Locked]
    public bool $inCalls = false;

    /** @var array<string, bool> which languages are open, as the page showed them when it was opened */
    #[Locked]
    public array $open = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return config('madad.open') === true && $user instanceof User && $user->is_super_admin;
    }

    public function mount(AiSteps $steps): void
    {
        $this->fillForm($steps);
    }

    public function form(Schema $schema): Schema
    {
        // "Confirm it's you" before a switch changes (ConfirmItsYou): shown until this browser gave the proof in 10 minutes.
        return $schema->statePath('data')->components([$this->inCallsRow(), $this->languagesRow(), $this->limitsRow(), ...array_map($this->rowOf(...), app(AiSteps::class)->ids()), ConfirmItsYou::field()]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save')->submit('save')->keyBindings(['mod+s'])])]),
        ]);
    }

    public function save(AiSteps $steps): void
    {
        abort_unless(self::canAccess(), 403);
        $state = $this->form->getState();
        ConfirmItsYou::confirm($state, $this->form);

        $rows = $were = [];
        app(SettingsRepository::class)->flush();
        foreach ($this->shown as $id => $before) {
            $before = self::typed($before); // the browser gives 2.0 back as 2
            // A field that cannot be used is not sent: it stays as it was.
            $now = self::typed(array_replace($before, array_intersect_key((array) ($state['asks'][$id] ?? []), array_flip(self::FIELDS))));
            // Only what was changed here, over the row as it is saved now: somebody else may have changed the rest since.
            $saved = self::saved($id, $steps);
            $row = array_replace($saved, array_diff_assoc($now, $before));
            // Saved as on with a number out of its range, it stands here as off. What stands here is saved, or a wider range
            // later would switch it on by itself.
            $isOffOnlyHere = ! $now['on'] && self::outOfRange($id, $steps) !== [];
            if ($row !== $saved || $isOffOnlyHere) {
                [$rows[$id], $were[$id]] = [$row, $isOffOnlyHere ? ['on' => true] + $saved : $saved];
            }
        }
        // One that is on already asks nothing while its model is off, and must not keep the others from being switched off.
        $shut = array_keys(array_filter($rows, fn (array $row, string $id): bool => $row['on'] && ! $were[$id]['on'] && self::needs($id, $steps) !== null, ARRAY_FILTER_USE_BOTH));
        if ($shut !== []) {
            foreach ($shut as $id) {
                $this->addError("data.asks.{$id}.on", 'It cannot be switched on: something is still missing.');
            }
            Notification::make()->title('Nothing saved')->body('Correct what is marked in red.')->danger()->send();

            return;
        }

        $by = (int) auth()->id();
        $calls = app(CallSwitch::class);
        $inCalls = (bool) ($state['in_calls'] ?? $this->inCalls);
        // Only when it was changed here, and somebody else has not done the same since.
        $switched = $inCalls !== $this->inCalls && $inCalls !== $calls->on();
        if ($switched) {
            $calls->set($inCalls, $by);
            app(AuditLog::class)->record('settings_changed', $by, null, 'AI in calls: '.self::IN_CALLS['name'].($inCalls ? ' off → on' : ' on → off'));
        }
        $languages = app(LanguageSwitch::class);
        $turned = [];
        foreach ($this->open as $kind => $before) {
            $isOpen = (bool) ($state['languages'][$kind] ?? $before);
            if ($isOpen !== $before && $isOpen !== $languages->isOpen($kind)) {
                $languages->set($kind, $isOpen);
                $turned[] = $kind;
                app(AuditLog::class)->record('settings_changed', $by, null, 'AI in calls: '.LanguageSwitch::KINDS[$kind].' for customers '.($isOpen ? 'closed → open' : 'open → closed'));
            }
        }
        foreach ($rows as $id => $row) {
            $steps->set($id, $row['on'], (int) round($row['seconds'] * 1000), (int) $row['asks'], (int) $row['cents'], $by, $row['fast'] ?? false);
            // A line for each kind, right after it is saved: all of them in one are longer than a line of the log can be.
            app(AuditLog::class)->record('settings_changed', $by, null, 'AI in calls: '.($steps->row($id)['name'] ?? $id).' '.self::change($were[$id], $row));
        }
        $this->fillForm($steps);
        Notification::make()->title($rows === [] && $turned === [] && ! $switched ? 'Nothing to save' : 'Saved')->success()->send();
    }

    private function inCallsRow(): Section
    {
        return Section::make(__(self::IN_CALLS['name']))->description(__(self::IN_CALLS['about']))->schema([
            Toggle::make('in_calls')->label(fn (Get $get): string => $get('in_calls') ? __('On') : __('Off'))->live()->helperText(__(self::IN_CALLS['help'])),
            Text::make(fn (CallSwitch $calls): string => self::changed($calls->row()))->visible(fn (CallSwitch $calls): bool => $calls->row()['at'] !== null),
        ]);
    }

    private function languagesRow(): Section
    {
        return Section::make(__(self::LANGUAGES['name']))->description(__(self::LANGUAGES['about']))->schema([
            ...array_map(static fn (string $kind, string $name): Toggle => Toggle::make("languages.{$kind}")->label(__($name)), array_keys(LanguageSwitch::KINDS), LanguageSwitch::KINDS),
            Text::make(__(self::LANGUAGES['mixed'])),
        ]);
    }

    private function limitsRow(): Section
    {
        return Section::make(__(self::LIMITS['name']))->schema([
            Text::make(__(self::LIMITS['reached'])),
            Text::make(fn (): string => __(self::LIMITS['cost'], ['call' => self::usd((int) config('madad.MA-04d.ticket_cents')), 'all' => self::money($this->shown), 'on' => self::money(array_filter($this->shown, fn (array $row): bool => $row['on']))])),
        ]);
    }

    /** @param  array<string, array{on: bool, seconds: float|null, asks: int|null, cents: int|null, fast?: bool}>  $rows */
    private static function money(array $rows): string
    {
        return self::usd(array_sum(array_column($rows, 'cents')));
    }

    private static function usd(int $cents): string
    {
        return 'US$'.number_format($cents / 100, 2);
    }

    private function rowOf(string $id): Section
    {
        $row = (array) app(AiSteps::class)->row($id);
        if ($row['models'] === []) {
            return Section::make((string) $row['name'])->description(self::ABOUT[$id] ?? null)->schema([Text::make((string) self::needs($id, app(AiSteps::class)))]);
        }

        return Section::make((string) $row['name'])->description(self::ABOUT[$id] ?? null)->columns(['default' => 1, 'sm' => 3])->schema([
            Toggle::make("asks.{$id}.on")->label(fn (Get $get): string => $get("asks.{$id}.on") ? 'On' : 'Off')->live()->columnSpanFull()
                // Off and with something missing: it cannot be switched on. One that is on can always be switched off.
                ->disabled(fn (AiSteps $steps): bool => ! ($this->shown[$id]['on'] ?? false) && self::needs($id, $steps) !== null)
                ->helperText(fn (AiSteps $steps): string => self::needs($id, $steps) ?? self::asks($id, $steps->openModels($row['models']))),
            Text::make(fn (AiSteps $steps): string => __(self::LIMITS['range'], ['fields' => implode(', ', self::outOfRange($id, $steps))]))
                ->visible(fn (AiSteps $steps): bool => self::outOfRange($id, $steps) !== [])->columnSpanFull(),
            Text::make(fn (AiSteps $steps): string => __(self::USUAL, self::usual($id, $steps)))
                ->visible(fn (AiSteps $steps): bool => self::isUnusual($id, $steps))->columnSpanFull(),
            TextInput::make("asks.{$id}.seconds")->label(self::labels($id)['timeout_ms'])
                ->suffix('seconds')->numeric()->step(0.1)->required()->minValue(AiSteps::MIN_MS / 1000)->maxValue(AiSteps::longest($id) / 1000),
            TextInput::make("asks.{$id}.asks")->label(self::labels($id)['most_asks'])->integer()->required()->minValue(1)->maxValue(AiSteps::MAX_ASKS),
            TextInput::make("asks.{$id}.cents")->label(self::labels($id)['most_cents'])->suffix('US cents')->integer()->required()->minValue(1)->maxValue(AiSteps::MAX_CENTS),
            ...(in_array($id, AiSteps::FAST, true) ? [Toggle::make("asks.{$id}.fast")->label(self::FAST['name'])->helperText(self::FAST['help'])->columnSpanFull()] : []),
            Text::make(fn (AiSteps $steps): string => self::changed($steps->row($id) ?? []))
                ->visible(fn (AiSteps $steps): bool => ($steps->row($id)['at'] ?? null) !== null)->columnSpanFull(),
        ]);
    }

    /** @return array{timeout_ms: string, most_asks: string, most_cents: string} */
    private static function labels(string $id): array
    {
        return [
            'timeout_ms' => in_array($id, AiSteps::FIRST_WORDS, true) ? 'Time to the first words' : 'Time limit',
            'most_asks' => 'Most questions in one call',
            'most_cents' => 'Most money in one call',
        ];
    }

    /**
     * The limits of a kind saved as on that cannot be used, by their names on the page: with one of them calls get nothing of it.
     *
     * @return list<string>
     */
    private static function outOfRange(string $id, AiSteps $steps): array
    {
        return ($steps->row($id)['on'] ?? false) ? array_values(array_intersect_key(self::labels($id), array_flip($steps->missing($id)))) : [];
    }

    /** Whether a number is saved for this kind that calls can use and that is not the usual one. */
    private static function isUnusual(string $id, AiSteps $steps): bool
    {
        $row = (array) $steps->row($id);

        return array_any($steps->usual($id), static fn (?int $usual, string $limit): bool => $row[$limit] !== null && $row[$limit] !== $usual);
    }

    /** @return array{seconds: string, asks: string, cents: string} the usual numbers as the fields of the page have them */
    private static function usual(string $id, AiSteps $steps): array
    {
        $usual = $steps->usual($id);

        return ['seconds' => (string) ($usual['timeout_ms'] / 1000), 'asks' => (string) $usual['most_asks'], 'cents' => (string) $usual['most_cents']];
    }

    /**
     * Which models a kind asks: those that are open, never the others of its list.
     *
     * @param  list<string>  $open
     */
    private static function asks(string $id, array $open): string
    {
        return $id === 'keep_warm' ? 'Keeps the file ready at '.implode(', ', $open).', each only while a kind that asks it is on.' : 'Asks '.implode(', then ', $open).'.';
    }

    /**
     * What a row was and what it is now, for the log: "on → off, 1.2 s, 1000 → 800 questions, 15 cents".
     *
     * @param  array{on: bool, seconds: float|null, asks: int|null, cents: int|null, fast?: bool}  $was
     * @param  array{on: bool, seconds: float|null, asks: int|null, cents: int|null, fast?: bool}  $is
     */
    private static function change(array $was, array $is): string
    {
        $said = static fn (array $row): array => ['on' => $row['on'] ? 'on' : 'off', 'seconds' => $row['seconds'] ?? 'none', 'asks' => $row['asks'] ?? 'none', 'cents' => $row['cents'] ?? 'none'];
        $fast = [$was['fast'] ?? false, $is['fast'] ?? false];
        [$was, $is] = [$said($was), $said($is)];
        $parts = [];
        foreach (['on' => '', 'seconds' => ' s', 'asks' => ' questions', 'cents' => ' cents'] as $field => $unit) {
            $parts[] = ($was[$field] === $is[$field] ? '' : "{$was[$field]} → ").$is[$field].$unit;
        }
        if ($fast[0] || $fast[1]) {
            $parts[] = 'fast mode '.($fast[0] === $fast[1] ? 'on' : ($fast[1] ? 'off → on' : 'on → off'));
        }

        return implode(', ', $parts);
    }

    /** What must be done elsewhere before [$id] can be switched on; null when nothing. */
    private static function needs(string $id, AiSteps $steps): ?string
    {
        $missing = $steps->missing($id);

        return match (true) {
            in_array('known', $missing, true) => 'It is not built yet.',
            in_array('model', $missing, true) => 'First switch on '.implode(' or ', $steps->row($id)['models'] ?? []).' under Engines for calls.',
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{on: bool, seconds: float|null, asks: int|null, cents: int|null, fast?: bool}
     */
    private static function typed(array $row): array
    {
        $number = static fn (string $name): ?float => is_numeric($row[$name] ?? null) ? (float) $row[$name] : null;

        return [
            'on' => (bool) ($row['on'] ?? false),
            'seconds' => $number('seconds'),
            'asks' => $number('asks') === null ? null : (int) $number('asks'),
            'cents' => $number('cents') === null ? null : (int) $number('cents'),
            ...(array_key_exists('fast', $row) ? ['fast' => (bool) $row['fast']] : []),
        ];
    }

    /** @param  array<string, mixed>  $row */
    private static function changed(array $row): string
    {
        $at = Carbon::parse((string) ($row['at'] ?? 'now'))->setTimezone(app(SettingsRepository::class)->consoleTimezone());

        return __('Changed by :name on :date', ['name' => User::query()->whereKey($row['by'] ?? 0)->value('name') ?? __('somebody who is gone'), 'date' => $at->format('j M Y, g:i A')]);
    }

    /**
     * The row [$id] as it is saved now, with the usual numbers where it has none. With one out of its range it is off, as for calls.
     *
     * @return array{on: bool, seconds: float|null, asks: int|null, cents: int|null, fast?: bool}
     */
    private static function saved(string $id, AiSteps $steps): array
    {
        $row = (array) $steps->row($id);
        $usual = $steps->usual($id);
        $ms = $row['timeout_ms'] ?? $usual['timeout_ms'];

        return self::typed(['on' => $row['on'] && self::outOfRange($id, $steps) === [], 'seconds' => $ms === null ? null : $ms / 1000, 'asks' => $row['most_asks'] ?? $usual['most_asks'], 'cents' => $row['most_cents'] ?? $usual['most_cents'],
            ...(in_array($id, AiSteps::FAST, true) ? ['fast' => $row['fast']] : [])]);
    }

    private function fillForm(AiSteps $steps): void
    {
        $this->shown = [];
        foreach ($steps->ids() as $id) {
            if (($steps->row($id)['models'] ?? []) !== []) {
                $this->shown[$id] = self::saved($id, $steps);
            }
        }
        $this->inCalls = app(CallSwitch::class)->on();
        $languages = app(LanguageSwitch::class);
        $this->open = array_map($languages->isOpen(...), array_combine(array_keys(LanguageSwitch::KINDS), array_keys(LanguageSwitch::KINDS)));
        $this->form->fill(['in_calls' => $this->inCalls, 'languages' => $this->open, 'asks' => $this->shown]);
    }
}
