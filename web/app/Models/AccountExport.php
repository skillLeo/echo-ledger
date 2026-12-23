<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * "Export my data" (since v1.5, docs/API.md "Your account"): one ZIP of everything the account owns, made by a queued
 * job, stored encrypted on the recordings disk under `path`, and deleted 24 hours after it is ready.
 *
 * @property string $id
 * @property int $user_id
 * @property string $status making | ready | failed
 * @property string|null $path
 * @property int|null $bytes the ZIP's size
 * @property string|null $error
 * @property Carbon|null $expires_at
 * @property Carbon|null $completed_at
 * @property Carbon $created_at
 */
class AccountExport extends Model
{
    use HasUlids;

    public const HOURS = 24;

    /** How long a download link works. One is made each time the owner downloads, never emailed (SW-03). */
    public const LINK_MINUTES = 10;

    protected $fillable = ['user_id', 'status', 'path', 'bytes', 'error', 'expires_at', 'completed_at'];

    public function downloadable(): bool
    {
        return $this->status === 'ready' && $this->path !== null && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /**
     * A download link for the owner, who is signed in to ask for it (the console after "Confirm it's you", the apps
     * with their token). It needs no sign-in, so a browser can open it from the apps, and works for LINK_MINUTES and
     * once (takeLink): whoever finds it later in a history, log or forwarded message gets nothing.
     */
    public function downloadUrl(): ?string
    {
        return $this->downloadable() && $this->expires_at !== null
            ? URL::temporarySignedRoute('account.export.download', $this->expires_at->copy()->min(now()->addMinutes(self::LINK_MINUTES)),
                ['export' => $this->id, 'once' => Str::random(40)])
            : null;
    }

    /** Uses up the download link marked [$once]: false when it was used before. */
    public static function takeLink(string $once): bool
    {
        return $once !== '' && Cache::add('account-export-link:'.hash('sha256', $once), true, now()->addMinutes(self::LINK_MINUTES + 1));
    }

    /** @return array{id: string, status: string, url: string|null, expires_at: string|null} */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'url' => $this->downloadUrl(),
            'expires_at' => $this->status === 'ready' ? $this->expires_at?->toAtomString() : null,
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['bytes' => 'integer', 'expires_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
