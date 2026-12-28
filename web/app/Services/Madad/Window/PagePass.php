<?php

declare(strict_types=1);

namespace App\Services\Madad\Window;

use App\Models\Device;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\PageSwitch;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * What opens Check and Send of one call in a window of the app (AG-17): for one person, in one workspace, asked for by one signed-in app.
 * It is given out as a random secret that works once and for a minute. Here only its hash is kept, so nobody who reads the cache can
 * use it; and the app proves with what it alone knows that it is the one that asked, so nobody who has the address can either.
 */
final readonly class PagePass
{
    /** So long an address waits for its window. */
    public const SECONDS = 60;

    /** A page that nobody closes ends after this. */
    public const HOURS = 4;

    private function __construct(public int $user, public int $workspace, public string $call, private int $token, private int $until) {}

    /**
     * @param  string  $proof  the hash of what the app keeps to itself until its window is there
     * @return string|null the secret; null: they have something to do on the web first, so no window can open
     */
    public static function give(Device $device, int $token, string $call, string $proof): ?string
    {
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $pass = new self($device->user_id, (int) $device->workspace_id, $call, $token, now()->addSeconds(self::SECONDS)->getTimestamp());
        if ($pass->person() === null) {
            return null;
        }
        Cache::put(self::key($secret), ['proof' => $proof] + $pass->kept(), self::SECONDS);

        return $secret;
    }

    /** Takes it: whatever is wrong with this try, there is no second one. The page it opens has its own time. */
    public static function take(string $secret, string $proof): ?self
    {
        $kept = Cache::get(self::key($secret));
        // Two in the same second both read it. Only one of them can write the mark.
        if (! is_array($kept) || ! Cache::add(self::key($secret).':used', true, 2 * self::SECONDS)) {
            return null;
        }
        Cache::forget(self::key($secret));
        $pass = self::read($kept);

        return $pass !== null && hash_equals((string) $kept['proof'], hash('sha256', $proof))
            ? new self($pass->user, $pass->workspace, $pass->call, $pass->token, now()->addHours(self::HOURS)->getTimestamp()) : null;
    }

    /** As kept() wrote it; null: it is none, or its time is over. */
    public static function read(mixed $kept): ?self
    {
        return is_array($kept) && isset($kept['user'], $kept['workspace'], $kept['call'], $kept['token'], $kept['until']) && $kept['until'] > now()->getTimestamp()
            ? new self((int) $kept['user'], (int) $kept['workspace'], (string) $kept['call'], (int) $kept['token'], (int) $kept['until']) : null;
    }

    /** @return array{user: int, workspace: int, call: string, token: int, until: int} */
    public function kept(): array
    {
        return ['user' => $this->user, 'workspace' => $this->workspace, 'call' => $this->call, 'token' => $this->token, 'until' => $this->until];
    }

    /**
     * The person, in the workspace of the call; null once the app is signed out (its token is gone then, or past its end) or somewhere else, or the person is out. Whoever has
     * something to do on the web first (confirm an address, read a notice) does it there.
     */
    public function person(): ?User
    {
        $token = PersonalAccessToken::query()->find($this->token);
        $device = $token?->expires_at?->isPast() === true ? null : $token?->tokenable;
        if (! $device instanceof Device || (int) $device->user_id !== $this->user || (int) $device->workspace_id !== $this->workspace) {
            return null;
        }
        $user = User::query()->find($this->user);
        if ($user === null || $user->isSuspended() || $user->isBeingDeleted() || ! $user->hasVerifiedEmail() || $user->consent_seen_at === null || ! $user->workspaces()->whereKey($this->workspace)->exists()) {
            return null;
        }

        // Only here and now: which workspace they have open on the web stays as it is.
        return $user->forceFill(['current_workspace_id' => $this->workspace])->syncOriginalAttribute('current_workspace_id');
    }

    /** Whether the pages after a call are open for them. */
    public function isOpen(User $person): bool
    {
        return app(InterfaceFlags::class)->active(PageSwitch::FLAG, $person, $this->workspace);
    }

    private static function key(string $secret): string
    {
        return 'madad-window:'.hash('sha256', $secret);
    }
}
