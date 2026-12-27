<?php

declare(strict_types=1);

namespace App\Services\Madad\Papers;

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageDay;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Signing\Between;
use App\Services\Madad\Signing\Handwriting;
use App\Services\Madad\Signing\Signature;
use App\Services\Madad\Signing\Signatures;
use App\Support\ServerNames;
use Closure;
use DateTimeImmutable;
use DateTimeZone;
use IntlDateFormatter;
use Locale;
use Throwable;

/**
 * What stands in the file of a page after a call, for the PDF and for Word: the lines of the page itself (PageLook), in the same
 * order and in every language of the page, and under them who sent it, who said yes and when, and how to check the file.
 *
 * Of a page that is not agreed it says only that: what one of several people answered is shown to nobody else.
 *
 * An agreement that both signed has both signatures under its lines, and a longer proof: how each of them was known, from which
 * internet address, and the fingerprint of the text. Those stand in the PDF alone, never in the Word file.
 *
 * @phpstan-type Row array{who: string, about: string, says: string, small: list<string>}
 * @phpstan-type Group array{group: string, title: array<string, string>, lines: list<array<string, Row>>}
 */
final readonly class PaperText
{
    private const RIGHT_TO_LEFT = ['ar', 'ur'];

    /**
     * @param  non-empty-list<string>  $languages  the first one is that of the last lines
     * @param  array<string, string>  $kind  "Confirmed summary · Version 2"
     * @param  array<string, string>  $title
     * @param  array<string, string>  $call
     * @param  list<Group>  $groups
     * @param  array<string, string>  $proofTitle
     * @param  list<array{0: string, 1: string}>  $proof
     * @param  array<string, string>  $wordNote
     * @param  string  $code  the short form of the page's fingerprint
     * @param  int  $at  when the last press was made that the file knows of
     * @param  array<string, string>  $between  who an agreement is between, in each language; empty for a summary
     * @param  list<array{name: string, at: string, hand: Handwriting}>  $hands  the signatures of an agreement that is signed
     * @param  list<array{0: string, 1: string}>  $proofInPdf
     */
    private function __construct(
        public array $languages,
        public bool $isAgreed,
        public int $version,
        public array $kind,
        public array $title,
        public array $call,
        public array $groups,
        public array $proofTitle,
        public array $proof,
        public string $foot,
        public string $pages,
        public array $wordNote,
        public string $code,
        public int $at,
        public array $between,
        public array $hands,
        public array $proofInPdf,
    ) {}

    /** @param  string  $zone  of the page's owner, for a page that names none */
    public static function of(Page $page, string $zone): self
    {
        $body = $page->body();
        $isAgreed = self::isAgreed($page);
        $languages = self::languages($page);
        // Its owner reads it here, so a question names the person it is for.
        $looks = array_combine($languages, array_map(static fn (string $lang): PageLook => new PageLook($page, $page->owner, $lang), $languages));
        $in = static fn (Closure $of): array => array_combine($languages, array_map($of, $languages));
        $events = $page->events();
        $first = $languages[0];
        $code = self::code($page->fingerprint());
        [$between, $groups] = self::between(self::groups($looks));
        $signatures = $isAgreed ? Signatures::of($page) : [];
        $from = Signatures::sourceVersion($signatures);
        $proof = $isAgreed ? self::proof($page, $zone, $first, $code) : self::notYet($page, $zone, $first);

        return new self(
            $languages,
            $isAgreed,
            $page->version(),
            $in(static fn (string $lang): string => self::kind($page, $isAgreed, $lang).' · '.str_replace(':version', (string) $page->version(), self::shared($lang)['version'])),
            $in(static fn (string $lang): string => $looks[$lang]->title()),
            $in(static fn (string $lang): string => str_replace(':when', self::call($body['call'] ?? [], $lang), self::shared($lang)['when'])),
            $groups,
            $in(static fn (string $lang): string => self::words($lang)[$isAgreed ? 'proof' : self::missing($page)]),
            $proof,
            self::foot($page, $languages, $isAgreed, $from),
            self::words($first)['page'],
            $in(static fn (string $lang): string => self::words($lang)[$page->kind === Kind::Confirm ? 'word_note' : 'word_note_sign']),
            $code,
            $events === [] ? 0 : $events[count($events) - 1]['at'],
            $between,
            array_values(array_map(static fn (Signature $one): array => ['name' => $one->name, 'at' => self::stamp($one->at, self::zoneOf($one, $page, $zone), $first), 'hand' => $one->hand], $signatures)),
            $signatures === [] ? $proof : self::proofOfSignatures($page, $zone, $first, $signatures, $from, $proof),
        );
    }

    /** Whether a file of [$page] may say so: everybody said yes or signed, and no signature was changed or is gone. */
    public static function isAgreed(Page $page): bool
    {
        return $page->state()->isAgreed() && Signatures::areWhole($page);
    }

    /** "agreed-page-v2-7F3K-Q9TA.pdf": which one it is, and nothing of what stands in it. */
    public static function fileName(Page $page, string $ending): string
    {
        $isAgreed = self::isAgreed($page);
        $name = match ($page->kind) {
            Kind::Confirm => $isAgreed ? 'agreed-page' : 'page',
            Kind::Agreement => $isAgreed ? 'signed-agreement' : 'agreement',
        };

        return "{$name}-v{$page->version()}-".self::code($page->fingerprint()).'.'.$ending;
    }

    /** "7F3K-Q9TA": the first 40 bits of a fingerprint, in letters nobody mixes up on paper. */
    public static function code(string $fingerprint): string
    {
        $bits = implode('', array_map(static fn (string $byte): string => sprintf('%08b', ord($byte)), str_split((string) hex2bin(substr($fingerprint, 0, 10)))));
        $code = implode('', array_map(static fn (string $five): string => '0123456789ABCDEFGHJKMNPQRSTVWXYZ'[(int) bindec($five)], str_split($bits, 5)));

        return substr($code, 0, 4).'-'.substr($code, 4);
    }

    public static function isRightToLeft(string $lang): bool
    {
        return in_array($lang, self::RIGHT_TO_LEFT, true);
    }

    /** @return array<string, string> the words of files in [$lang] */
    public static function words(string $lang): array
    {
        static $all = null;
        $all ??= require resource_path('views/papers/words.php');

        return $all[$lang] ?? $all['en'];
    }

    /** The address of the page that checks a file, as people type it. */
    public static function checkAddress(): string
    {
        return (string) preg_replace('~^https?://~', '', ServerNames::onMain(static fn (): string => route('papers.check')));
    }

    /** @return non-empty-list<string> the languages of the page: those of its title, else those of its owner's name */
    public static function languages(Page $page): array
    {
        $body = $page->body();
        $has = $body['title'] ?? array_column($body['people'], 'name', 'id')[$page->owner];

        return array_values(array_filter(['en', 'ar', 'ur'], static fn (string $lang): bool => isset($has[$lang]))) ?: ['en'];
    }

    // ---- Inside -------------------------------------------------------------------------------------------------------

    private static function kind(Page $page, bool $isAgreed, string $lang): string
    {
        return $isAgreed ? self::words($lang)[$page->kind === Kind::Confirm ? 'confirmed' : 'signed'] : self::shared($lang)[$page->kind === Kind::Confirm ? 'summary' : 'to_sign'];
    }

    /**
     * The groups of the page with the same line of each language side by side.
     *
     * @param  non-empty-array<string, PageLook>  $looks
     * @return list<Group>
     */
    private static function groups(array $looks): array
    {
        $all = array_map(static fn (PageLook $look): array => Between::first($look->groups()), $looks);
        $groups = [];
        foreach ($all[array_key_first($all)] as $n => $group) {
            $lines = [];
            foreach (array_keys($group['lines']) as $line) {
                $lines[] = array_combine(array_keys($all), array_map(static fn (string $lang, array $groups): array => self::row($groups[$n]['lines'][$line], $lang), array_keys($all), $all));
            }
            $groups[] = ['group' => $group['group'], 'title' => array_map(static fn (array $groups): string => $groups[$n]['title'], $all), 'lines' => $lines];
        }

        return $groups;
    }

    /**
     * The line that says who an agreement is between stands under its title, and not among the others.
     *
     * @param  list<Group>  $groups
     * @return array{0: array<string, string>, 1: list<Group>}
     */
    private static function between(array $groups): array
    {
        $isFirst = ($groups[0]['group'] ?? null) === Between::GROUP;

        return $isFirst ? [array_map(static fn (array $row): string => $row['says'], $groups[0]['lines'][0]), array_slice($groups, 1)] : [[], $groups];
    }

    /**
     * One line with everything that the page shows of it, in its order.
     *
     * @param  array{who: string, about: string, says: string, more: string, note: string, added: bool, offered: list<string>}  $line
     * @return Row
     */
    private static function row(array $line, string $lang): array
    {
        $small = [$line['more'], $line['note'], $line['added'] ? self::shared($lang)['added'] : '', implode(' · ', $line['offered'])];

        return ['who' => $line['who'], 'about' => $line['about'], 'says' => $line['says'], 'small' => array_values(array_filter($small, static fn (string $one): bool => $one !== ''))];
    }

    /** @return list<array{0: string, 1: string}> who did what and when, and how to check the file */
    private static function proof(Page $page, string $zone, string $lang, string $code): array
    {
        $proof = [self::sent($page, $zone, $lang)];
        // The owner signs an agreement before it is sent.
        $signed = $page->kind === Kind::Agreement ? $page->answerOf($page->owner) : null;
        if ($signed !== null) {
            array_unshift($proof, [self::name($page, $page->owner, $lang), self::did('has_signed', $signed, self::zones($page, $zone)[0], $lang)]);
        }
        foreach ($page->others as $person) {
            $proof[] = [self::name($page, $person, $lang), self::yes($page, $person, $zone, $lang)];
        }

        return [...$proof, [self::words($lang)['check_it'], self::apart(self::checkAddress(), $lang).' · '.str_replace(':code', self::apart($code, $lang), self::words($lang)['code'])]];
    }

    /**
     * The proof under two signatures: what the agreement was made from, how each of them was known and from which internet address,
     * when it was sent, and the whole fingerprint of the text that they signed. When each signed stands under their signature.
     *
     * @param  array<string, Signature>  $signatures
     * @param  list<array{0: string, 1: string}>  $proof  that of the Word file: its last line says how to check the file
     * @return list<array{0: string, 1: string}>
     */
    private static function proofOfSignatures(Page $page, string $zone, string $lang, array $signatures, ?int $from, array $proof): array
    {
        $words = self::words($lang);
        $rows = $from === null ? [] : [[$words['made_from'], str_replace(':version', (string) $from, $words['made_from_text'])]];
        foreach ($signatures as $one) {
            $how = $one->how === 'code' ? str_replace(':address', self::apart((string) $one->to, $lang), $words['how_code']) : $words['how_in'];
            $rows[] = [$one->name, $how.($one->ip === null ? '' : ' · '.str_replace(':net', self::apart($one->ip, $lang), $words['net']))];
        }

        return [...$rows, self::sent($page, $zone, $lang), [$words['print'], self::apart($page->fingerprint(), $lang)], [$words['sealed'], $words['sealed_text']], $proof[count($proof) - 1]];
    }

    private static function zoneOf(Signature $signature, Page $page, string $zone): DateTimeZone
    {
        return self::zones($page, $zone)[$signature->person === $page->owner ? 0 : 1];
    }

    /** @return list<array{0: string, 1: string}> */
    private static function notYet(Page $page, string $zone, string $lang): array
    {
        return [self::sent($page, $zone, $lang), ['', self::words($lang)[self::missing($page).'_text']]];
    }

    /** What a page has not that is not agreed: a yes, a signature, or one that can be read. */
    private static function missing(Page $page): string
    {
        return $page->kind === Kind::Confirm ? 'not_yet' : (Signatures::areWhole($page) ? 'not_signed' : 'not_whole');
    }

    /** @return array{0: string, 1: string} */
    private static function sent(Page $page, string $zone, string $lang): array
    {
        $sent = array_find(array_reverse($page->events()), static fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $page->version());

        return [self::name($page, $page->owner, $lang), str_replace([':version', ':at'], [(string) $page->version(), $sent === null ? '' : self::stamp($sent['at'], self::zones($page, $zone)[0], $lang)], self::words($lang)['sent'])];
    }

    /** How [$person] said yes: on this version, or with the changes they asked for, which stand in it now. */
    private static function yes(Page $page, string $person, string $zone, string $lang): string
    {
        $answer = $page->answerOf($person);
        $event = $answer ?? array_find(array_reverse($page->events()), static fn (array $event): bool => $event['what'] === 'changes' && $event['who'] === $person && $event['version'] === $page->version() - 1);

        return self::did(match ($answer['what'] ?? null) {
            'yes' => 'said_yes',
            'signed' => 'has_signed',
            default => 'asked',
        }, $event, self::zones($page, $zone)[1], $lang);
    }

    /** @param  array{at: int, data: array<string, mixed>}|null  $event */
    private static function did(string $what, ?array $event, DateTimeZone $zone, string $lang): string
    {
        $says = str_replace(':at', $event === null ? '' : self::stamp($event['at'], $zone, $lang), self::words($lang)[$what]);

        // The name last: it is somebody's own words, and nothing in them is a place for ours.
        return str_replace(':signed', self::apart((string) ($event['data']['name'] ?? ''), $lang), $says);
    }

    /** @param  non-empty-list<string>  $languages */
    private static function foot(Page $page, array $languages, bool $isAgreed, ?int $from): string
    {
        $words = self::words($languages[0]);
        $foot = $from !== null ? str_replace(':version', (string) $from, $words['by_signed']) : $words[$isAgreed ? (count($page->others) === 1 ? 'by_both' : 'by_all') : 'by_none'];
        if (count($languages) !== 2 || ! self::saysAllIn($page->body(), $languages)) {
            return $foot;
        }

        return $foot.' '.str_replace(':languages', implode($words['and'], array_map(static fn (string $lang): string => (string) Locale::getDisplayLanguage($lang, $languages[0]), $languages)), $words['same']);
    }

    /**
     * Whether each line has its words in each language. One that has not shows the words it has, so nobody may say they are the same.
     *
     * @param  array<string, mixed>  $body
     * @param  list<string>  $languages
     */
    private static function saysAllIn(array $body, array $languages): bool
    {
        return array_all($body['points'], static fn (array $line): bool => array_all(array_intersect_key($line, ['label' => 0, 'text' => 0, 'note' => 0]), static fn (array $words): bool => array_diff($languages, array_keys($words)) === []));
    }

    private static function name(Page $page, string $person, string $lang): string
    {
        $name = array_column($page->body()['people'], 'name', 'id')[$person];

        return $name[$lang] ?? $name['en'] ?? array_values($name)[0];
    }

    /**
     * "Tuesday 5 January 2027, 11:00 AM in Riyadh, 8:00 AM in London": the clock of both sides, because the file is for both.
     *
     * @param  array<string, string>  $call
     */
    private static function call(array $call, string $lang): string
    {
        [$day, $time, $zone] = [(string) ($call['day'] ?? ''), (string) ($call['time'] ?? ''), self::zone($call['zone'] ?? null)];
        if ($day === '' || $time === '' || $zone === null) {
            return implode(self::comma($lang), array_filter([$day === '' ? '' : PageDay::write($day, $lang), $time === '' ? '' : self::clock($time, $lang)]));
        }
        $at = new DateTimeImmutable("{$day} {$time}", $zone);
        $other = self::zone($call['other_zone'] ?? null);
        $isSame = $other === null || $other->getOffset($at) === $zone->getOffset($at) && self::city($other, $at, $lang) === self::city($zone, $at, $lang);

        return self::moment($at->getTimestamp(), $zone, $lang).($isSame ? '' : self::comma($lang).self::moment($at->getTimestamp(), $other, $lang, unlessOn: $day));
    }

    /** @return array{0: DateTimeZone, 1: DateTimeZone} the clock of the owner and that of the other side */
    private static function zones(Page $page, string $zone): array
    {
        $call = $page->body()['call'] ?? [];
        $owner = self::zone($call['zone'] ?? null) ?? self::zone($zone) ?? new DateTimeZone('UTC');

        return [$owner, self::zone($call['other_zone'] ?? null) ?? $owner];
    }

    /** "Tuesday 5 January 2027, 2:55 PM in Riyadh", without the day when it is [$unlessOn]. */
    private static function moment(int $at, DateTimeZone $zone, string $lang, string $unlessOn = ''): string
    {
        $day = (new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d');

        return ($day === $unlessOn ? '' : PageDay::write($day, $lang).self::comma($lang)).self::hour($at, $zone, $lang);
    }

    /** "5 January 2027, 2:55 PM in Riyadh": a line of the proof has no room for the day of the week. */
    private static function stamp(int $at, DateTimeZone $zone, string $lang): string
    {
        $day = PageDay::write((new DateTimeImmutable('@'.$at))->setTimezone($zone)->format('Y-m-d'), $lang);

        return substr($day, (int) strpos($day, ' ') + 1).self::comma($lang).self::hour($at, $zone, $lang);
    }

    /** "2:55 PM in Riyadh" */
    private static function hour(int $at, DateTimeZone $zone, string $lang): string
    {
        $local = (new DateTimeImmutable('@'.$at))->setTimezone($zone);

        return str_replace([':time', ':city'], [self::clock($local->format('H:i'), $lang), self::city($zone, $local, $lang)], self::shared($lang)['in_city']);
    }

    /** "2:55 PM" */
    private static function clock(string $time, string $lang): string
    {
        [$hour, $minute] = array_map(intval(...), explode(':', $time));

        return self::apart(sprintf('%d:%02d %s', ($hour + 11) % 12 + 1, $minute, self::shared($lang)[$hour < 12 ? 'am' : 'pm']), $lang);
    }

    /** "London", and "GMT+3" for a zone that is no city. */
    private static function city(DateTimeZone $zone, DateTimeImmutable $at, string $lang): string
    {
        $isCity = str_contains($zone->getName(), '/') && ! str_starts_with($zone->getName(), 'Etc/');

        return self::apart((string) (new IntlDateFormatter($lang, IntlDateFormatter::NONE, IntlDateFormatter::NONE, $zone->getName(), IntlDateFormatter::GREGORIAN, $isCity ? 'VVV' : 'O'))->format($at), $lang);
    }

    private static function zone(mixed $name): ?DateTimeZone
    {
        try {
            return is_string($name) && $name !== '' ? new DateTimeZone($name) : null;
        } catch (Throwable) {
            return null; // no zone we know: then no city is named
        }
    }

    private static function comma(string $lang): string
    {
        return self::isRightToLeft($lang) ? '، ' : ', ';
    }

    /** As on the page: a number, a name or an address inside a line from right to left keeps its own direction. */
    private static function apart(string $text, string $lang): string
    {
        return self::isRightToLeft($lang) && $text !== '' ? "\u{2068}{$text}\u{2069}" : $text;
    }

    /** @return array<string, string> the words that the file shares with the page */
    private static function shared(string $lang): array
    {
        static $all = null;
        $all ??= require resource_path('views/agreement/words.php');

        return $all[$lang] ?? $all['en'];
    }
}
