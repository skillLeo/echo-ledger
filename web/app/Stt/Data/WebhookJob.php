<?php

declare(strict_types=1);

namespace App\Stt\Data;

use App\Enums\SttProviderKey;

/**
 * The job a verified callback is about, as its company names it: what is left there to delete when no recording waits for
 * that job any more (App\Services\ProviderCopyEraser::settle).
 */
final readonly class WebhookJob
{
    /** The companies that call back. */
    public const COMPANIES = [SttProviderKey::AssemblyAi, SttProviderKey::ElevenLabs, SttProviderKey::Soniox];

    private function __construct(
        public ?string $id,       // null: only its copy is named
        public ?string $copyId,   // ElevenLabs only: a copy there is deleted by an id of its own
        public bool $keepsCopy,   // false: the job failed there and nothing was written
    ) {}

    /**
     * Null when the callback names nothing.
     *
     * @param  array<string, mixed>|null  $payload  the verified body
     */
    public static function named(SttProviderKey $company, ?array $payload): ?self
    {
        $payload ??= [];
        if ($company === SttProviderKey::ElevenLabs) {
            $data = is_array($payload['data'] ?? null) ? $payload['data'] : [];
            $transcription = is_array($data['transcription'] ?? null) ? $data['transcription'] : [];
            $copy = self::id($transcription['transcription_id'] ?? null);
            $job = self::id($data['request_id'] ?? $payload['request_id'] ?? null);

            return $job === null && $copy === null ? null : new self($job, $copy, $copy !== null || ($payload['type'] ?? null) !== 'webhook_error');
        }
        $job = self::id(match ($company) {
            SttProviderKey::AssemblyAi => $payload['transcript_id'] ?? null,
            SttProviderKey::Soniox => $payload['id'] ?? null,
            default => null,
        });

        return $job === null ? null : new self($job, null, true);
    }

    /** What its copy is queued under (`provider_deletions.provider_job_id`). */
    public function key(): string
    {
        return $this->id ?? (string) $this->copyId;
    }

    /** An id goes into the address of a delete: anything but letters, digits, "-" and "_" is none. */
    private static function id(mixed $value): ?string
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1 ? $value : null;
    }
}
