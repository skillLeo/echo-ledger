<?php

declare(strict_types=1);

namespace App\Services\Madad\Pack;

use App\Enums\SourceApp;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Services\Madad\Agreed\AgreedPage;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Titles\GenericTitles;
use App\Stt\KeytermPolicy;

/**
 * The people, companies and products of one project, for the engines that write down a call. Never a name with a number
 * in it, also not as a word: an engine that waits for "fifty" hears it.
 *
 * An engine takes only so many, so they stand in the order in which they are likely to be said: the people of the file, who
 * spoke in its last calls, whom an open promise names, the people it remembers, its vocabulary. The person's own rules move no
 * name: the order would tell that there is one. A name that our user added in a call ("Add this name") stands right behind the
 * first of them, in that call and in every later one: some engines take only ten.
 * The words of a page that both sides said yes to stand last: its prices and its days never (an engine that waits for the old
 * price hears it where the new one is said).
 *
 * The title of the file is not among them, not even a part of it: people note there what they think ("Dismissal of Omar",
 * "Noura · my sister"), and no code can tell that from the name of a company.
 *
 * A contact of the file is marked: nobody else in here is known to be the other side of a call.
 *
 * @phpstan-type Name array{id: string, kind: string, contact?: true, en?: string, ar?: string, ur?: string}
 */
final class PackNames
{
    /** The kinds of the number reader that are a number. */
    private const NUMBERS = ['amount', 'number', 'percent', 'duration', 'date', 'time', 'code'];

    /** So many contacts stand at the head. A project with more has a list of people, and most of them are not in the call. */
    private const FIRST_CONTACTS = 20;

    /** So many of the names that our user added in a call stand near the front, the newest first, behind so many others. */
    private const ADDED = 5;

    /** Who spoke in so many of the last calls stands before the others. */
    private const LAST_CALLS = 3;

    /** The words of agreed pages: so many, and each a name of so many words at most. A sentence is none. */
    private const PAGE_WORDS = 20;

    private const WORDS_OF_ONE = 3;

    /** Where a name of these comes from the title of a window or of a calendar entry, it is that of the meeting ("Weekly sync"). */
    private const TITLES = ['window_title', 'calendar'];

    /** But the window of a chat carries the name of the person. */
    private const CHATS = [SourceApp::WhatsApp, SourceApp::WhatsAppBusiness, SourceApp::WhatsAppWeb];

    /**
     * @param  list<array{id: string, names: array<string, string>, ...}>  $people  topics of the kind person, with their names
     * @param  array<string, array<string, string>>  $forms  names in the other alphabets, by NameForms::idOf
     * @param  list<string>  $promised  what open promises are about, in any language
     * @param  list<AgreedPage>  $agreed  the pages that both sides said yes to, the newest first
     * @return list<Name> what was typed stands first in each, then the same name in the other alphabets
     */
    public static function of(Client $file, array $people, array $forms = [], array $promised = [], array $agreed = []): array
    {
        $contacts = array_map(static function ($contact): ?array {
            $name = self::name("n-c{$contact->id}", 'person', $contact->name, $contact->language);

            return $name === null ? null : ['id' => $name['id'], 'kind' => $name['kind'], 'contact' => true, ...$name];
        }, $file->contacts()->orderBy('id')->get()->all());
        $names = [
            ...array_slice($contacts, 0, self::FIRST_CONTACTS),
            ...self::numbered('n-l', self::spoke($file)),
            ...self::onPages($agreed, 'person'),
        ];
        $later = [
            ...array_map(static fn (array $topic): array => ['id' => "n-{$topic['id']}", 'kind' => 'person', ...array_filter($topic['names'], self::isSafe(...))], $people),
            ...array_slice($contacts, self::FIRST_CONTACTS),
            ...self::numbered('n-s', array_values($file->speaker_names ?? [])),
            ...array_map(static fn ($term): ?array => self::name("n-k{$term->id}", 'product', $term->term), $file->keyterms()->orderBy('id')->get()->all()),
            ...self::onPages($agreed, 'product'),
        ];
        $said = array_map(self::plain(...), $promised);
        $isPromised = static fn (?array $name): bool => array_filter(self::words($name ?? []), static fn (string $word): bool => array_filter($said, static fn (string $text): bool => str_contains($text, self::plain($word))) !== []) !== [];

        return self::addedAhead($file, self::once([...$names, ...array_filter($later, $isPromised), ...$later], $forms));
    }

    /**
     * A name that was added in a call and is a contact too stays that contact, it only stands further ahead.
     *
     * @param  list<Name>  $all
     * @return list<Name>
     */
    private static function addedAhead(Client $file, array $all): array
    {
        $ahead = [];
        foreach ($file->keyterms()->whereNotNull('added_in_call_at')->latest('added_in_call_at')->latest('id')->limit(self::ADDED)->get() as $term) {
            $words = self::folded(self::name('', 'product', $term->term) ?? []);
            $place = array_find_key($all, static fn (array $name): bool => array_intersect($words, self::folded($name)) !== []);
            $ahead += $place === null ? [] : [$place => $all[$place]];
        }
        $others = array_values(array_diff_key($all, $ahead));

        return [...array_slice($others, 0, self::ADDED), ...array_values($ahead), ...array_slice($others, self::ADDED)];
    }

    /**
     * Each name once, at its first place, with every alphabet it is known in.
     *
     * @param  array<array-key, Name|null>  $names
     * @param  array<string, array<string, string>>  $forms
     * @return list<Name>
     */
    private static function once(array $names, array $forms): array
    {
        $kept = $places = [];
        foreach ($names as $name) {
            $words = self::words($name ?? []);
            if ($name === null || $words === []) {
                continue;
            }
            $name += $forms[NameForms::idOf(self::typed($name))] ?? [];
            $words = self::folded($name);
            $there = array_unique(array_values(array_intersect_key($places, array_flip($words))));
            sort($there);
            // "Khalid" and "خالد" stood there as two contacts: a name in both alphabets shows that they are one. "Khaled" stays
            // beside "Khalid", though both are "خالد": each is how somebody writes it.
            $at = null;
            foreach ($there as $other) {
                $both = self::folded($kept[$other]);
                if (array_diff_assoc(array_intersect_key($both, $words), $words) !== []) {
                    continue;
                }
                $name = $at === null ? $kept[$other] + $name : $name + $kept[$other];
                $words += $both;
                unset($kept[$other]);
                $at ??= $other;
                $places = array_map(static fn (int $place): int => $place === $other ? $at : $place, $places);
            }
            if ($at !== null || array_diff_key(array_flip($words), $places) !== []) {
                $at ??= count($places);
                $kept[$at] = $name;
                $places += array_fill_keys(array_values($words), $at);
            }
        }
        ksort($kept);

        return array_values($kept);
    }

    /**
     * @param  array<string, string|true>  $name
     * @return array<string, string> its words by language, as they are compared
     */
    private static function folded(array $name): array
    {
        return array_map(static fn (string $word): string => Text::fold($word, KeyFacts::guessLang($word)), self::words($name));
    }

    /**
     * Who spoke in the last calls of the project, the newest first, as far as they have a name.
     *
     * @return list<string>
     */
    private static function spoke(Client $file): array
    {
        $calls = CaptureSession::acrossPeople()->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])
            ->latest('started_at')->limit(self::LAST_CALLS)->get(['id', 'caller_name', 'caller_source', 'source_app', 'speaker_names']);
        $names = $calls->flatMap(static fn (CaptureSession $call): array => [
            in_array($call->caller_source, self::TITLES, true) && ! ($call->caller_source === 'window_title' && in_array($call->source_app, self::CHATS, true)) ? null : $call->caller_name,
            ...array_values($call->speaker_names ?? []),
        ])->all();

        return array_values(array_filter($names, static fn (mixed $name): bool => is_string($name) && ! GenericTitles::namesNobody(trim($name))));
    }

    /**
     * @param  list<mixed>  $names
     * @return list<Name|null>
     */
    private static function numbered(string $id, array $names): array
    {
        return array_map(static fn (int $n, mixed $name): ?array => self::name($id.$n, 'person', $name), array_keys($names), $names);
    }

    /**
     * Who said yes to these pages, or what their lines are about, as the page writes it. Nothing with a number, a day or a price in it.
     *
     * @param  list<AgreedPage>  $agreed
     * @return list<Name>
     */
    private static function onPages(array $agreed, string $kind): array
    {
        $names = [];
        foreach ($agreed as $page) {
            array_push($names, ...($kind === 'person' ? $page->people() : $page->things()));
        }
        $isName = static fn (string $text): bool => $kind === 'person' ? self::isSafe($text) : self::isSafe($text) && KeyFacts::read($text) === [] && count(preg_split('/\s+/u', trim($text)) ?: []) <= self::WORDS_OF_ONE;
        $safe = array_map(static fn (array $words): array => array_filter(array_map(static fn (string $text): string => KeytermPolicy::sanitize([$kind === 'person' ? self::withoutNote($text) : $text])[0] ?? '', $words),
            static fn (string $text): bool => $text !== '' && $isName($text)), $names);
        $safe = array_slice(array_values(array_unique(array_filter($safe), SORT_REGULAR)), 0, self::PAGE_WORDS);

        $id = $kind === 'person' ? 'n-yes' : 'n-page';

        return array_map(static fn (int $n, array $words): array => array_filter(['id' => $id.$n, 'kind' => $kind, 'en' => $words['en'] ?? null, 'ar' => $words['ar'] ?? null, 'ur' => $words['ur'] ?? null],
            static fn (?string $part): bool => $part !== null), array_keys($safe), $safe);
    }

    /** A name without what somebody wrote behind it: "Bilal, owes us money", "Khalid - do not trust him", "Noura (sister)". */
    public static function withoutNote(string $name): string
    {
        return trim((preg_split('/\s+[·|–—-]\s+|[,،;؛:(\[{<]/u', trim($name), 2) ?: [''])[0]);
    }

    /** @return Name|null */
    private static function name(string $id, string $kind, mixed $text, ?string $language = null): ?array
    {
        $text = is_string($text) ? ($kind === 'person' ? self::withoutNote($text) : $text) : '';
        $text = KeytermPolicy::sanitize([$text])[0] ?? '';
        if ($text === '' || ! self::isSafe($text)) {
            return null;
        }
        $script = preg_match('/\p{Arabic}/u', $text) !== 1 ? 'en' : ($language === 'ur' || KeyFacts::guessLang($text) === 'ur' ? 'ur' : 'ar');

        return ['id' => $id, 'kind' => $kind, $script => $text];
    }

    /**
     * @param  array<string, string|true>  $name
     * @return array<string, string> by language, what was typed first
     */
    public static function words(array $name): array
    {
        return array_filter(array_diff_key($name, ['id' => 0, 'kind' => 0, 'contact' => 0]), is_string(...));
    }

    /** @param  array<string, string|true>  $name */
    public static function typed(array $name): string
    {
        return (string) (array_values(self::words($name))[0] ?? '');
    }

    /** [$text] with a space around each word, to look for a whole name in it. */
    private static function plain(string $text): string
    {
        return ' '.trim((string) preg_replace('/[^\p{L}\p{M}]+/u', ' ', Text::fold($text, KeyFacts::guessLang($text)))).' ';
    }

    /** Of a person or of a page: nobody says it in a call, and it tells an engine who somebody is. */
    public static function isAddress(string $text): bool
    {
        return preg_match('~@|://|\bwww\.~i', $text) === 1;
    }

    /** No number, and no address. */
    public static function isSafe(string $name): bool
    {
        return preg_match('/\p{N}/u', $name) !== 1 && ! self::isAddress($name)
            && array_filter(KeyFacts::read($name), static fn ($fact): bool => in_array($fact->kind, self::NUMBERS, true)) === [];
    }
}
