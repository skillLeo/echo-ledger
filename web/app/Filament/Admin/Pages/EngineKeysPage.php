<?php

declare(strict_types=1);

namespace App\Filament\Admin\Pages;

use App\Filament\Support\ConfirmItsYou;
use App\Filament\Support\Notice as Notification;
use App\Models\User;
use App\Services\AuditLog;
use App\Services\Madad\EngineKeyCheck;
use App\Services\Madad\EngineKeys;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * Admin panel → Keys for calls: the companies' keys calls are heard and checked with (EngineKeys), apart from the
 * transcripts' keys on API Credentials. Write-only like those: a key is never sent back to the browser.
 *
 * @property-read Schema $form
 */
class EngineKeysPage extends Page
{
    private const COMPANIES = [
        'soniox' => 'Soniox', 'groq' => 'Groq', 'elevenlabs' => 'ElevenLabs', 'assemblyai' => 'AssemblyAI', 'gemini' => 'Google Gemini',
        'azure_mai' => 'Microsoft (Azure Speech)', 'openai' => 'OpenAI', 'echonova' => 'EchoNova (Sada)', 'munsit' => 'Munsit',
        'anthropic' => 'Anthropic (Claude)',
    ];

    private const PLACES = [
        'global' => 'Standard', 'us' => 'United States', 'eu' => 'Europe', 'jp' => 'Japan', 'in' => 'India', 'sg' => 'Singapore',
        'ae' => 'United Arab Emirates', 'sa' => 'Saudi Arabia',
        'southeastasia' => 'Southeast Asia', 'centralindia' => 'Central India', 'centralus' => 'Central US', 'eastus' => 'East US',
        'northeurope' => 'North Europe', 'swedencentral' => 'Sweden Central', 'westeurope' => 'West Europe', 'westus' => 'West US', 'westus2' => 'West US 2',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPhone;

    protected static string|BackedEnum|null $activeNavigationIcon = Heroicon::Phone;

    protected static string|UnitEnum|null $navigationGroup = 'System';

    protected static ?int $navigationSort = 2;

    protected static ?string $title = 'Keys for calls';

    protected static ?string $slug = 'keys-for-calls';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, string> what the last test of a company's key said, until the page is left */
    public array $tested = [];

    public static function canAccess(): bool
    {
        $user = auth()->user();

        return config('madad.open') === true && $user instanceof User && $user->is_super_admin;
    }

    /** What holds for every box; or, while the list of closed companies cannot be trusted, that nobody gets a key. */
    public function getSubheading(): string
    {
        $unknown = app(EngineKeys::class)->unknownNames();
        if ($unknown === []) {
            return 'Each company needs a key of its own for calls, from another project or account than the keys in API Credentials.'
                .(self::anyInUse() ? '' : ' Not used yet: no company may get anything of a call for now.');
        }

        return 'No key is used now: the list of companies that may not be used names "'.implode('", "', $unknown).'", and no company here has that name. Correct it in config/madad.php.';
    }

    public function mount(EngineKeys $keys): void
    {
        $this->fillForm($keys);
    }

    public function form(Schema $schema): Schema
    {
        $sections = [];
        foreach (self::COMPANIES as $company => $name) {
            $fields = [TextInput::make("{$company}__api_key")->label('Key')
                ->password()->revealable()->autocomplete('new-password')->extraInputAttributes(['data-1p-ignore' => 'true', 'data-lpignore' => 'true'])
                ->maxLength(4096)
                ->helperText(fn (EngineKeys $keys): string => $keys->describe($company).(isset($this->tested[$company]) ? ' · '.$this->tested[$company] : ''))
                ->hintActions([$this->test($company), $this->takeAway($company, $name)])];
            if (EngineKeys::places($company) !== []) {
                $fields[] = Select::make("{$company}__region")->label('Region')->placeholder('Choose')
                    ->options(array_intersect_key(self::PLACES, array_flip(EngineKeys::places($company))));
            }
            $sections[] = Section::make($name)->description(fn (EngineKeys $keys): ?string => self::about($company, $keys))->columns(2)->schema($fields);
        }

        // "Confirm it's you" before keys change (ConfirmItsYou): shown until this browser gave the proof in 10 minutes.
        return $schema->statePath('data')->components([...$sections, ConfirmItsYou::field()]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])->id('form')->livewireSubmitHandler('save')
                ->footer([Actions::make([Action::make('save')->label('Save keys')->submit('save')->keyBindings(['mod+s'])])]),
        ]);
    }

    public function save(EngineKeys $keys): void
    {
        abort_unless(self::canAccess(), 403);
        try {
            $state = $this->form->getState();
            ConfirmItsYou::confirm($state, $this->form);
        } catch (ValidationException $e) {
            $this->nothingSaved();
            throw $e;
        }

        $typed = [];
        $places = [];
        foreach (array_keys(self::COMPANIES) as $company) {
            $key = trim((string) ($state["{$company}__api_key"] ?? ''));
            if ($key !== '') {
                $typed[$company] = $key;
            }
            $place = (string) ($state["{$company}__region"] ?? '');
            if ($place !== '' && $place !== $keys->place($company)) {
                $places[$company] = $place;
            }
        }
        if (($errors = self::faults($typed, $places, $keys)) !== []) {
            foreach ($errors as $field => $message) {
                $this->addError("data.{$field}", $message);
            }
            $this->nothingSaved();

            return;
        }

        $by = (int) auth()->id();
        foreach ($typed as $company => $key) {
            $keys->saveKey($company, $key, $by);
        }
        foreach ($places as $company => $place) {
            $keys->savePlace($company, $place, $by);
        }
        $changed = array_keys($typed + $places);
        $this->tested = array_diff_key($this->tested, array_flip($changed));
        $this->fillForm($keys);
        if ($changed !== []) {
            app(AuditLog::class)->record('settings_changed', $by, null, 'Keys for calls saved: '.implode(', ', array_map(fn (string $c): string => self::COMPANIES[$c], $changed)));
        }
        Notification::make()->title(match (count($changed)) {
            0 => 'Nothing to save',
            1 => 'Saved for '.self::COMPANIES[$changed[0]],
            default => 'Saved for '.count($changed).' companies',
        })->success()->send();
    }

    /** A refused save sends the page back to the browser too, and no typed key goes with it. */
    private function nothingSaved(): void
    {
        foreach (array_keys(self::COMPANIES) as $company) {
            $this->data["{$company}__api_key"] = null;
        }
        Notification::make()->title('Nothing saved')->body('Correct what is marked in red, then paste the keys again.')->danger()->send();
    }

    /**
     * What is wrong, by box. One fault, and nothing is saved: a password a browser filled in must not become a key.
     *
     * @param  array<string, string>  $typed  company => key
     * @param  array<string, string>  $places  company => a place other than the saved one
     * @return array<string, string>
     */
    private static function faults(array $typed, array $places, EngineKeys $keys): array
    {
        $errors = [];
        $password = auth()->user()?->getAuthPassword();
        foreach ($typed as $company => $key) {
            $field = "{$company}__api_key";
            $error = match (true) {
                is_string($password) && $password !== '' && Hash::check($key, $password) => 'This is your sign-in password, probably filled in by the browser. Paste the key from the company instead.',
                count(array_keys($typed, $key, true)) > 1 => 'Two boxes got the same text, probably a password the browser filled in. Paste each key again.',
                mb_strlen($key) < ApiCredentials::MIN_API_KEY_LENGTH => 'Too short to be a key. Copy the whole key from the company.',
                preg_match('/^[\x21-\x7E]+$/', $key) !== 1 => 'A key has no spaces and only plain letters, digits and signs. Copy it again.',
                $keys->isTranscriptsKey($company, $key) => 'This is the key of '.self::theirs($company).'. Use one from a project or account of its own.',
                default => null,
            };
            if ($error !== null) {
                $errors[$field] = $error;
            } elseif (EngineKeys::places($company) !== [] && ! isset($places[$company]) && $keys->place($company) === null) {
                $errors["{$company}__region"] = 'Choose the region this key was made for.';
            }
        }
        foreach (array_keys($places) as $company) {
            if (! isset($typed[$company]) && $keys->key($company) === null) {
                $errors["{$company}__api_key"] ??= 'Paste the key too.';
            }
        }

        return $errors;
    }

    /** One small request to the company with the saved key: at most EngineKeyCheck::PER_HOUR an hour, whoever asks. */
    private function test(string $company): Action
    {
        return Action::make("test_{$company}")->label('Test')->icon(Heroicon::OutlinedSignal)
            ->visible(fn (EngineKeys $keys): bool => $keys->key($company) !== null)
            ->action(function (EngineKeyCheck $check) use ($company): void {
                abort_unless(self::canAccess(), 403);
                ['state' => $state, 'text' => $text] = $check->check($company);
                $this->tested[$company] = $text;
                Notification::make()->title(self::COMPANIES[$company])->body($text)
                    ->status(['works' => 'success', 'limited' => 'warning', 'no' => 'danger'][$state])->send();
            });
    }

    private function takeAway(string $company, string $name): Action
    {
        return Action::make("take_away_{$company}")->label('Take away')->icon(Heroicon::OutlinedTrash)->color('danger')
            ->visible(fn (EngineKeys $keys): bool => $keys->key($company) !== null)
            ->requiresConfirmation()
            ->modalHeading("Take away the key of {$name}")
            ->modalDescription(fn (): string => ConfirmItsYou::withLine('Calls then go on without this company. Captions, recordings and transcripts do not change.'))
            ->modalSubmitActionLabel('Take away')
            ->beforeFormFilled(fn () => ConfirmItsYou::sendCode())
            ->schema([ConfirmItsYou::field()])
            ->action(function (array $data, Schema $schema, EngineKeys $keys) use ($company, $name): void {
                abort_unless(self::canAccess(), 403);
                ConfirmItsYou::confirm($data, $schema);
                $keys->takeAway($company);
                unset($this->tested[$company]);
                $this->data["{$company}__region"] = null;
                app(AuditLog::class)->record('settings_changed', (int) auth()->id(), null, "Key for calls taken away: {$name}");
                Notification::make()->title("The key of {$name} is gone")->success()->send();
            });
    }

    /** Why this company's key is not used, when others are; the page's top says what holds for all. */
    private static function about(string $company, EngineKeys $keys): ?string
    {
        $key = $keys->key($company);

        return match (true) {
            $key !== null && $keys->isTranscriptsKey($company, $key) => 'Not used: '.self::theirs($company).' got this same key later.',
            ! $keys->mayBeUsed($company) && self::anyInUse() => 'Not used yet: this company may not get anything of a call for now.',
            default => null,
        };
    }

    private static function anyInUse(): bool
    {
        return array_filter(array_keys(self::COMPANIES), app(EngineKeys::class)->mayBeUsed(...)) !== [];
    }

    /** Whose key at [$company] is not for calls. */
    private static function theirs(string $company): string
    {
        return match ($company) {
            'anthropic' => 'the Call Assistant and AI notes',
            'openai' => 'the Call Assistant',
            default => 'the transcripts',
        };
    }

    /** The keys stay empty (write-only); the places are no secret and show as saved. */
    private function fillForm(EngineKeys $keys): void
    {
        $this->form->fill();
        foreach (array_keys(self::COMPANIES) as $company) {
            if (EngineKeys::places($company) !== []) {
                $this->data["{$company}__region"] = $keys->place($company);
            }
        }
    }
}
