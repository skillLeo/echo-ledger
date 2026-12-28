<?php

declare(strict_types=1);

use App\Services\Madad\Agreed\Draft\ClaudePageWriter;
use App\Services\Madad\Agreed\Draft\OtherWords;

require_once __DIR__.'/draft_world.php';

/** Writes the owner's words in the other language as [$says] has them, one answer after the other; what stands there not it leaves out. */
final class PretendOtherWords implements OtherWords
{
    use PretendPageModel;

    /** @var array<string, list<string>> by what the owner typed: the first answer, the second one */
    public array $says = [];

    public function write(array $words, string $from, string $to, array $again, ?string $form, Closure $pay): array
    {
        $this->paid(ClaudePageWriter::MODEL, [$words, $from, $to, $again, $form], $pay);

        return array_filter(array_map(function (string $text): ?string {
            $says = $this->says[$text] ?? [];
            count($says) > 1 ? array_shift($this->says[$text]) : null;

            return $says[0] ?? null;
        }, $words));
    }
}
