<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\SttProviderKey;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Stt\Data\FinalJobRequest;
use App\Stt\Drivers\AssemblyAiDriver;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use Throwable;

/**
 * AssemblyAI for the single lines of a double-check (App\Services\DoubleCheck). Off: `echoledger.double_check.assemblyai` opens it,
 * and only with its European servers. It does not answer at once: a clip is sent, and another job asks for the answer. Its copy is on
 * the list of deletions from before AssemblyAI is asked to begin, so it goes a few minutes later whatever becomes of the check or the
 * recording. When the answer to that start gets lost, AssemblyAI's callback names the job, and until then the admin's Overview shows it.
 */
final class AssemblyAiClips
{
    /** An answer is asked for so long and no longer: then the copy may be deleted, and what comes for it are not the words of the call. */
    public const ANSWER_SECONDS = ProviderCopyEraser::FIRST_RETRY_MINUTES * 60 - 30;

    public function __construct(
        private readonly AssemblyAiDriver $driver,
        private readonly SettingsRepository $settings,
        private readonly LanguageRouter $router,
        private readonly ProviderCopyEraser $copies,
        private readonly SttManager $stt,
    ) {}

    public function isOn(): bool
    {
        return config('echoledger.double_check.assemblyai') === true && AssemblyAiDriver::region($this->settings) === AssemblyAiDriver::EUROPE
            && $this->router->configured(SttProviderKey::AssemblyAi);
    }

    /** Sends one line of [$transcript]; returns the number of its job. */
    public function send(Transcript $transcript, string $clip): string
    {
        $mark = (string) Str::ulid(); // says nothing about the person or the recording
        try {
            $job = (string) $this->driver->submitFinal(new FinalJobRequest(
                transcript: $transcript, session: $transcript->captureSession, primary: (new Recording)->forceFill(['channels' => 1]), primaryPath: $clip,
                channel1Path: null, channel2Path: null, channel1Mime: null, channel2Mime: null, keyterms: [], language: $transcript->language,
                webhookUrl: $this->stt->webhookUrl(SttProviderKey::AssemblyAi, $mark), clip: $mark,
            ))->jobId;
        } catch (Throwable $e) {
            self::neverBegan($e) ? $this->copies->neverCame(SttProviderKey::AssemblyAi, $mark) : null;
            throw $e;
        }
        $this->copies->arrived(SttProviderKey::AssemblyAi, $mark, $job);

        return $job;
    }

    /**
     * Whether AssemblyAI surely has no job after [$e]: it refused, or there was no connection (curl: no address, nobody there, no
     * TLS). After anything else, a time limit or a failure of its server, it may have taken the line and only its answer was lost.
     */
    private static function neverBegan(Throwable $e): bool
    {
        return $e instanceof RequestException ? $e->response->clientError() : $e instanceof ConnectionException
            && (EngineLimits::neverConnected($e) || preg_match('/\bcURL error (6|7|35|60)\b/', $e->getMessage()) === 1);
    }

    /** What it heard; null while it still listens. */
    public function answer(string $job): ?string
    {
        $heard = $this->driver->fetchResult((new Transcript)->forceFill(['provider' => SttProviderKey::AssemblyAi->value, 'provider_job_id' => $job]));

        return $heard === null ? null : trim($heard->text);
    }
}
