<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Services\Madad\AgreementOnPage;
use Closure;

/**
 * All that somebody with a link gets of a page after a call: the page, its lines as they are shown, and a way to press on it.
 * The door to a project's facts gives it this and never opens for it. A page holds only what may leave its owner's account
 * (Body), so nothing here has to be left out; what one of several people answered is not shown to another one.
 *
 * @phpstan-import-type Shown from AgreementOnPage
 */
final readonly class PageOnLink
{
    /**
     * @param  Shown  $shown  by language
     * @param  Closure(Closure(Page, int): mixed, string): Page  $press
     */
    public function __construct(public Page $page, public array $shown, private Closure $press) {}

    /**
     * One press, while nobody else presses: [$press] gets the page as it stands now and the time. What Page refuses comes back
     * as Refused, and nothing is written.
     *
     * @param  Closure(Page, int): mixed  $press
     */
    public function press(Closure $press, string $linkId): Page
    {
        return ($this->press)($press, $linkId);
    }
}
