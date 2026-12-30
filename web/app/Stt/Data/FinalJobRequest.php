<?php

declare(strict_types=1);

namespace App\Stt\Data;

use App\Models\CaptureSession;
use App\Models\Recording;
use App\Models\Transcript;
use App\Stt\Support\PaidAudio;
use Closure;

/** Everything a driver needs to transcribe a session. Paths point at decrypted private temp files. */
final readonly class FinalJobRequest
{
    /** @param list<string> $keyterms */
    public function __construct(
        public Transcript $transcript,
        public CaptureSession $session,
        public Recording $primary,
        public string $primaryPath,
        public ?string $channel1Path,
        public ?string $channel2Path,
        public ?string $channel1Mime,
        public ?string $channel2Mime,
        public array $keyterms,
        public ?string $language,
        public ?string $webhookUrl,
        /** What the engine answered so far, for a run that fails before its end. */
        public PaidAudio $paid = new PaidAudio,
        /** A single line of the recording (App\Stt\AssemblyAiClips), by a number of our own; null: the whole recording. */
        public ?string $clip = null,
        /** Called right before the company is asked to begin: from then on it may have the line, whatever becomes of its answer. */
        public ?Closure $begins = null,
    ) {}

    /** Whom the company's callback is about: the transcript, or the single line. */
    public function ref(): string
    {
        return $this->clip ?? $this->transcript->id;
    }

    public function isStereo(): bool
    {
        return $this->primary->channels >= 2;
    }

    public function hasChannelArtifacts(): bool
    {
        return $this->channel1Path !== null && $this->channel2Path !== null;
    }

    /**
     * Whether the engine is asked to tell the speakers apart on one channel (since 2.1): a recording of several people in
     * one room (REC-02, `in_person`), or an Improve whose Speakers was picked (RTX-01). A call's two channels already
     * tell its sides apart; a voice note is one speaker, and so is a single line of any recording.
     */
    public function separatesSpeakers(): bool
    {
        return $this->clip === null && ! $this->isStereo() && self::asksSpeakers($this->session, $this->transcript);
    }

    /**
     * The same question when the result comes back, without the request: a recording in one room, or an Improve whose
     * Speakers was picked. Whether the file has one channel is the engine's answer's to say.
     */
    public static function asksSpeakers(?CaptureSession $session, Transcript $transcript): bool
    {
        return $session?->recording_mode === CaptureSession::MODE_IN_PERSON || self::speakersOf($transcript) !== null;
    }

    /** Improve's Speakers on the run: 2, or 3 for "3 or more"; null for Auto. */
    public function speakers(): ?int
    {
        return self::speakersOf($this->transcript);
    }

    private static function speakersOf(Transcript $transcript): ?int
    {
        $speakers = ($transcript->meta ?? [])['speakers'] ?? null;

        return in_array($speakers, [2, 3], true) ? $speakers : null;
    }
}
