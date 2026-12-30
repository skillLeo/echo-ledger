<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\SttProviderKey;
use App\Models\Recording;
use App\Models\Transcript;
use App\Services\ProviderCopyEraser;
use App\Services\SettingsRepository;
use App\Services\Usage\UsageLedger;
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
 * What a line costs is in the ledger before the next one goes.
 */
final class AssemblyAiClips
{
    /** An answer is asked for so long and no longer: then the copy may be deleted, and what comes for it are not the words of the call. */
    public const ANSWER_SECONDS = ProviderCopyEraser::FIRST_RETRY_MINUTES * 60 - 30;

    /** The most seconds for one request about a line: it carries a few seconds of sound, or a few words. */
    public const REQUEST_SECONDS = 10;

    /** The most seconds for sending a line: its sound, and the start. */
    public const SEND_SECONDS = 2 * self::REQUEST_SECONDS;

    public function __construct(
        private readonly AssemblyAiDriver $driver,
        private readonly SettingsRepository $settings,
        private readonly LanguageRouter $router,
        private readonly ProviderCopyEraser $copies,
        private readonly SttManager $stt,
        private readonly UsageLedger $ledger,
    ) {}

    public function isOn(): bool
    {
        return config('echoledger.double_check.assemblyai') === true && AssemblyAiDriver::region($this->settings) === AssemblyAiDriver::EUROPE
            && $this->router->configured(SttProviderKey::AssemblyAi);
    }

    /**
     * Sends one line of [$transcript], [$ms] long, whose cost is the row [$row] of its check (UsageLedger::recordCheck), in no more than
     * [$seconds]; returns the number of its job. With less than SEND_SECONDS its start may be cut short, and is paid without an answer.
     */
    public function send(Transcript $transcript, string $clip, int $ms, string $row, float $seconds): string
    {
        $mark = (string) Str::ulid(); // says nothing about the person or the recording
        $mayHaveIt = false;
        try {
            $job = (string) $this->driver->within($seconds, self::REQUEST_SECONDS)->submitFinal(new FinalJobRequest(
                transcript: $transcript, session: $transcript->captureSession, primary: (new Recording)->forceFill(['channels' => 1]), primaryPath: $clip,
                channel1Path: null, channel2Path: null, channel1Mime: null, channel2Mime: null, keyterms: [], language: $transcript->language,
                webhookUrl: $this->stt->webhookUrl(SttProviderKey::AssemblyAi, $mark), clip: $mark,
                begins: function () use ($mark, &$mayHaveIt): void {
                    $this->copies->expect(SttProviderKey::AssemblyAi, $mark);
                    $mayHaveIt = true;
                },
            ))->jobId;
            $this->copies->arrived(SttProviderKey::AssemblyAi, $mark, $job);
        } catch (Throwable $e) {
            if (self::neverBegan($e)) {
                $this->copies->neverCame(SttProviderKey::AssemblyAi, $mark);
                $mayHaveIt = false;
            }
            throw $e;
        } finally {
            // Also when only the answer got lost: a line that it took is one that we pay for.
            $mayHaveIt ? $this->ledger->recordCheck($transcript, SttProviderKey::AssemblyAi, $ms, $row) : null;
        }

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

    /** What it heard; null while it still listens, or when its answer came without the words. Asks for no more than [$seconds]. */
    public function answer(string $job, float $seconds): ?string
    {
        $heard = $this->driver->within($seconds, self::REQUEST_SECONDS)
            ->fetchResult((new Transcript)->forceFill(['provider' => SttProviderKey::AssemblyAi->value, 'provider_job_id' => $job]));

        return $heard === null ? null : trim($heard->text);
    }
}
