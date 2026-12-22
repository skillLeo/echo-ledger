<?php

declare(strict_types=1);

namespace App\Services\Usage;

/** New live sessions [`StreamingStarts`] counted for one token: which minute's counts they are in, to give back. */
final readonly class AdmittedStart
{
    public function __construct(
        public int $minute,
        public int $userId,
        public string $deviceId,
        public string $provider,
        public int $sessions,
    ) {}

    /**
     * The cache keys of the device's, the person's and the account's count for that minute.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    public function keys(): array
    {
        return [
            "streaming-starts:device:{$this->deviceId}:{$this->minute}",
            "streaming-starts:user:{$this->userId}:{$this->minute}",
            self::accountKey($this->provider, $this->minute),
        ];
    }

    /** The cache key of [$provider]'s account count for clock minute [$minute] (Unix time / 60). */
    public static function accountKey(string $provider, int $minute): string
    {
        return "streaming-starts:account:{$provider}:{$minute}";
    }
}
