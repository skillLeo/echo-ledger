<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Enums\SttProviderKey;
use App\Services\Workspaces\PlanLimits;
use App\Stt\Contracts\ClipTranscriber;
use App\Stt\LanguageRouter;
use App\Stt\SttManager;
use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Lets two of the engines for recordings hear one spoken message, each for itself. One alone is never enough: what only one of
 * them heard is no change (BothEars).
 */
class VoiceEars
{
    private const TWO = 2;

    public function __construct(private readonly LanguageRouter $router, private readonly SttManager $stt, private readonly PlanLimits $limits) {}

    /** @return list<SttProviderKey> those that the page's owner may use and that hear a short piece of any language, in the order for recordings */
    public function engines(int $workspaceId, int $userId): array
    {
        return array_values(array_filter($this->router->candidates(null), fn (SttProviderKey $engine): bool => $this->limits->allowsEngine($workspaceId, $userId, $engine) && $this->stt->driver($engine) instanceof ClipTranscriber));
    }

    public function areThere(int $workspaceId, int $userId): bool
    {
        return count($this->engines($workspaceId, $userId)) >= self::TWO;
    }

    /**
     * What two of them heard. When one gives no answer, the next one is asked.
     *
     * @param  Closure(SttProviderKey, int): void  $paid  is told the milliseconds that each one bills
     * @return array{0: string, 1: string}|null null: there were no two
     */
    public function hear(string $wav, float $seconds, int $workspaceId, int $userId, Closure $paid): ?array
    {
        $texts = [];
        foreach ($this->engines($workspaceId, $userId) as $engine) {
            $driver = $this->stt->driver($engine);
            if (! $driver instanceof ClipTranscriber) {
                continue;
            }
            try {
                $heard = $driver->transcribeClip($wav, $seconds, null);
            } catch (Throwable $e) {
                // An engine's error can hold its answer, so only its kind is written down.
                Log::warning('An engine did not hear a voice on a page.', ['engine' => $engine->value, 'error' => class_basename($e)]);

                continue;
            }
            $paid($engine, $heard['billed_ms']);
            $texts[] = trim(mb_scrub($heard['text']));
            if (count($texts) === self::TWO) {
                return [$texts[0], $texts[1]];
            }
        }

        return null;
    }
}
