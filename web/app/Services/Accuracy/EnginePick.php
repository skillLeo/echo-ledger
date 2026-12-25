<?php

declare(strict_types=1);

namespace App\Services\Accuracy;

use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Models\Transcript;
use App\Services\SettingsRepository;

/**
 * One choice in "Compare engines": an engine, and optionally the exact model it runs (Scribe v2 or v3,
 * MAI-Transcribe 2 or 2.5), so the Accuracy Lab scores each model of an engine apart. Without a model the engine runs
 * the model set on Settings, and is the same choice as that model by its name (named). Written `engine` or `engine:model`;
 * only the models listed here are ever sent to an engine.
 * The run keeps its choice in `meta.model_choice`. A recording keeps one run of each version of an engine (EngineRuns): a
 * new run replaces the earlier one of the same version.
 */
final readonly class EnginePick
{
    /**
     * Engine => model sent to it => label. An engine is listed only once its driver sends the chosen model (Soniox v5 and
     * v6 follow with its driver's change).
     *
     * @var array<string, array<string, string>>
     */
    public const MODELS = [
        'elevenlabs' => ['scribe_v2' => 'Scribe v2', 'scribe_v3' => 'Scribe v3'],
        'azure_mai' => ['MAI-Transcribe-2' => 'MAI-Transcribe-2', 'MAI-Transcribe-2.5' => 'MAI-Transcribe-2.5'],
    ];

    /** @var array<string, string> model => what stands beside its name where it is chosen */
    private const NOTES = ['MAI-Transcribe-2.5' => 'preview: only with test recordings'];

    /** @var array<string, array{string, string}> engine => the setting of the model new recordings run, and its default */
    private const SETTINGS = [
        'elevenlabs' => ['elevenlabs.model_id', 'scribe_v2'],
        'azure_mai' => ['azure.model', 'MAI-Transcribe-2'],
    ];

    /** @var array<string, string> what Settings offers besides the models above => label */
    private const ONLY_ON_SETTINGS = ['scribe_v2_medical' => 'Scribe v2 Medical', 'standard' => 'the standard model'];

    public function __construct(public SttProviderKey $engine, public ?string $model = null) {}

    /** `groq` or `elevenlabs:scribe_v3`; null for an engine or a model that is not known. */
    public static function parse(string $value): ?self
    {
        [$engine, $model] = array_pad(explode(':', trim($value), 2), 2, null);
        $key = SttProviderKey::tryFrom((string) $engine);
        if ($key === null || ($model !== null && ! isset(self::MODELS[$key->value][$model]))) {
            return null;
        }

        return new self($key, $model);
    }

    /** This choice with the name of its model: without one it is the model set on Settings, when that is one listed here. */
    public function named(SettingsRepository $settings): self
    {
        if ($this->model !== null || ! isset(self::SETTINGS[$this->engine->value])) {
            return $this;
        }
        [$setting, $default] = self::SETTINGS[$this->engine->value];

        return self::of($this->engine, (string) $settings->get($setting, $default));
    }

    /** What a run's stored choice ([$choice], '' for none) is, read back. */
    public static function of(SttProviderKey|string $engine, ?string $choice): self
    {
        $key = $engine instanceof SttProviderKey ? $engine : SttProviderKey::from($engine);

        return new self($key, $choice !== null && isset(self::MODELS[$key->value][$choice]) ? $choice : null);
    }

    /**
     * What a comparison run was started with (`meta.model_choice`), not yet checked against its engine. Only a comparison
     * run has one: a run used as the recording's transcript is transcribed again with the model set on Settings.
     */
    public static function choiceOf(Transcript $run): ?string
    {
        if ($run->kind !== TranscriptKind::Trial) {
            return null;
        }
        $choice = ($run->meta ?? [])['model_choice'] ?? null;

        return is_string($choice) && $choice !== '' ? $choice : null;
    }

    /**
     * The model a run of [$engine] was started with in Compare engines, when it is one of that engine's own; null runs the
     * model set on Settings.
     */
    public static function chosenModel(SttProviderKey $engine, ?string $choice): ?string
    {
        return $choice !== null && isset(self::MODELS[$engine->value][$choice]) ? $choice : null;
    }

    /**
     * Why this pick may not put its engine first in a language's list; null when it may. An engine on a list runs the model
     * set on Settings, so the score of another model says nothing about what new recordings would get.
     */
    public function notWhatRuns(SettingsRepository $settings): ?string
    {
        if ($this->model === null) {
            return null;
        }
        [$setting, $default] = self::SETTINGS[$this->engine->value];
        $set = (string) $settings->get($setting, $default);

        return $set === $this->model ? null : sprintf('New recordings run %s, the %s model on Settings, not %s.',
            self::MODELS[$this->engine->value][$set] ?? self::ONLY_ON_SETTINGS[$set] ?? $set, $this->engine->getLabel(), $this->modelLabel());
    }

    /** @return array<string, string> every pick of [$engine] => label: the engine as set, then each of its models */
    public static function optionsFor(SttProviderKey $engine): array
    {
        $options = [$engine->value => $engine->getLabel()];
        foreach (self::MODELS[$engine->value] ?? [] as $model => $label) {
            $note = isset(self::NOTES[$model]) ? ' ('.self::NOTES[$model].')' : '';
            $options[$engine->value.':'.$model] = $engine->getLabel().' · '.$label.$note;
        }

        return $options;
    }

    public function key(): string
    {
        return $this->model === null ? $this->engine->value : $this->engine->value.':'.$this->model;
    }

    public function label(): string
    {
        return $this->model === null ? $this->engine->getLabel() : $this->engine->getLabel().' · '.self::MODELS[$this->engine->value][$this->model];
    }

    public function modelLabel(): ?string
    {
        return $this->model === null ? null : self::MODELS[$this->engine->value][$this->model];
    }
}
