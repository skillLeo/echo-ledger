<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Services\Madad\Agreed\Draft\ClaudeOtherWords;
use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\ClaudeSecondReader;
use App\Services\Madad\Agreed\Draft\OtherWords;
use App\Services\Madad\Agreed\Draft\PageWriter;
use App\Services\Madad\Agreed\Draft\SecondReader;
use App\Services\Madad\Agreed\Draft\WritesAgain;
use App\Services\Madad\PageDrafts;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/** How a page after a call is prepared: who writes it, who checks it, and what it hears of its call. */
final class PageDraftProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(PageWriter::class, static fn (Application $app): PageWriter => new WritesAgain($app->make(ClaudePageWriter::class)));
        $this->app->bind(OtherWords::class, ClaudeOtherWords::class);
        $this->app->bind(SecondReader::class, ClaudeSecondReader::class);
    }

    public function boot(): void
    {
        Transcript::saved(PageDrafts::wordsSaved(...));
        CaptureSession::updated(PageDrafts::callChanged(...));
    }
}
