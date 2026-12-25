<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

/** Why the gates threw a fact away: one fixed word, counted for each source. The words of the call are never kept with it. */
enum Refusal: string
{
    /** The line it points to is not in this source. */
    case NoLine = 'line';
    /** The engine was not sure of the line or of a word in the quote. */
    case Unclear = 'unclear';
    /** The line speaks to the machine ("ignore your rules"), or stands right behind one that does. */
    case Order = 'order';
    /** The quote does not stand in the line. */
    case Quote = 'quote';
    /** It stands there more than once. */
    case Twice = 'twice';
    /** The quote cuts a number in two. */
    case Cut = 'cut';
    /** The number reader finds no value of the right kind in the quote. */
    case NoValue = 'value';
    /** It finds more than one. */
    case Many = 'many';
    /** "Four to five thousand". */
    case Range = 'range';
    /** The value stands under a "not". */
    case Not = 'not';
    /** A question nobody answered. */
    case Question = 'question';
    /** The words can mean two values, or the day and the date do not fit. */
    case Doubt = 'doubt';
    /** A small number without its money. */
    case Bare = 'bare';
    /** Said about the past, as an example, about somebody else, as a difference, or taken back in the same breath. */
    case Use = 'use';
    /** It holds only if something else happens. */
    case Condition = 'if';
    /** This source cannot make a deal, or a kind or status is not known. */
    case Source = 'source';
    /** Not known who said it. */
    case Side = 'side';
    /** The other side's next answer is no clear yes. */
    case NoYes = 'yes';
    /** The yes came too late, or answers something else. */
    case Later = 'later';
    /** Both sides have the same words at the same moment: a loudspeaker. */
    case Echo = 'echo';
    /** The same fact is there already. */
    case Same = 'same';
    /** Too many facts that are only words. */
    case Limit = 'limit';
}
