<?php

declare(strict_types=1);

namespace App\Services\Madad\OnPhone;

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Answering\AnswerWords;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\Sending\SendWords;

/**
 * The words that stand on the phone's screens beside what a page says: those of the browser by their own names, and the few that only
 * the phone has (views/madad/phone/words.php). They go with each answer, so an app never has a translation of its own that says less.
 */
final class PhoneWords
{
    private const CHECK = ['now', 'yes', 'sign', 'soon', 'confirm', 'copy', 'copy_text', 'keep', 'making', 'leave', 'making_1', 'making_2', 'making_3', 'whose', 'whose_text', 'my_voice', 'start', 'again', 'not_made', 'check', 'has_question', 'change',
        'another_day', 'put_back', 'you_left', 'leave_out', 'edit', 'why', 'why_said', 'why_want', 'why_text', 'words', 'words_two', 'amount', 'unit', 'percent', 'date', 'time', 'who', 'me', 'save', 'cancel', 'back', 'was_said',
        'ask_person', 'ask_person_text', 'name', 'take_name', 'all_from_calls', 'sent', 'see_send', 'close'];

    private const SEND = ['lock', 'open_whatsapp', 'note_whatsapp', 'share', 'message', 'means', 'press_question', 'press_text', 'press_yes', 'press_no', 'remind_question', 'remind_text', 'again', 'late', 'over', 'ended'];

    private const ANSWER = ['before', 'after', 'your_offer', 'one_is_enough', 'your_answer', 'fair', 'fair_text', 'fair_means', 'yours', 'yours_text', 'sees_new', 'at_once', 'tell', 'tell_text', 'way_close', 'way_close_text', 'way_call', 'way_call_do',
        'take_back', 'take_back_text', 'take_back_do', 'also_says', 'listen', 'sure', 'done', 'locked', 'fair_leaves', 'take_line', 'way_call_text'];

    /** @return array<string, string> for "What now?", "Check" and "Send" */
    public static function ofCall(string $language): array
    {
        return [...self::only(self::CHECK, static fn (string $key): string => CheckWords::say($language, $key)), ...self::ofSend($language)];
    }

    /** @return array<string, string> what "Send" says stands under `send_` where "Check" has a word of the same name */
    public static function ofSend(string $language): array
    {
        $words = self::only(self::SEND, static fn (string $key): string => SendWords::say($language, SendWords::of(Kind::Confirm, $key)));

        return [...array_combine(array_map(static fn (string $key): string => 'send_'.$key, array_keys($words)), $words), ...self::own($language)];
    }

    /** @return array<string, string> */
    public static function ofAnswer(string $language, string $person): array
    {
        $words = self::only(self::ANSWER, static fn (string $key): string => AnswerWords::say($language, AnswerWords::of(Kind::Confirm, $key), ['person' => "\u{2068}".$person."\u{2069}"]));

        return [...$words, ...self::own($language)];
    }

    /** @return array<string, string> */
    public static function own(string $language): array
    {
        static $all = null;
        $all ??= require resource_path('views/madad/phone/words.php');

        return $all[$language] ?? $all['en'];
    }

    /**
     * @param  list<string>  $keys
     * @param  callable(string): string  $say
     * @return array<string, string>
     */
    private static function only(array $keys, callable $say): array
    {
        return array_combine($keys, array_map($say, $keys));
    }
}
