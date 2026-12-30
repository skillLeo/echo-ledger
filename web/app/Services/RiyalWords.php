<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\TranscriptKind;
use App\Models\Client;
use App\Models\Transcript;
use App\Services\Madad\KeyFacts\Book;
use App\Services\Workspaces\ChangeSwitch;
use App\Stt\HindiLines;
use App\Stt\LanguageChoice;
use App\Stt\SttManager;

/**
 * An engine writes "reals" or "reels" where a caller said "riyals": the number is right and the currency is lost. In a
 * finished English text such a word becomes "riyals" when it stands directly behind a number, and nowhere else. The line
 * keeps what the engine wrote (`mended`), the pages show it and a search finds both.
 *
 * What the call is about decides the word: "rials" for Oman; nothing is changed for Brazil, whose money is the real, nor for
 * Oman beside Saudi Arabia or Qatar, because one rial is worth about ten riyals. Reels are money
 * only from 1,000 on and beside a word of a price ("the price is 5,000 reels"), as in the shared word lists (`late_money`),
 * and never where the call speaks of films. In doubt nothing is changed: a lost currency is seen by everybody who reads the
 * line, a wrong one by nobody. No model takes part in it, and no price that somebody noted decides anything.
 *
 * @phpstan-type Mended array{heard: string, shown: string}
 */
final class RiyalWords
{
    /** What an engine writes for riyals behind a number, and for riyal behind a number and a hyphen ("a 60-reel repair"). */
    private const MANY = 'reals|reels|reais|riles';

    private const ONE = 'real|reel|rile';

    private const SCALE = 'hundred|thousand|million|billion|lakhs?|crores?';

    /** "The car is sold for 32,000 reels", "11,000 reels, or I sell it": a price without a word of `late_money`. */
    private const SOLD_FOR = '/(?<!\p{L})(?:sell|selling|sold|buy|buying|bought)\h+(?:(?:it|this|that|(?:the|my|your|our|his|her|this|that)\h+\p{L}+)\h+)?for\h+$/iu';

    private const OR_SELLS = '/^,?\h+(?:or|otherwise)\h+(?:i|we|he|she|they)(?:[\'’]ll|\h+will|\h+would)?\h+sells?\h+it(?!\p{L})/iu';

    /** Behind reels that are films, whatever stands before them: "With this budget 1,200 reels are possible", "1,200 reels and 300 photos". */
    private const FILMS_DO = '/^(?:\h+(?:are|were|have|had|go|went|come|came|get|got)(?!\p{L})|\h+at\h+an?\h|,?\h+(?:and|plus)\h+\d[\d,]*\h+(?!(?:for|more|extra|on|as|per|in)(?!\p{L}))\p{L})/iu';

    /** "A 60-reel …" is money only before one of these; "a 10-reel package" is films. */
    private const BEFORE_A_COST = '/^\h+(?:repairs?|fees?|fines?|fares?|bills?|tickets?|charges?|tips?|tax|toll|penalty|refund)(?!\p{L})/iu';

    /** The words of a number that stand before its last one: "two hundred and" of "two hundred and fifty". */
    private const EARLIER = '(?:(?<![\p{L}\p{N}\p{Sc}.,:\/])(?:(?:an?|\d+(?:,\d+)*(?:\.\d+)?)(?=[\h-]+(?:'.self::SCALE.')(?!\p{L}))|(?:'.self::SCALE.')(?:[\h-]+and)?'
        .'|one|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen'
        .'|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety)[\h-]+)+';

    /** A number in digits, not the end of a code, a time or a date; or the last word of a number in words. A bare "one" is no amount of riyals. */
    private const NUMBER = '(?:(?<![\p{L}\p{N}\p{Sc}.,:\/])\d+(?:,\d+)*(?:\.\d+)?(?:\h?[km])?'
        .'|(?<!\p{L})(?:(?:twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|million)(?:[\h-]+(?:and\h+)?one)'
        .'|two|three|four|five|six|seven|eight|nine|ten|eleven|twelve|thirteen|fourteen|fifteen|sixteen|seventeen|eighteen|nineteen'
        .'|twenty|thirty|forty|fifty|sixty|seventy|eighty|ninety|hundred|thousand|million|billion|lakhs?|crores?))';

    private const PRICE = '/(?<number>'.self::NUMBER.')(?:(?<gap>\h+)(?<many>'.self::MANY.')|(?<hyphen>-)(?<one>'.self::ONE.'))(?![\p{L}\p{N}])/iu';

    /** The number behind it has another currency's sign already: "$60 reals", "$6 million reals", "$50 to 60 reals". */
    private const OTHER_MONEY = '/\p{Sc}\h?(?:\d(?:[\d.,]*\d)?(?:\h?(?:-|–|to)\h?|\h))?$/iu';

    /** The number behind it is a day or a year, and the reels are films: "On March 5 reels go online", "In 2025 reels were new". */
    private const BEFORE_A_DAY = '/\b(?:jan(?:uary)?|feb(?:ruary)?|mar(?:ch)?|apr(?:il)?|may|june?|july?|aug(?:ust)?|sept?(?:ember)?|oct(?:ober)?|nov(?:ember)?|dec(?:ember)?)\h+$/iu';

    private const BEFORE_A_YEAR = '/\b(?:in|since|by|until|till|during|from|of|for)\h+$/iu';

    /** Not the family name Al Omani. */
    private const OMAN = '/(?<![\p{L}\p{N}])(?<![Aa][Ll][ -])(?:(?i:oman|omanis?|muscat|salalah|sohar|nizwa)|OMR)(?![\p{L}\p{N}])/u';

    /** Where the money is written "riyal": with one of these beside Oman, nobody knows which money it is. */
    private const RIYAL = '/(?<![\p{L}\p{N}])(?:(?i:saudis?|riyadh|jeddah|damm?am|khobar|makkah|mecca|medina|qatar|qataris?|doha)|SAR|KSA|QAR)(?![\p{L}\p{N}])/u';

    private const BRAZIL = '/(?<![\p{L}\p{N}])(?:(?i:bra[sz]il|bra[sz]ilians?|bras[ií]lia|s[aã]o\h+paulo|rio\h+de\h+janeiro)|BRL)(?![\p{L}\p{N}])|(?<!\p{L})R\$/u';

    /** Portuguese words that are no English ones. */
    private const PORTUGUESE = '/[ãõ]|(?<!\p{L})(?:isso|voc[eê]s?|nao|obrigad[oa]|custa|muito|tamb[eé]m|por\h+m[eê]s)(?!\p{L})/iu';

    /** Films, tapes and cables, anywhere in the call, and beside a line. */
    private const FILMS = '/(?<!\p{L})(?:instagram|insta|facebook|tiktok|youtube|snapchat|social\h+media|videos|films?|filming|filmed|movies?|footage|videographers?|influencers?)(?!\p{L})/iu';

    private const FILMS_NEAR = '/(?<!\p{L})(?:video|clips?|camera|cinema|posts|posted|stories|carousels?|content|campaigns?|edit|edits|edited|editing|editor|shoots?|shooting|followers|trailers?|tapes?|fishing|cables?|wires?|threads?|slots?|hoses?)(?!\p{L})/iu';

    /** How many lines before and after a line are "beside" it. */
    private const NEAR = 2;

    /**
     * Mends [$transcript], not saved yet, when it is a finished English one. Live captions stay as they were shown; a
     * comparison run keeps the words of its engine until it becomes the transcript (EngineComparison). Only where the change is
     * switched on (ChangeSwitch).
     */
    public static function mend(Transcript $transcript): bool
    {
        $segments = $transcript->segments ?? [];
        if (! in_array($transcript->kind, [TranscriptKind::Final, TranscriptKind::Alternate], true) || LanguageChoice::fromDetected($transcript->language) !== 'en'
            // Nearly every call ends here, before anything is read from the database.
            || preg_match(self::PRICE, implode("\n", array_map(self::text(...), $segments))) !== 1) {
            return false;
        }
        $session = $transcript->captureSession;
        if (! ChangeSwitch::on(ChangeSwitch::RIYALS, $session->workspace_id)) {
            return false;
        }
        $client = $session->client;
        $rules = [...TextReplacements::rules($client?->replacements), ...app(SettingsRepository::class)->globalReplacements()];
        [$mended, $count] = self::inLines($segments, trim($session->title."\n".($client === null ? '' : self::project($client))), implode("\n", array_column($rules, 'from')));
        if ($count > 0) {
            $transcript->segments = $mended;
            $transcript->text = TranscriptEditor::plainText($mended);
        }

        return $count > 0;
    }

    /**
     * [$lines] with their riyals, and how many. [$about]: what else the call shows about itself, its title and the words of its
     * project. [$own]: what the person's own replacement rules look for; a word in it is left to them.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return array{0: list<array<string, mixed>>, 1: int}
     */
    public static function inLines(array $lines, string $about, string $own = ''): array
    {
        $texts = array_map(self::text(...), $lines);
        $call = implode("\n", [...$texts, $about]);
        $coin = self::coin($call, $lines);
        if ($coin === null) {
            return [$lines, 0];
        }
        $films = preg_match(self::FILMS, $call) === 1 || self::namesReels($about);
        $count = 0;
        foreach ($texts as $i => $text) {
            if (preg_match(self::PRICE, $text) !== 1 || ($lines[$i]['language'] ?? 'en') !== 'en') {
                continue;
            }
            $near = implode("\n", array_slice($texts, max(0, $i - self::NEAR), min($i, self::NEAR) + 1 + self::NEAR));
            $reels = $films || preg_match(self::FILMS_NEAR, $near) === 1 || self::namesReels($near);
            [$new, $mended] = self::inText($text, $coin, $reels, $own);
            if ($mended === []) {
                continue;
            }
            $count += count($mended);
            $lines[$i]['text'] = $new;
            $lines[$i]['mended'] = $mended;
            $words = self::inWords($lines[$i]['words'] ?? [], $new, $coin, $reels, $own);
            if ($words !== null) {
                $lines[$i]['words'] = $words;
            } elseif (HindiLines::isUnsure($lines[$i])) {
                $lines[$i] = HindiLines::markedAgain($lines[$i], $lines[$i]['words']);
            } else {
                unset($lines[$i]['words']);
            }
        }

        return [$lines, $count];
    }

    /**
     * What an engine wrote where a line was mended, for the page: "7,500 reals".
     *
     * @param  array<string, mixed>  $line
     * @return list<Mended>
     */
    public static function mendedIn(array $line): array
    {
        return array_values(array_filter((array) ($line['mended'] ?? []), fn (mixed $m): bool => is_array($m) && is_string($m['heard'] ?? null) && is_string($m['shown'] ?? null)));
    }

    /**
     * A mended line as the engine wrote it, for the search; null when nothing in it was mended.
     *
     * @param  array<string, mixed>  $line
     */
    public static function heardLine(array $line): ?string
    {
        $mended = self::mendedIn($line);

        return $mended === [] ? null : strtr(self::text($line), array_column($mended, 'heard', 'shown'));
    }

    /**
     * What a second engine heard, with the prices that were mended in [$lines] written the same way, so that two engines which
     * both wrote "7,500 reals" do not disagree. Only for comparing: what it wrote is shown as it is.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public static function asMended(string $heard, array $lines): string
    {
        $mended = array_merge(...array_map(self::mendedIn(...), array_values($lines)));
        if ($mended === []) {
            return $heard;
        }
        $coin = rtrim((string) preg_replace('/^.*[\s-]/su', '', $mended[0]['shown']), 's');
        $first = implode("\n", array_map(self::text(...), $lines));
        // By the same rule as the first engine's own words, also where the two heard another number.
        [$text] = self::inText($heard, $coin, preg_match(self::FILMS, $first."\n".$heard) === 1, '');
        // And "7,500 reels" where the first engine wrote "7,500 reals", unless it speaks of so many reels as well.
        $number = fn (string $price): string => preg_match(self::PRICE, $price, $m) === 1 ? mb_strtolower(str_replace(',', '', $m['number'])) : '';
        preg_match_all(self::PRICE, $first, $reels);
        $prices = array_diff(array_map(fn (array $m): string => $number($m['heard']), $mended), array_map($number, $reels[0]));

        return (string) preg_replace_callback(self::PRICE, fn (array $m): string => in_array($number($m[0]), $prices, true)
            ? $m['number'].($m['many'] !== '' ? $m['gap'].$coin.'s' : '-'.$coin) : $m[0], $text);
    }

    /**
     * Riyal or rial, or null when nothing may be changed.
     *
     * @param  list<array<string, mixed>>  $lines
     */
    private static function coin(string $call, array $lines): ?string
    {
        if (preg_match(self::BRAZIL, $call) === 1 || preg_match(self::PORTUGUESE, $call) === 1 || in_array('pt', array_column($lines, 'language'), true)) {
            return null;
        }

        if (preg_match(self::OMAN, $call) !== 1) {
            return 'riyal';
        }

        return preg_match(self::RIYAL, $call) === 1 ? null : 'rial';
    }

    /** @return array{0: string, 1: list<Mended>} */
    private static function inText(string $text, string $coin, bool $reels, string $own): array
    {
        $mended = [];
        $new = preg_replace_callback(self::PRICE, function (array $m) use ($text, $coin, $reels, $own, &$mended): string {
            [$all, $at] = $m[0];
            $number = $m['number'][0];
            $many = (string) ($m['many'][0] ?? '');
            $word = $many !== '' ? $many : $m['one'][0];
            $before = substr($text, 0, $at);
            $after = substr($text, $at + strlen($all));
            // The whole number, for the note and for how much it is: "two hundred reals", not "hundred reals".
            $earlier = preg_match('/'.self::EARLIER.'(?='.preg_quote($number, '/').'$)/iu', $before.$number, $e) === 1 ? $e[0] : '';
            $isReel = mb_strtolower(rtrim($word, 'sS')) === 'reel';
            if (preg_match(self::OTHER_MONEY, $before) === 1 || preg_match('/(?<!\p{L})'.$word.'(?!\p{L})/iu', $own) === 1
                // "12 Reels" is the name of a thing, "60 reels of cable" are reels.
                || ($isReel && ($reels || preg_match('/^\p{Lu}/u', $word) === 1 || preg_match('/^\h+of\b/iu', $after) === 1
                    || ($many === '' ? preg_match(self::BEFORE_A_COST, $after) !== 1 : ! self::isPrice(substr($before, 0, strlen($before) - strlen($earlier)), $earlier.$number, $after))
                    || preg_match(self::BEFORE_A_DAY, $before) === 1 || (preg_match('/^(?:19|20)\d\d$/', $number) === 1 && preg_match(self::BEFORE_A_YEAR, $before) === 1)))) {
                return $all;
            }
            $shown = $number.($many !== '' ? $m['gap'][0].$coin.'s' : '-'.$coin);
            $mended[] = ['heard' => $earlier.$all, 'shown' => $earlier.$shown];

            return $shown;
        }, $text, flags: PREG_OFFSET_CAPTURE);

        return $new === null ? [$text, []] : [$new, $mended];
    }

    /**
     * The words of a line with their times, as the line reads now; null when they do not fit it (then the line goes without).
     *
     * @return list<array<string, mixed>>|null
     */
    private static function inWords(mixed $words, string $line, string $coin, bool $reels, string $own): ?array
    {
        if (! is_array($words) || $words === []) {
            return [];
        }
        [$text] = self::inText(implode(' ', array_map(self::text(...), $words)), $coin, $reels, $own);
        $new = explode(' ', $text);
        if (count($new) !== count($words) || preg_replace('/\s+/u', '', $text) !== preg_replace('/\s+/u', '', $line)) {
            return null;
        }

        return array_map(fn (array $word, string $now): array => [...$word, 'text' => $now], array_values($words), $new);
    }

    /** Whether [$number] reels are money: 1,000 or more, in digits or in words, and beside a word of a price (`late_money`). */
    private static function isPrice(string $before, string $number, string $after): bool
    {
        $late = Book::data()['units']['late_money'];
        if (preg_match('/(?:thousand|million|billion|lakhs?|crores?|\d\h?[km])(?!\p{L})/iu', $number) !== 1 && (float) str_replace(',', '', $number) < $late['from']
            || preg_match(self::FILMS_DO, $after) === 1) {
            return false;
        }
        $any = fn (string $list): string => '(?:'.implode('|', array_map(fn (string $word): string => preg_quote($word, '/'), $late[$list])).')';
        $between = '(?:'.$any('price_between').'\h+)*';

        return preg_match('/(?<!\p{L})'.$any('price_before').'\h+'.$between.'$/iu', $before) === 1
            || preg_match('/^\h+'.$between.$any('price_behind').'(?!\p{L})/iu', $after) === 1
            || preg_match(self::SOLD_FOR, $before) === 1 || preg_match(self::OR_SELLS, $after) === 1;
    }

    /** Whether "reel" or "reels" stands in [$text] without a number before it: then somebody really speaks of reels. */
    private static function namesReels(string $text): bool
    {
        return preg_match('/(?<!\p{L})reels?(?!\p{L})/iu', (string) preg_replace(self::PRICE, ' ', $text)) === 1;
    }

    /** What a project says about itself: its name and texts, its word list, its people and its glossary. */
    private static function project(Client $client): string
    {
        return implode("\n", [$client->name, $client->description, $client->notes, ...$client->keytermList(), ...SttManager::learnedTerms($client)]);
    }

    /** @param  array<string, mixed>  $line */
    private static function text(array $line): string
    {
        return (string) ($line['text'] ?? '');
    }
}
