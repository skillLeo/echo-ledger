<?php

declare(strict_types=1);

namespace App\Services\Usage;

/** New Soniox fallback sessions [`FallbackStarts`] counted for one grant: which minute's counts they are in, to give back. */
final readonly class FallbackStart
{
    public function __construct(
        public int $minute,
        public string $deviceId,
        public int $userId,
        public int $workspaceId,
        public int $sessions,
    ) {}

    /**
     * The cache keys of the device's, the person's, the workspace's and the whole site's count for that minute.
     *
     * @return array{device: string, user: string, workspace: string, site: string}
     */
    public function keys(): array
    {
        return [
            'device' => "fallback-starts:device:{$this->deviceId}:{$this->minute}",
            'user' => "fallback-starts:user:{$this->userId}:{$this->minute}",
            'workspace' => "fallback-starts:workspace:{$this->workspaceId}:{$this->minute}",
            'site' => "fallback-starts:site:{$this->minute}",
        ];
    }
}
