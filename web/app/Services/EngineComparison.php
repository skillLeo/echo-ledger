<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\RecordingRole;
use App\Enums\SessionStatus;
use App\Enums\SttProviderKey;
use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Http\Resources\TranscriptResource;
use App\Jobs\TranscribeFinalJob;
use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\Accuracy\EnginePick;
use App\Services\Usage\UsageLedger;
use App\Stt\Data\NormalizedTranscript;
use App\Stt\LanguageChoice;
use App\Stt\LanguageRouter;
use App\Stt\ScriptCheck;
use App\Stt\SttManager;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Compare engines (console, since v1.1.2): the same recording runs through up to three engines for one language, each
 * kept as a `trial` transcript (never the recording's transcript, never searched or shared). The result lists each
 * run with its text and cost; the winner becomes the first engine for that language, and can also become the
 * recording's transcript (the old one is kept as the second version). A pick may name the exact model of an engine
 * (EnginePick, kept in the run's `meta.model_choice`), and makes its engine the first one only when that is the model new
 * recordings run. Microsoft may be compared on Arabic and Urdu, where it never routes a recording (COMPARE_ONLY).
 */
final class EngineComparison
{
    public const MAX_ENGINES = 3;

    /**
     * Languages an engine may be tried on here only: never on a route, never for Re-transcribe (LanguageRouter's
     * FINAL_SUPPORT stays as it is). Microsoft's MAI-Transcribe hears Arabic and Urdu, but it is not proven on our sound.
     *
     * @var array<string, list<string>>
     */
    public const COMPARE_ONLY = ['azure_mai' => ['ar', 'ur']];

    public function __construct(
        private readonly LanguageRouter $router,
        private readonly ProviderCopyEraser $eraser,
        private readonly SettingsRepository $settings,
        private readonly SttManager $stt,
        private readonly UsageLedger $ledger,
    ) {}

    /**
     * Starts one run per engine; an earlier run of the same engine, of any model, is replaced. Two models of one engine
     * are refused: a recording keeps one run per engine.
     *
     * @param  list<SttProviderKey|EnginePick|null>  $engines
     * @return list<Transcript>
     */
    public function start(CaptureSession $session, array $engines, ?string $language): array
    {
        if ($session->recordings()->where('role', 'primary')->first()?->isReady() !== true) {
            throw new RuntimeException('The recording is not on the server any more, so it cannot be transcribed again.');
        }
        $language = LanguageChoice::normalize($language);
        $allowed = $this->choices($language, $session);
        $picks = [];
        foreach ($engines as $engine) {
            $pick = $engine instanceof SttProviderKey ? new EnginePick($engine) : $engine;
            if (! $pick instanceof EnginePick || ! in_array($pick->engine, $allowed, true)) {
                continue;
            }
            $other = $picks[$pick->engine->value] ?? $pick;
            if ($other->key() !== $pick->key()) {
                throw new RuntimeException(__('Pick one model of :engine: a recording keeps one run per engine.', ['engine' => $pick->engine->getLabel()]));
            }
            if (! $this->hears($pick, $session)) {
                throw new RuntimeException(__(':engine hears one side at a time: it needs this stereo recording as WAV or as one file per side.', ['engine' => $pick->modelLabel() ?? $pick->engine->getLabel()]));
            }
            $picks[$pick->engine->value] = $pick;
        }
        $engines = array_values($picks);
        if ($engines === []) {
            throw new RuntimeException(__('None of these engines can transcribe :language here. Add their keys on API Credentials.', ['language' => __(LanguageChoice::label($language))]));
        }
        $engines = array_slice($engines, 0, self::MAX_ENGINES);

        $runs = [];
        foreach ($engines as $pick) {
            $previous = $session->trials()->where('provider', $pick->engine->value)->first();
            if ($previous instanceof Transcript) {
                $this->discard($previous);
            }
            $run = $session->allTranscripts()->create([
                'kind' => TranscriptKind::Trial,
                'provider' => $pick->engine->value,
                'status' => TranscriptStatus::Pending,
                'language' => $language,
                // The model it runs, when one was picked; none runs the model set on Settings.
                'meta' => array_filter(['comparison' => true, 'model_choice' => $pick->model]),
            ]);
            TranscribeFinalJob::dispatch($run->id);
            $runs[] = $run;
        }

        return $runs;
    }

    /**
     * The engines that can be compared on [$language] for [$session]: those that can transcribe it here
     * (LanguageRouter::candidates), then those that may be tried on it here only (COMPARE_ONLY). Such an engine is
     * offered when it could take this recording in English, its own language: key, plan and audio files all fit.
     *
     * @return list<SttProviderKey>
     */
    public function choices(?string $language, ?CaptureSession $session = null): array
    {
        $choices = $this->router->candidates($language, $session);
        $code = LanguageChoice::normalize($language);
        foreach (self::COMPARE_ONLY as $engine => $languages) {
            $key = SttProviderKey::from($engine);
            if ($code !== null && in_array($code, $languages, true) && ! in_array($key, $choices, true) && in_array($key, $this->router->candidates('en', $session), true)) {
                $choices[] = $key;
            }
        }

        return $choices;
    }

    /**
     * What the dialog offers on [$language] for [$session]: each engine as set on Settings, then each of its models that can
     * hear this recording.
     *
     * @return array<string, string> EnginePick::key() => label
     */
    public function options(?string $language, CaptureSession $session): array
    {
        $options = [];
        foreach ($this->choices($language, $session) as $engine) {
            foreach (EnginePick::optionsFor($engine) as $key => $label) {
                $pick = EnginePick::parse($key);
                if ($pick !== null && $this->hears($pick, $session)) {
                    $options[$key] = $label;
                }
            }
        }

        return $options;
    }

    /**
     * MAI-Transcribe hears one side at a time, so by name it takes a stereo recording only with a ready file per side, or
     * as WAV, which its driver splits (AzureMaiDriver). `choices()` has checked the engine as set on Settings.
     */
    private function hears(EnginePick $pick, CaptureSession $session): bool
    {
        if ($pick->engine !== SttProviderKey::AzureMai || $pick->model === null) {
            return true;
        }
        $files = $session->recordings()->get()->keyBy(fn (Recording $r): string => $r->role->value);
        $primary = $files->get(RecordingRole::Primary->value);

        return $primary === null || $primary->channels < 2 || in_array($primary->mime, ['audio/wav', 'audio/x-wav'], true)
            || ($files->get(RecordingRole::Channel1->value)?->isReady() === true && $files->get(RecordingRole::Channel2->value)?->isReady() === true);
    }

    /**
     * The runs of a recording, side by side. `not_default` says why a run's engine cannot become the first one for its
     * language; null when it can.
     *
     * @return list<array{id: string, provider: string, label: string, model: string|null, status: string, error: string|null, detail: string|null, language: string, language_code: string|null, cost_usd: float|null, minutes: float|null, script_warning: string|null, not_default: string|null, text: string}>
     */
    public function results(CaptureSession $session): array
    {
        $runs = $session->trials()->orderBy('created_at')->get();
        $costs = UsageLedgerEntry::query()->whereIn('transcript_id', $runs->pluck('id'))
            ->selectRaw('transcript_id, SUM(cost_usd) as cost, SUM(billed_ms) as billed')->groupBy('transcript_id')->get()->keyBy('transcript_id');

        return $runs->map(function (Transcript $run) use ($costs): array {
            $row = $costs->get($run->id);
            $warning = $run->meta['script_warning'] ?? null;

            return [
                'id' => $run->id,
                'provider' => $run->provider,
                'label' => $run->providerKey()?->getLabel() ?? $run->provider,
                // The model picked for the run, else the one the engine said it ran.
                'model' => ($run->providerKey() !== null ? EnginePick::of($run->providerKey(), EnginePick::choiceOf($run))->modelLabel() : null) ?? TranscriptResource::model($run),
                'status' => $run->status->value,
                // Why it failed in plain words; the engine's own words only as `detail`, for the operator (D-131).
                'error' => $run->failureText(),
                'detail' => $run->status === TranscriptStatus::Failed ? $run->error : null,
                'language' => LanguageChoice::label($run->language),
                // Its code too: Arabic is set in Naskh, Urdu in Nastaliq with its taller lines.
                'language_code' => LanguageChoice::normalize($run->language),
                'cost_usd' => $row !== null ? round((float) $row->getAttribute('cost'), 4) : null,
                'minutes' => $row !== null ? round(((int) $row->getAttribute('billed')) / 60000, 1) : null,
                'script_warning' => is_string($warning) ? ScriptCheck::label($warning) : null,
                'not_default' => $this->whyNotDefault($run),
                'text' => (string) $run->text,
            ];
        })->values()->all();
    }

    /** The winner: first engine for its language from now on. */
    public function pick(Transcript $run): void
    {
        $this->assertRun($run);
        $why = $this->whyNotDefault($run);
        if ($why !== null) {
            throw new RuntimeException($why);
        }
        $this->router->prefer((string) $run->language, SttProviderKey::from($run->provider));
    }

    /** Why [$run]'s engine cannot become the first one for its language; null when it can. */
    private function whyNotDefault(Transcript $run): ?string
    {
        $engine = $run->providerKey();

        return match (true) {
            $engine === null => 'This server does not know the engine any more.',
            $run->language === null => 'Choose a language to compare engines for; Automatic has no engine list.',
            ! $this->router->supportsFinal($engine, $run->language) => $engine->getLabel().' can only be compared in '.LanguageChoice::label($run->language).', so it cannot be its first engine.',
            default => EnginePick::of($engine, EnginePick::choiceOf($run))->notWhatRuns($this->settings),
        };
    }

    /** The winner's text becomes the recording's transcript; the current one is kept as the second version. */
    public function useAsTranscript(Transcript $run): void
    {
        $this->assertRun($run);
        if ($run->status !== TranscriptStatus::Completed) {
            throw new RuntimeException('Only a finished run can become the transcript.');
        }
        $session = $run->captureSession;
        DB::transaction(function () use ($run, $session): void {
            // All of them as they are now, under their locks: a version the person chooses at this moment (Retranscriber::choose)
            // is the transcript to keep, not the second version to throw away.
            $now = $session->allTranscripts()->whereIn('kind', [TranscriptKind::Alternate->value, TranscriptKind::Final->value, TranscriptKind::Trial->value])->lockForUpdate()->get()
                ->each(fn (Transcript $one) => $one->setRelation('captureSession', $session));
            $this->assertRun($now->firstWhere('id', $run->id) ?? throw new RuntimeException('That is not a comparison run.'));
            $alternate = $now->firstWhere('kind', TranscriptKind::Alternate);
            if ($alternate instanceof Transcript) {
                $this->discard($alternate);
            }
            $final = $now->firstWhere('kind', TranscriptKind::Final);
            if ($final instanceof Transcript) {
                DB::table('transcripts')->where('id', $final->id)->update(['kind' => TranscriptKind::Alternate->value, 'updated_at' => now()]);
            }
            DB::table('transcripts')->where('id', $run->id)->update(['kind' => TranscriptKind::Final->value, 'updated_at' => now()]);
            $session->update(['status' => SessionStatus::Completed, 'final_provider' => $run->provider, 'language' => $run->language ?? $session->language]);
            $session->touch();
        }, attempts: 3); // Retranscriber::choose takes the same rows one after the other.
    }

    private function assertRun(Transcript $run): void
    {
        if ($run->kind !== TranscriptKind::Trial) {
            throw new RuntimeException('That is not a comparison run.');
        }
    }

    private function discard(Transcript $transcript): void
    {
        $provider = $transcript->providerKey();
        $sent = $transcript->provider_job_id !== null && $transcript->provider_job_id !== '' && $provider !== null;
        if ($sent && ! $transcript->status->isTerminal()) {
            $this->countUnfinished($transcript, $provider);
        }
        if ($sent && $transcript->provider_deleted_at === null) {
            $this->eraser->schedule($provider, $transcript->provider_job_id, $transcript->provider_transcript_id);
        }
        $transcript->delete();
    }

    /**
     * A run its engine still works on is paid for all the same, and its answer finds no transcript any more: its cost goes
     * into the ledger now, as its answer would have written it.
     */
    private function countUnfinished(Transcript $transcript, SttProviderKey $provider): void
    {
        $files = $transcript->captureSession->recordings()->get()->keyBy(fn (Recording $r): string => $r->role->value);
        $sides = $this->stt->driver($provider)->capabilities()->sendsChannelFiles($files->get(RecordingRole::Channel1->value), $files->get(RecordingRole::Channel2->value)) ? 2 : 1;
        // Soniox runs one job per side file; the others count the channels of the recording itself.
        $this->ledger->recordFinal($transcript, new NormalizedTranscript('', [], null, $provider === SttProviderKey::Soniox ? ['audio_channels' => $sides] : []));
    }
}
