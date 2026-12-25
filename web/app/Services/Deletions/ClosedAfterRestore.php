<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use App\Services\SettingsRepository;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use RuntimeException;

/**
 * Laravel's maintenance mode, which is also on while the database is a restored copy whose deletions were not applied yet
 * (RestoredCopy): every page and API call answers 503 before anything is read or signed in, and the scheduler and the
 * queue wait, as after `artisan down`. Nobody gets past it, staff neither, and `artisan up` refuses:
 * `php artisan echoledger:after-restore --apply` opens the site.
 *
 * Whether the mark is there comes with the settings, which every request reads once anyway
 * (SettingsRepository::restoredCopy): it costs no query of its own. A database that cannot be read closes nothing.
 */
final readonly class ClosedAfterRestore implements MaintenanceMode
{
    /** Seconds the apps and a browser wait before they ask again. */
    private const RETRY_AFTER = 300;

    public function __construct(private MaintenanceMode $mode) {}

    /** @param  array<string, mixed>  $payload */
    public function activate(array $payload): void
    {
        $this->mode->activate($payload);
    }

    public function deactivate(): void
    {
        if ($this->closed()) {
            throw new RuntimeException('this database was restored from a backup, and what was deleted since is in it again. Run `php artisan echoledger:after-restore`: it shows what came back, and with --apply it deletes it again and opens the site');
        }
        $this->mode->deactivate();
    }

    public function active(): bool
    {
        return $this->mode->active() || $this->closed();
    }

    /** @return array<string, mixed> */
    public function data(): array
    {
        // Without the secret of `artisan down --secret`: until the list was applied nobody looks inside.
        return $this->closed() ? ['status' => 503, 'retry' => self::RETRY_AFTER] : $this->mode->data();
    }

    private function closed(): bool
    {
        return app(SettingsRepository::class)->restoredCopy();
    }
}
