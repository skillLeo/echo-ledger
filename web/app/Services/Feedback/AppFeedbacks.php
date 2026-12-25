<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Exceptions\ApiError;
use App\Models\AppFeedback;
use App\Models\Device;
use App\Models\User;
use App\Services\AuditLog;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;

/**
 * "Send feedback" (PR-H09): the one set of rules for the apps' API and the console's window, and the one place a row is
 * written. The person is always the signed-in one; the platform is their device's, or `web` from the console. 10 an hour
 * per person, the apps and the console together (counted here, under the person's lock, as Contact support counts its
 * messages). The audit log keeps that feedback was sent, never its words.
 */
final class AppFeedbacks
{
    /** Feedback one person may send an hour, from the apps and the console together. */
    public const PER_HOUR = 10;

    public function __construct(private readonly AuditLog $audit) {}

    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:'.AppFeedback::MESSAGE_MAX],
            'kind' => ['nullable', 'string', Rule::in(array_keys(AppFeedback::KINDS))],
            'app_version' => ['nullable', 'string', 'max:'.AppFeedback::VERSION_MAX],
        ];
    }

    /**
     * Keeps [$data] from [$user] (from [$device], or the console when null). `429 too_many_attempts` with Retry-After
     * past 10 an hour.
     *
     * @param  array{message: string, kind?: string|null, app_version?: string|null}  $data
     */
    public function record(User $user, ?Device $device, array $data): AppFeedback
    {
        $wait = $this->take($user);
        if ($wait !== null) {
            throw new ApiError(429, 'too_many_attempts', 'Too much feedback for now. Try again in :minutes minutes.', headers: ['Retry-After' => (string) $wait], values: ['minutes' => self::minutes($wait)]);
        }
        $version = self::trim((string) ($data['app_version'] ?? ''));
        $row = AppFeedback::query()->create([
            'user_id' => $user->id,
            'workspace_id' => $device !== null ? $device->workspace_id : $user->current_workspace_id,
            'device_id' => $device?->id,
            'platform' => $device !== null ? $device->platform->value : 'web',
            'app_version' => $version !== '' ? mb_substr($version, 0, AppFeedback::VERSION_MAX) : $device?->app_version,
            'kind' => $data['kind'] ?? 'other',
            'message' => mb_substr(self::trim($data['message']), 0, AppFeedback::MESSAGE_MAX),
        ]);
        $this->audit->record('feedback_sent', $user->id, $user, 'Sent feedback', ['kind' => $row->kind, 'platform' => $row->platform]);

        return $row;
    }

    /** Whole minutes to wait, at least 1, for [$seconds]. */
    public static function minutes(int $seconds): int
    {
        return max(1, (int) ceil($seconds / 60));
    }

    /** Spaces and new lines around a person's text, gone (Unicode spaces too). */
    public static function trim(string $text): string
    {
        return AiFeedbacks::trim($text);
    }

    /**
     * One of the person's 10 for this hour, or the seconds until one is free. Checked and counted under their lock, so
     * two sends at the same moment never both take the last place.
     */
    private function take(User $user): ?int
    {
        $key = 'feedback:u'.$user->id;
        try {
            return Cache::lock($key.':lock', 10)->block(5, function () use ($key): ?int {
                if (RateLimiter::attempts($key) >= self::PER_HOUR) {
                    return max(1, RateLimiter::availableIn($key));
                }
                RateLimiter::hit($key, 3600);

                return null;
            });
        } catch (LockTimeoutException) {
            return 60;
        }
    }
}
