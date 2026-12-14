<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\AiExport;
use App\Services\AiExport\AiExports;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/** Builds one For AI export of a large recording (AIX-01). Once: a failure marks it failed and the person asks again. */
final class MakeAiExportJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** The queue worker's own limit (--timeout=900). */
    public int $timeout = 900;

    public function __construct(public readonly string $exportId) {}

    public function handle(AiExports $exports): void
    {
        $export = AiExport::query()->find($this->exportId);
        if (! $export instanceof AiExport || $export->status !== 'making') {
            return;
        }
        try {
            $exports->make($export);
        } catch (Throwable $e) {
            $exports->failed($export, $e);
        }
    }

    public function failed(Throwable $e): void
    {
        $export = AiExport::query()->find($this->exportId);
        if ($export instanceof AiExport && $export->status === 'making') {
            app(AiExports::class)->failed($export, $e);
        }
    }
}
