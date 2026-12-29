<?php

declare(strict_types=1);

namespace App\Services\Madad\Shown;

use App\Enums\SourceApp;
use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\People;
use App\Services\Madad\Signing\SignSwitch;
use App\Services\Madad\Where;
use App\Services\SettingsRepository;
use App\Services\TranscriptExporter;

/**
 * People & projects for the website: what the addresses for the apps answer (People, Where), in words. It asks nothing else
 * and adds nothing: what cannot be read or has no proof is left out, what is not sure is never called agreed. The computer
 * does the same with the same answers (desktop/src/v2/people/answers.ts). Names, quotes and values go onto the page only.
 *
 * What a program read and nobody looked at ("checked": false) has a `look`: the page says "Not checked yet" at the value itself,
 * and with it the way to answer it. A line without one is never made of such a fact.
 *
 * @phpstan-type Words array{text: string, lang: string, dir: 'ltr'|'rtl'}
 * @phpstan-type Opens array{recording: string, ms: int, hear: bool}|array{file: string, page: int|null}
 * @phpstan-type Look array{id: string, about: string, opens: Opens|null}
 * @phpstan-type TwoWays array{id: string, at: string|null, topic: Words, asks: string, choices: array{first: array{label: string|null, words: Words}, second: array{label: string|null, words: Words}}, yes: Words|null, proof: string, opens: Opens|null}
 */
final readonly class PeopleView
{
    private const SEVERAL_PROOFS = 3;

    private Clock $clock;

    /** @param  bool  $signs  whether this person has the pages on which agreements are signed: without them a signed page has no address */
    private function __construct(public PeopleWords $words, string $zone, private bool $signs)
    {
        $this->clock = new Clock($words, $zone);
    }

    public static function for(User $person, int $workspaceId): self
    {
        return new self(PeopleWords::in(), app(SettingsRepository::class)->timezoneFor($person), app(SignSwitch::class)->isOn($person, $workspaceId));
    }

    // ---- The list ------------------------------------------------------------------------------------------------

    /**
     * @return array{people: list<array<string, mixed>>, labels: array<string, int>, loose: array{count: int, calls: list<array<string, mixed>>}, suggestion: array{id: string, name: string, reason: string, calls: list<string>}|null}
     */
    public function list(int $workspaceId, int $userId): array
    {
        $answer = People::all($workspaceId, $userId);
        $names = array_column($answer['projects'], 'name', 'id');
        $people = array_map(fn (array $row): array => $this->card($row, $names), $answer['projects']);
        $of = array_count_values(array_filter(array_column($answer['projects'], 'kind')));
        $asks = $answer['suggestion'];

        return [
            'people' => $people,
            'labels' => array_filter(array_map(static fn (string $kind): int => $of[$kind] ?? 0, array_combine(Client::KINDS, Client::KINDS))),
            'loose' => ['count' => $answer['loose']['count'], 'calls' => array_map($this->call(...), $answer['loose']['calls'])],
            'suggestion' => $asks === null || ! isset($names[$asks['project_id']]) ? null : ['id' => $asks['project_id'], 'name' => self::short($names[$asks['project_id']]), 'reason' => $asks['reason'], 'calls' => $asks['call_ids']],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $names
     * @return array<string, mixed>
     */
    private function card(array $row, array $names): array
    {
        $words = $this->words;
        $name = self::called($row['name'], $row['kind']);
        $manner = self::manner($row['kind']);
        $agreed = array_filter(array_map(function (array $point): ?string {
            $value = $this->value($point);

            // Nobody has looked at it: whatever else is true, that is no deal.
            return $value === null || self::isUnchecked($point) ? null : $this->topic($point).': '.$this->words->own($value);
        }, $row['last_agreed']));
        $settle = [];
        foreach (array_slice($row['to_settle'], 0, 2) as $point) {
            $text = $this->open($point, $name);
            if ($text !== null) {
                $settle[] = ['text' => $text, 'look' => $this->look($point)];
            }
        }
        $line = [
            'agreed' => $agreed === [] ? $words->w('nothing') : $words->dots(...array_values($agreed)),
            'settle' => $settle,
        ];

        return [
            'id' => $row['id'], 'name' => self::said($row['name']), 'short' => self::short($row['name']), 'letter' => self::letter($row['name']), 'kind' => $row['kind'],
            'about' => $words->dots($names[$row['parent_id'] ?? ''] ?? null, $row['kind'] === null ? null : $words->w('label.'.$row['kind']),
                $words->n(['meeting' => 'meetings', 'interview' => 'practice', 'call' => 'calls'][$manner], $row['calls']),
                $row['voice_notes'] > 0 ? $words->n('voiceNotes', $row['voice_notes']) : null, $words->n('documents', $row['documents'])),
            'when' => match (true) {
                $row['next_call_at'] !== null => $words->w('next.'.$manner, ['when' => $this->clock->next($row['next_call_at'])]),
                $row['last_call_at'] !== null => $words->w('last.'.$manner, ['when' => $this->clock->last($row['last_call_at'])]),
                default => $words->w('noCallYet'),
            },
            'soon' => $row['next_call_at'] !== null && $this->clock->isToday($row['next_call_at']),
            'interview' => $manner === 'interview', ...$line,
            'agreed_count' => $words->n($manner === 'meeting' ? 'decisions' : 'agreed', $row['agreed']), 'has_agreed' => $row['agreed'] > 0,
            'open_count' => $row['open'] > 0 ? $words->n('stillOpen', $row['open']) : $words->w('nothingOpen'), 'has_open' => $row['open'] > 0,
            // What the search looks through: a name, a price or a word.
            'find' => self::fold(implode(" \n ", [$row['name'], ...$agreed, ...array_column($settle, 'text')])),
        ];
    }

    // ---- One of them ---------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    public function one(Client $file): array
    {
        $answer = People::one($file);
        $name = self::called($file->name, $file->kind);
        $topics = array_values(array_filter(array_map(function (array $row) use ($name): ?array {
            $fact = $this->fact($row, $name);

            return $fact === null ? null : [...$fact, 'about' => $row['topic']['id'] ?? null];
        }, $answer['topics'])));

        return [
            'name' => $name,
            'short' => self::short($file->name),
            'kind' => $file->kind,
            'topics' => $topics,
            'two_ways' => array_map(fn (array $row): array => $this->twoWays($row, array_column($topics, 'id', 'about')), $answer['two_ways'] ?? []),
            'calls' => array_map(fn (array $call): array => [...$this->call($call), 'facts' => $this->words->n('facts', $call['facts'])], $answer['calls']),
            'documents' => array_map($this->paper(...), $answer['documents']),
            'counts' => ['calls' => $answer['counts']['calls'] + $answer['counts']['voice_notes'], 'documents' => $answer['counts']['documents'], 'rules' => $answer['counts']['rules']],
        ];
    }

    /**
     * What the tab Agreed of this person shows (AgreedView).
     *
     * @return array<string, mixed>
     */
    public function agreed(Client $file): array
    {
        return (new AgreedView($this->words, $this->clock, Known::of($file), $this->signs))->all();
    }

    /**
     * Where the person is, or the question for it; both in the words of the page.
     *
     * @return array{at: string|null, time: string|null, guess: string|null, place: string|null, asks: bool}
     */
    public function where(Client $file): array
    {
        $page = Where::page($file);
        $place = $page['where'];
        $guess = $page['where_guess'];

        return [
            'at' => $place === null ? null : $this->place($place),
            'time' => isset($place['tz']) ? $this->words->w('timeThere', ['time' => $this->clock->there($place['tz'])]) : null,
            'guess' => $guess === null ? null : $this->place($guess),
            'place' => $guess === null ? null : self::placeId($guess),
            'asks' => $page['where_ask'],
        ];
    }

    /** @param  array<string, mixed>  $place */
    public function place(array $place): string
    {
        return implode($this->words->rtl ? '، ' : ', ', array_filter([$place['city_names'][$this->words->lang] ?? null, $place['country_names'][$this->words->lang] ?? null]));
    }

    /** @param  array<string, mixed>  $place */
    public static function placeId(array $place): string
    {
        return $place['country'].(isset($place['city']) ? '/'.$place['city'] : '');
    }

    /**
     * What is known about one topic, or nothing when no proof of it opens or there is nothing to say.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function fact(array $row, string $name): ?array
    {
        $words = $this->words;
        $topic = $this->topic($row);
        // The same sentences as before a call; here the topic stands above them already.
        $notes = [];
        foreach ($row['open'] as $point) {
            $text = $this->open($point, $name);
            foreach ([$topic, $words->own($topic)] as $above) {
                $text = $text !== null && str_starts_with($text, $above.': ') ? mb_substr($text, mb_strlen($above) + 2) : $text;
            }
            if ($text !== null) {
                $notes[] = ['text' => $text, 'look' => $this->look($point)];
            }
        }
        if (isset($row['outcome'])) {
            array_unshift($notes, ['text' => $words->w($row['outcome'] === 'kept' ? 'wasKept' : 'wasBroken'), 'look' => $this->look($row)]);
        }
        $proofs = $row['proof'] ?? [];
        $proofs = $proofs !== [] ? $proofs : array_merge([], ...array_map(static fn (array $point): array => $point['proof'] ?? [], $row['open']));
        $quote = null;
        foreach ($proofs as $proof) {
            $quote ??= $this->quote($proof);
        }
        $value = $this->value($row);
        $look = $this->look($row);
        // What is open about it stands for a value that is not there. But words of its own that nobody has looked at stay, with
        // their mark: another fact beside them says nothing about them.
        $isOwn = $look !== null && $quote !== null && ($row['proof'] ?? []) !== [];
        if ($value === null && $notes !== [] && (! $isOwn || ($notes[0]['look']['id'] ?? null) === $look['id'])) {
            ['text' => $value, 'look' => $look] = array_shift($notes);
        }
        $value ??= $quote['text'] ?? null;
        if ($value === null || $proofs === []) {
            return null;
        }
        // The same fact once more in other words: its mark stands at the value already.
        $notes = array_map(static fn (array $note): array => [...self::said($note['text']), 'look' => ($note['look']['id'] ?? null) === ($look['id'] ?? null) ? null : $note['look']], $notes);
        $before = isset($row['before']) ? $this->value($row['before']) : null;

        return [
            'id' => $row['id'], 'topic' => self::said($topic), 'value' => self::said($value), 'look' => $look, 'notes' => $notes,
            'before' => $before === null ? null : $words->w('before', ['value' => $before, 'day' => $this->clock->short($row['before']['at'])]),
            'quote' => $quote === null || $quote['text'] === $value ? null : $quote, 'proof' => $this->proofs($proofs),
            'state' => $row['state'], 'says' => $this->state($row, $name), 'opens' => self::opens($proofs),
        ];
    }

    /**
     * What two engines heard differently: the question, and both readings with their exact words. The value stands above the words only
     * where both have one and the two are not the same. A yes to it stands there too: it is the deal when they say which one is right.
     *
     * @param  array<string, mixed>  $row  of People::one
     * @param  array<string, string>  $topics  the rows of the page: their id by what they are about
     * @return TwoWays
     */
    private function twoWays(array $row, array $topics): array
    {
        $labels = array_map(fn (array $one): ?string => isset($one['due']) ? $this->words->w('before.due', ['day' => (string) ValueWords::day($one['due'], $this->words->lang)]) : $this->value($one), $row['readings']);
        $labels = in_array(null, $labels, true) || $labels[0] === $labels[1] ? [null, null] : $labels;
        $are = static fn (string ...$kinds): bool => array_all($row['readings'], static fn (array $one): bool => in_array($one['value']['kind'] ?? null, $kinds, true));
        $lang = $row['proof'][0]['quote_lang'] ?? null;
        $choice = static fn (int $n): array => ['label' => $labels[$n], 'words' => self::said('“'.$row['readings'][$n]['quote'].'”', $lang)];

        return [
            'id' => $row['id'], 'at' => $topics[$row['topic']['id'] ?? ''] ?? null, 'topic' => self::said($this->topic($row)),
            'asks' => $this->words->w(match (true) {
                in_array($row['kind'], ['price', 'payment'], true) && $are('amount', 'number') => 'before.twoPrices',
                $are('date', 'day', 'weekday', 'month') => 'before.twoDates',
                default => 'before.twoAnswers',
            }),
            'choices' => ['first' => $choice(0), 'second' => $choice(1)],
            'yes' => isset($row['proof'][1]) ? $this->quote($row['proof'][1]) : null,
            'proof' => $row['proof'] === [] ? '' : $this->proofs($row['proof']), 'opens' => self::opens($row['proof']),
        ];
    }

    /** What "Fix" begins with: the value of [$fact] in the page's words. */
    public function typed(Client $file, string $fact): string
    {
        return $this->value(People::valueOf($file, $fact) ?? []) ?? '';
    }

    /** @param  array<string, mixed>  $entry */
    private static function isUnchecked(array $entry): bool
    {
        return ($entry['checked'] ?? true) === false;
    }

    /**
     * What the mark of something that nobody looked at leads to; null for all that somebody did look at.
     *
     * @param  array<string, mixed>  $entry
     * @return Look|null
     */
    private function look(array $entry): ?array
    {
        return self::isUnchecked($entry) ? ['id' => $entry['id'], 'about' => $this->topic($entry), 'opens' => self::opens($entry['proof'] ?? [])] : null;
    }

    /** @param  array<string, mixed>  $row */
    private function state(array $row, string $name): string
    {
        return match ($row['state']) {
            'said' => match ($row['by'] ?? null) {
                'me' => $this->words->w('state.me'),
                'them' => $this->words->w('state.them', ['name' => $name]),
                default => $this->words->w('state.said'),
            },
            'unsure' => $this->words->w('state.unsure', ['day' => isset($row['at']) ? $this->clock->short($row['at']) : '']),
            default => $this->words->w('state.'.$row['state']),
        };
    }

    /**
     * What is still open about something, in one short line; nothing when a part of it cannot be said. Nobody "was due" with a
     * promise that a program heard and nobody looked at.
     *
     * @param  array<string, mixed>  $point
     */
    private function open(array $point, string $name): ?string
    {
        $words = $this->words;
        $topic = $this->topic($point);
        if ($point['what'] === 'promise') {
            $day = isset($point['due']) ? ValueWords::day($point['due'], $words->lang) : null;
            $says = [
                match ($point['by'] ?? null) {
                    'me' => $words->w('before.mePromised'),
                    'them' => $words->w('before.theyPromised', ['name' => $name]),
                    default => $words->w('before.promised'),
                },
                ($point['times'] ?? 0) > 1 ? $words->w('before.times', ['n' => $point['times']]) : null,
                $day === null ? null : $words->w(($point['late'] ?? false) && ! self::isUnchecked($point) ? 'before.late' : 'before.due', ['day' => $day]),
            ];

            return $topic.': '.implode($words->rtl ? '، ' : ', ', array_filter($says));
        }
        $value = $this->value($point);
        $isYes = $point['what'] === 'yes_waits';
        if ($value === null || (! $isYes && $point['what'] !== 'offer')) {
            return null;
        }
        $who = $point[$isYes ? 'yes_by' : 'by'] ?? null;

        return match ($who) {
            'me' => $words->w($isYes ? 'before.meYes' : 'before.meOffered', ['topic' => $topic, 'value' => $value]),
            'them' => $words->w($isYes ? 'before.theyYes' : 'before.theyOffered', ['topic' => $topic, 'value' => $value, 'name' => $name]),
            default => $topic.': '.$words->own($value),
        };
    }

    /** @param  array<string, mixed>  $entry */
    private function value(array $entry): ?string
    {
        $text = isset($entry['value']) ? ValueWords::text($entry['value'], $this->words->lang) : null;

        return $text === null || ! isset($entry['tax']) ? $text : $this->words->w($entry['tax'] === 'plus' ? 'before.plusTax' : 'before.withTax', ['value' => $text]);
    }

    /**
     * The name of what it is about in the page's language, else as it was named. A yes about nothing named is "A yes".
     *
     * @param  array<string, mixed>  $entry
     */
    private function topic(array $entry): string
    {
        $names = $entry['topic']['names'] ?? [];

        return (string) ($names[$this->words->lang] ?? $names['en'] ?? array_first($names) ?? $this->words->w('aYes'));
    }

    // ---- Proofs --------------------------------------------------------------------------------------------------

    /**
     * The exact words, in their own language.
     *
     * @param  array<string, mixed>  $proof
     * @return Words|null
     */
    private function quote(array $proof): ?array
    {
        $text = $proof['kind'] === 'user' ? $proof['text'] ?? '' : $proof['quote'] ?? '';

        return $text === '' ? null : self::said('“'.$text.'”', $proof['quote_lang'] ?? null);
    }

    /**
     * All the proofs of one topic: of several calls only their day and minute, anything else each by its own name.
     *
     * @param  non-empty-list<array<string, mixed>>  $proofs
     */
    private function proofs(array $proofs): string
    {
        $proofs = array_slice($proofs, 0, self::SEVERAL_PROOFS);
        if (count($proofs) === 1) {
            return $this->proof($proofs[0], alone: true);
        }
        // An offer and the yes to it, both in one call, are one place to a reader: the first of them opens.
        if (count(array_unique(array_map(static fn (array $proof): string => $proof['recording_id'] ?? '-', $proofs))) === 1 && isset($proofs[0]['recording_id'])) {
            return $this->proof($proofs[0], alone: true);
        }
        if (array_any($proofs, static fn (array $proof): bool => $proof['kind'] !== 'call')) {
            return $this->words->dots(...array_map(fn (array $proof): string => $this->proof($proof, alone: false), $proofs));
        }

        return $this->words->dots($this->words->w('onlyCalls'), ...array_map(fn (array $proof): string => $this->words->w('dayAndTime', [
            'day' => $this->clock->short($proof['at']), 'time' => $this->words->w('minute', ['time' => Clock::at($proof['start_ms'])]),
        ]), array_reverse($proofs)));
    }

    /** @param  array<string, mixed>  $proof */
    private function proof(array $proof, bool $alone): string
    {
        $words = $this->words;

        return match ($proof['kind']) {
            'document' => $words->dots($proof['name'], isset($proof['page']) ? $words->w('page', ['n' => $proof['page']]) : null),
            'call' => $words->dots($words->w('source.call'), $alone ? $this->clock->moment($proof['at']) : $this->clock->full($proof['at'], weekday: false), $words->w('minute', ['time' => Clock::at($proof['start_ms'])])),
            'voice_note' => $words->dots($words->w('source.voice_note'), $this->clock->full($proof['at'], weekday: $alone), Clock::at($proof['start_ms'])),
            default => $words->dots($words->w('source.user'), isset($proof['at']) ? $this->clock->full($proof['at'], weekday: $alone) : null),
        };
    }

    /**
     * What a press on the fact opens: the recording at its place, or the paper at its page (null: it has none). Nothing for the
     * person's own word.
     *
     * @param  list<array<string, mixed>>  $proofs
     * @return Opens|null
     */
    private static function opens(array $proofs): ?array
    {
        foreach ($proofs as $proof) {
            if (isset($proof['recording_id'])) {
                return ['recording' => $proof['recording_id'], 'ms' => $proof['start_ms'], 'hear' => $proof['playable'] !== false];
            }
            if (isset($proof['file_id'])) {
                return ['file' => $proof['file_id'], 'page' => $proof['page'] ?? null];
            }
        }

        return null;
    }

    // ---- Calls and papers ----------------------------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $call
     * @return array{id: string, title: Words, about: string, icon: string}
     */
    private function call(array $call): array
    {
        $app = SourceApp::tryFrom((string) $call['source_app']);
        $note = $app === SourceApp::VoiceNote;
        $ms = (int) $call['duration_ms'];

        return [
            'id' => $call['id'], 'title' => self::said($call['title'] ?: $this->words->w('source.call')),
            'about' => $this->words->dots($note ? $this->words->w('source.voice_note') : (in_array($app, [null, SourceApp::PhoneCall, SourceApp::Other], true) ? $this->words->w('source.call') : $app->getLabel()),
                $call['started_at'] === null ? null : $this->clock->full($call['started_at']), $note ? Clock::at($ms) : $this->words->n('minutes', max(1, (int) round($ms / 60_000)))),
            'icon' => $note ? 'heroicon-o-microphone' : 'heroicon-o-phone',
        ];
    }

    /**
     * @param  array<string, mixed>  $paper
     * @return array<string, mixed>
     */
    private function paper(array $paper): array
    {
        return [
            'id' => $paper['id'], 'name' => self::said($paper['name']),
            'about' => $this->words->dots($paper['pages'] === null ? null : $this->words->n('pages', $paper['pages']),
                $paper['added_at'] === null ? null : $this->words->w('addedOn', ['day' => $this->clock->full($paper['added_at'], weekday: false)])),
            'state' => match ($paper['status']) {
                'extracting' => $this->words->w('reading'),
                'failed' => $this->words->w('unread'),
                default => $this->words->n('facts', $paper['facts']),
            },
            'failed' => $paper['status'] === 'failed',
        ];
    }

    // ---- Words of people -----------------------------------------------------------------------------------------

    /** "James · Harbor Foods" is James in a sentence; a project or a team keeps its whole name. */
    public static function called(string $name, ?string $kind): string
    {
        return in_array($kind, ['project', 'team'], true) ? trim($name) : self::short($name);
    }

    public static function short(string $name): string
    {
        return trim(explode(' · ', $name)[0]) ?: $name;
    }

    private static function letter(string $name): string
    {
        return preg_match('/[\p{L}\p{N}]/u', $name, $letter) === 1 ? mb_strtoupper($letter[0]) : '';
    }

    /** Teams and developers meet; the rest call; an interview is practised. */
    private static function manner(?string $kind): string
    {
        return match ($kind) {
            'team', 'developer' => 'meeting',
            'interview' => 'interview',
            default => 'call',
        };
    }

    /**
     * Words with the language and the direction they are drawn in. Without a language Urdu's own letters say it: an Arabic
     * line never stands in the Urdu face.
     *
     * @return Words
     */
    public static function said(string $text, ?string $lang = null): array
    {
        $rtl = TranscriptExporter::isRtl($text);
        $lang = match (true) {
            ! $rtl => 'en',
            in_array($lang, ['ar', 'ur'], true) => $lang,
            preg_match('/[ٹڈڑںےۓہھگچپژکی]/u', $text) === 1 => 'ur',
            app()->getLocale() === 'ur' => 'ur',
            default => 'ar',
        };

        return ['text' => $text, 'lang' => $lang, 'dir' => $rtl ? 'rtl' : 'ltr'];
    }

    /** Text as the search compares it: capitals, accents, Arabic's marks and the commas of thousands ignored. The page does the same with what is typed. */
    public static function fold(string $text): string
    {
        $text = (string) preg_replace('/\p{M}|[\x{2066}-\x{2069}]/u', '', \Normalizer::normalize($text, \Normalizer::FORM_KD) ?: $text);

        return mb_strtolower((string) preg_replace('/(\d),(?=\d{3})/', '$1', $text));
    }
}
