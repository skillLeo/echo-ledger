<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** Why the rules of a page say no: a short fixed word. The page shows a friendly sentence for each. */
enum Reason: string
{
    case BadAmount = 'bad amount';
    case BadCondition = 'bad condition';
    case BadKey = 'bad key';
    case BadLine = 'bad line';
    case BadPress = 'bad press';
    case BadText = 'bad text';
    case BadTime = 'bad time';
    case BadValue = 'bad value';
    case NoFloats = 'no floats';
    case EmptyObject = 'empty object';
    case EmptyPage = 'empty page';
    case TooMuch = 'too much';
    case TooBig = 'too big';
    case UnknownLine = 'unknown line';
    case UnknownChange = 'unknown change';
    case UnknownAnswer = 'unknown answer';
    case UnknownReason = 'unknown reason';
    case LineIsThere = 'line is there already';
    case PriceIsNeeded = 'another line needs this price';
    case PartsAreMore = 'parts are more than the price';
    case WordsDiffer = 'words and value differ';
    case IsAChange = 'this is a change';
    case NothingChanged = 'nothing changed';
    case NoChanges = 'no changes';
    case AnswerEvery = 'answer every change';
    case NeedsCondition = 'needs its condition';
    case TwoForOneLine = 'two answers for one line';
    case WhoAnswers = 'who answers';
    case NotOnThisPage = 'not on this page';
    case NoName = 'no name';
    case NoCode = 'no code';
    case NotSent = 'not sent';
    case SentAlready = 'sent already';
    case SignFirst = 'sign first';
    case NeedsSignature = 'this page needs a signature';
    case NeedsNoSignature = 'this page needs no signature';
    case OldVersion = 'old version';
    case PressWasUsed = 'press was used';
    case TooOld = 'too old';
    case AlreadyAgreed = 'already agreed';
    case NotAgreed = 'not agreed';
    case TakenBack = 'taken back';
    case Closed = 'closed';
    case NothingToTakeBack = 'nothing to take back';
    case NotPossibleNow = 'not possible now';
    case NotWhole = 'not whole';
}
