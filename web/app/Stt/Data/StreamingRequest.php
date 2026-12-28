<?php

declare(strict_types=1);

namespace App\Stt\Data;

use App\Enums\SttUseCase;

final readonly class StreamingRequest
{
    /**
     * @param  list<'me'|'client'>  $channels
     * @param  list<string>  $keyterms  already sanitized client keyterms
     * @param  bool  $assist  captions a running Call Assistant listens to (since V23-32: its turn silence)
     * @param  int|null  $maxSessionSeconds  since launch (2.3): the longest a session may last, from what the person has
     *                                       left (App\Services\Usage\SttGrants); null for the engine's own longest
     * @param  bool  $keyOnConnect  since 2.0.0-ck: the app sends Soniox's key with the connection (App\Stt\SonioxKey)
     * @param  int|null  $keyWithinSeconds  the longest Soniox may take for the keys of all channels together; null for its
     *                                      usual time for each (App\Stt\SonioxFirst)
     * @param  bool  $joinNumbers  the app writes an Arabic number that Soniox gives in two parts as one (its grants say
     *                             `join_numbers`)
     */
    public function __construct(
        public SttUseCase $useCase,
        public array $channels,
        public int $sampleRate,
        public ?string $language,
        public array $keyterms,
        public bool $assist = false,
        public ?int $maxSessionSeconds = null,
        public bool $keyOnConnect = false,
        public ?int $keyWithinSeconds = null,
        public bool $joinNumbers = false,
    ) {}
}
