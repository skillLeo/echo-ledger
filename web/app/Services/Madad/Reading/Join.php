<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

/** How the words between two names join them. */
enum Join
{
    /** "the website and the app" */
    case Row;

    /** "the logo for the website": it is about the first. */
    case First;

    /** "the website's logo": it is about the second. */
    case Second;

    /** "the website is ready and the app": two things that have nothing to do with each other. */
    case Apart;

    /** Something else stands there. */
    case Open;
}
