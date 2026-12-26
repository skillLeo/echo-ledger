<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

/** What a name is there for in a sentence that also holds a value. */
enum Role
{
    /** The value can be for it. */
    case Head;

    /** It comes with something: "with the drawers". */
    case Part;

    /** It is only counted: "six visits", "for ten pages". */
    case Counted;

    /** It says when: "after the launch". */
    case When;

    /** It is left out: "without the app", "not the app". */
    case Not;

    /** It only tells which one of another thing is meant: "the cable for the printer". */
    case Which;
}
