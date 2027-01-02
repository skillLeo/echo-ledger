<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Filament\Support\ConsoleV2;
use App\Filament\Support\OnTheWay;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;

/**
 * A closed tab stops its upload, and only another page of the same browser can find that out (filament.v2.importing-script,
 * the browser's own locks). It says so once, so Needs you counts the upload at once and not after ten quiet minutes.
 */
trait HearsStoppedUploads
{
    /** @param  array<mixed>  $ids  the recordings whose upload no page of this browser sends any more */
    public function wayStopped(array $ids): void
    {
        if (! ConsoleV2::library() || ConsoleAccess::readOnly()) {
            return;
        }
        OnTheWay::stopped((int) CurrentWorkspace::id(), (int) CurrentWorkspace::userId(), array_values(array_filter($ids, is_string(...))));
        $this->dispatch('refresh-sidebar');
    }
}
