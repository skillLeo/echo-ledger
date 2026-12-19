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
use Illuminate\Http\UploadedFile;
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

    /**
     * The note's words, the language they are in, its length and the audio the engine billed.
     *
     * @return array{text: string, language: string|null, duration_ms: int, billed_ms: int, engine: string}
     */
    public function transcribe(UploadedFile $audio, ?string $language = null): array
    {
        $path = tempnam(sys_get_temp_dir(), 'el-voice-');
        if ($path === false) {
            throw new ApiError(422, 'voice_unreadable', 'The voice note could not be read.');
        }
        try {
            copy((string) $audio->getRealPath(), $path);
            $seconds = $this->seconds($path);
            if ($seconds > (int) config('assist_prep.voice_seconds', 180) + 1) {
                throw new ApiError(422, 'voice_too_long', 'The voice note is too long.', ['limit' => 'voice_seconds', 'value' => (int) config('assist_prep.voice_seconds', 180)]);
            }
            try {
                $heard = $this->hear($path, $language);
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

    /** How long the audio at [$path] is, in seconds. */
    protected function seconds(string $path): float
    {
        $audio = $this->audio ?? app(AudioPrep::class);
        $wav = $path.'.wav';
        $audio->extractChannel($path, null, $wav);

        return $audio->durationSeconds($wav);
    }

    /**
     * The words of the audio at [$path], from the cheapest engine that hears a clip in [$language].
     *
     * @return array{text: string, language: string|null, billed_ms: int, engine: string}
     */
    protected function hear(string $path, ?string $language): array
    {
        $router = $this->router ?? app(LanguageRouter::class);
        $stt = $this->stt ?? app(SttManager::class);
        $settings = $this->settings ?? app(SettingsRepository::class);
        $engines = array_values(array_filter($router->candidates($language), fn (SttProviderKey $e): bool => $stt->driver($e) instanceof ClipTranscriber));
        usort($engines, fn (SttProviderKey $a, SttProviderKey $b): int => $settings->priceFor($a, SttUseCase::VoiceNote) <=> $settings->priceFor($b, SttUseCase::VoiceNote));
        $engine = $engines[0] ?? throw new ApiError(503, 'voice_not_set_up', 'Voice notes are not set up on the server yet.');
        $wav = is_file($path.'.wav') ? $path.'.wav' : $path;
        /** @var ClipTranscriber $driver */
        $driver = $stt->driver($engine);
        $result = $driver->transcribeClip($wav, $this->seconds($path), $language);

        return ['text' => $result['text'], 'language' => null, 'billed_ms' => $result['billed_ms'], 'engine' => $engine->value];
    }
}
