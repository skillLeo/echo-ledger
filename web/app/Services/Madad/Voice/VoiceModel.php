<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Reading\FactModel;
use App\Services\Madad\Reading\NotRead;
use Closure;

/**
 * Points at the lines of a page that somebody spoke about, and at their words. It gives no value: SaidChanges reads those.
 *
 * @phpstan-import-type Worst from FactModel
 */
interface VoiceModel
{
    /** Whether it may be asked at all now. */
    public function isOpen(): bool;

    /**
     * @param  string  $reader  the id of the person who spoke
     * @param  Closure(Worst, Closure(int): array<string, mixed>): array<string, mixed>  $pay  as FactModel::read takes it
     * @return array{points: array<mixed>, question: string} as Heard::of takes them
     *
     * @throws NotRead
     */
    public function point(Page $page, string $reader, string $words, string $lang, Closure $pay): array;
}
