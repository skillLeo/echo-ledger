<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Enums\SttProviderKey;
use App\Enums\SttUseCase;
use App\Exceptions\ApiError;
use App\Services\SettingsRepository;
use App\Stt\Audio\AudioPrep;
use App\Stt\Contracts\ClipTranscriber;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Closure;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * A prep's voice note (V23-14): up to 3 minutes in any language, turned into words by the cheapest engine that can hear
 * a clip in its language (LanguageRouter, ClipTranscriber), in the request. The audio is never kept: its temporary copy
 * is deleted when the request ends, whatever happens, and the provider's copy as ClipTranscriber promises.
 */
class PrepVoice
{
    public function __construct(
        private readonly ?LanguageRouter $router = null,
        private readonly ?SttManager $stt = null,
        private readonly ?AudioPrep $audio = null,
        private readonly ?SettingsRepository $settings = null,
    ) {}

    /** The audio files a voice note may be, by their first bytes (anything else is refused before it is decoded). */
    public static function isAudio(string $bytes): bool
    {
        $head = substr($bytes, 0, 16);

        return substr($head, 4, 4) === 'ftyp'                           // m4a, mp4, 3gp (a phone's recorder)
            || str_starts_with($head, 'OggS')                             // ogg, opus
            || str_starts_with($head, "\x1A\x45\xDF\xA3")                 // webm, mka
            || (str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE')
            || str_starts_with($head, 'ID3') || str_starts_with($head, 'fLaC') || str_starts_with($head, '#!AMR')
            || (strlen($head) >= 2 && ord($head[0]) === 0xFF && (ord($head[1]) & 0xE0) === 0xE0); // an mp3 or AAC frame
    }

    /**
     * Whether a voice note can be heard on this server now: ffmpeg to decode it and an engine that hears a clip, with
     * its key (PrepLimits' `voice_words`, so the apps show a microphone only where it works).
     */
    public function available(): bool
    {
        return ($this->audio ?? app(AudioPrep::class))->ffmpeg() !== null && $this->engine() !== null;
    }

    /** The cheapest engine with a key that hears a clip in any language, or null when there is none (the preflight). */
    public function engine(): ?SttProviderKey
    {
        return $this->engines(null)[0] ?? null;
    }

    /**
     * The note's words, the language they are in, its length and the audio the engine billed. The audio is decoded
     * once, by ffmpeg reading local files only and at most a little past the longest note; [$reserve] runs after the
     * local checks and before the engine is asked (it takes the voice note from the limits, or throws).
     *
     * @param  (Closure(): void)|null  $reserve
     * @return array{text: string, language: string|null, duration_ms: int, billed_ms: int, engine: string}
     */
    public function transcribe(UploadedFile $audio, ?Closure $reserve = null, ?string $language = null): array
    {
        $source = (string) $audio->getRealPath();
        $head = (string) @file_get_contents($source, false, null, 0, 16);
        if (! self::isAudio($head)) {
            throw new ApiError(422, 'voice_type_not_supported', 'Send the voice note as audio.');
        }
        $path = tempnam(sys_get_temp_dir(), 'el-voice-');
        if ($path === false) {
            throw new ApiError(422, 'voice_unreadable', 'The voice note could not be read.');
        }
        $wav = $path.'.wav';
        try {
            copy($source, $path);
            $max = (int) config('assist_prep.voice_seconds', 180);
            $seconds = $this->decode($path, $wav, $max + 2);
            if ($seconds > $max + 1) {
                throw new ApiError(422, 'voice_too_long', 'The voice note is too long.', ['limit' => 'voice_seconds', 'value' => $max]);
            }
            if ($seconds <= 0.0) {
                throw new ApiError(422, 'voice_unreadable', 'The voice note could not be read.');
            }
            $reserve?->__invoke();
            try {
                $heard = $this->hear($wav, $seconds, $language);
            } catch (ApiError $e) {
                throw $e;
            } catch (Throwable) {
                throw new ApiError(422, 'voice_unreadable', 'The voice note could not be read.');
            }

            return ['text' => trim($heard['text']), 'language' => $heard['language'], 'duration_ms' => (int) round($seconds * 1000), 'billed_ms' => $heard['billed_ms'], 'engine' => $heard['engine']];
        } finally {
            @unlink($path);
            foreach (glob($path.'*') ?: [] as $leftover) {
                @unlink($leftover);
            }
        }
    }

    /**
     * Decodes the audio at [$path] into a 16 kHz mono WAV at [$wav], at most [$maxSeconds] of it, and returns its
     * length in seconds. ffmpeg reads local files only (`-protocol_whitelist file`: a playlist inside the upload can't
     * make it fetch anything). `503 voice_not_set_up` without ffmpeg, `422 voice_unreadable` when it can't decode.
     */
    protected function decode(string $path, string $wav, int $maxSeconds): float
    {
        $audio = $this->audio ?? app(AudioPrep::class);
        $binary = $audio->ffmpeg() ?? throw new ApiError(503, 'voice_not_set_up', 'Voice notes are not set up on the server yet.');
        $process = new Process([$binary, '-nostdin', '-hide_banner', '-loglevel', 'error', '-protocol_whitelist', 'file',
            '-i', $path, '-t', (string) $maxSeconds, '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'pcm_s16le', '-f', 'wav', '-y', $wav]);
        $process->setTimeout(60);
        try {
            $process->run();
        } catch (Throwable) {
            throw new ApiError(422, 'voice_unreadable', 'The voice note could not be read.');
        }
        if ($process->getExitCode() !== 0 || ! is_file($wav)) {
            throw new ApiError(422, 'voice_unreadable', 'The voice note could not be read.');
        }

        return AudioPrep::wavSeconds($wav);
    }

    /**
     * The words of the decoded note at [$wav], from the cheapest engine that hears a clip in [$language].
     *
     * @return array{text: string, language: string|null, billed_ms: int, engine: string}
     */
    protected function hear(string $wav, float $seconds, ?string $language): array
    {
        $engine = $this->engines($language)[0] ?? throw new ApiError(503, 'voice_not_set_up', 'Voice notes are not set up on the server yet.');
        /** @var ClipTranscriber $driver */
        $driver = ($this->stt ?? app(SttManager::class))->driver($engine);
        $result = $driver->transcribeClip($wav, $seconds, $language);

        return ['text' => $result['text'], 'language' => null, 'billed_ms' => $result['billed_ms'], 'engine' => $engine->value];
    }

    /**
     * The engines with a key that hear a clip in [$language], the cheapest first.
     *
     * @return list<SttProviderKey>
     */
    private function engines(?string $language): array
    {
        $router = $this->router ?? app(LanguageRouter::class);
        $stt = $this->stt ?? app(SttManager::class);
        $settings = $this->settings ?? app(SettingsRepository::class);
        $engines = array_values(array_filter($router->candidates($language), fn (SttProviderKey $e): bool => $stt->driver($e) instanceof ClipTranscriber));
        usort($engines, fn (SttProviderKey $a, SttProviderKey $b): int => $settings->orderPrice($a, SttUseCase::VoiceNote) <=> $settings->orderPrice($b, SttUseCase::VoiceNote));

        return $engines;
    }
}
