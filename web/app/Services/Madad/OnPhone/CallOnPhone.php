<?php

declare(strict_types=1);

namespace App\Services\Madad\OnPhone;

use App\Enums\TranscriptStatus;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Library\LibraryFilters;
use App\Services\Madad\Agreed\Draft\Points;
use App\Services\Madad\Agreed\Draft\PrivateSubject;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\WhatNow;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckSheet;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\Checking\HeardSoFar;
use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Lines;
use App\Services\Madad\KeyFacts\Fact;
use App\Services\Madad\KeyFacts\KeyFacts;
use App\Services\Madad\PageDrafts;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\Reading\CallReader;
use App\Services\Madad\Sending\FirstName;
use App\Services\Madad\Sending\SendWords;
use App\Services\SettingsRepository;

/**
 * "What now?" and "Check" of a call for the phone of its owner (docs/MADAD_API.md, AG-13): the page and the rules of Checking\CheckPage,
 * with every sentence written in the language of the app and every button as the press it is. The phone adds no rule of its own.
 * Making this changes nothing, asks no model and costs nothing.
 *
 * @phpstan-import-type Checked from CheckPage
 * @phpstan-import-type Question from CheckPage
 * @phpstan-import-type Row from CheckSheet
 *
 * @phpstan-type Press array{text: string, do: string, id: string, with: object}
 */
final class CallOnPhone
{
    private const REASONS = ['private call' => 'why_private_call', 'private subject' => 'why_private_subject', 'no price, date or task' => 'why_nothing', 'only one side was recorded' => 'why_one_side', 'needs an official office to sign' => 'why_office',
        'you talked about signing' => 'why_signing', 'big amount' => 'why_big', 'price or date' => 'why_price', 'a task' => 'why_task'];

    /** What makes a call worth a page: a price, a day or something to do. */
    private const PRICES = ['price', 'payment'];

    private const DATES = ['date'];

    private const TASKS = ['promise'];

    private const PICKS = ['ask two days are possible', 'ask two readings of the amount', 'ask which money was meant', 'ask a part of which price', 'ask two answers in the call'];

    private const MOST_HEARD = 12;

    public function __construct(private readonly CheckPage $check, private readonly User $owner, private readonly string $language) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $check = $this->check;
        $state = $this->state();
        $isReady = in_array($state, ['ready', 'failed', 'sent'], true) && $check->hasLines();
        $sheet = $isReady ? new CheckSheet($check, in_array($this->language, $check->languages(), true) ? $this->language : $check->languages()[0]) : null;
        // As the web does: what the words of the call say today goes before what was written down with the page, and in doubt it is
        // private. While they are written down again nobody knows, and no way is marked.
        $isPrivate = PrivateSubject::isIn($check->call);
        [$which, $why, $hasPrice] = match (true) {
            $isPrivate === true => [...WhatNow::PRIVATE_SUBJECT, false],
            $isPrivate === null => ['', '', false],
            $isReady => [...($check->draft['page']['now'] ?? ['', '']), array_any($check->lines(), static fn (array $line): bool => ! $line['out'] && ($line['group'] === 'price_dates' || $line['value'] !== []))],
            default => $this->bestFor(),
        };
        $because = isset(self::REASONS[$why]) ? $this->say(self::REASONS[$why]) : '';
        $isMarked = $which === 'confirm' || $which === 'keep';
        $soFar = $sheet === null ? HeardSoFar::of($check) : null;

        return [
            'call' => ['id' => $check->call->id, 'person' => $check->them(), 'project' => $check->file->name, 'project_id' => $check->file->id, 'started_at' => $check->call->started_at->toAtomString(), 'duration_ms' => $check->call->duration_ms,
                // A call that has just ended, not a file or a voice note that was brought in.
                'is_call' => $check->call->origin === null && LibraryFilters::kind($check->call->source_app->value) === 'call'],
            'state' => $state === 'failed' && $isReady ? 'ready' : $state,
            // With no page left this month its button would lead nowhere.
            'asks' => (in_array($state, ['waiting', 'ready'], true) || (in_array($state, ['none', 'who'], true) && ! $this->isMonthFull())) && in_array($which, ['confirm', 'agreement', 'look'], true),
            // Whether there is a price or a day in it, for a phone that asks only then.
            'has_price' => $hasPrice,
            // Whether the answer can still become a yes by itself: its words are not there yet, or nobody has read them.
            'later' => $state === 'none' && $isPrivate !== true && $this->isStillRead(),
            'marked' => $isMarked ? $which : null,
            'because' => $because,
            'note' => $this->note($state, $isReady, $isMarked ? '' : $because),
            'confirm_text' => $this->say('confirm_text', ['person' => $check->them()]),
            'can_want' => $this->canWant($state, $isReady),
            'step' => $state === 'waiting' ? $soFar['step'] ?? null : null,
            'heard' => $sheet !== null ? $this->heardOnPage($sheet) : $this->inItsWords(array_column($soFar['lines'] ?? [], 'words')),
            // Beside words that nobody has looked at yet, as the web says it.
            'heard_note' => $soFar === null || $soFar['is_checked'] ? '' : $this->say('heard_unchecked'),
            'voices' => $state === 'who' ? array_map(static fn (array $voice): array => ['voice' => $voice['voice'], 'lines' => array_map(static fn (array $line): array => ['words' => $line['words'], 'at' => ClientWorkspace::clock($line['at_ms'])], $voice['lines'])], HeardSoFar::voices($check->call)) : [],
            'page' => $check->pageId(),
            'check' => $isReady ? $this->sheet() : null,
            'words' => PhoneWords::ofCall($this->language),
        ];
    }

    private function state(): string
    {
        $draft = $this->check->draft;
        if ($draft === null) {
            return 'none';
        }
        // Nothing was made because no page was left, and now there are some again: it begins as if nobody had asked.
        $isFree = $draft['state'] === 'failed' && $draft['reason'] === 'month' && ! $this->check->month()['is_full'] && ! $this->check->hasLines();

        return match (true) {
            $this->check->isSent() => 'sent',
            $isFree => 'none',
            $draft['state'] === 'waiting' && $draft['reason'] === 'who' => 'who',
            default => $draft['state'],
        };
    }

    private function canWant(string $state, bool $isReady): bool
    {
        return ($state === 'none' || ($state === 'failed' && ! $isReady)) && ! $this->isMonthFull();
    }

    private function isMonthFull(): bool
    {
        $month = $this->check->month();

        return $month['is_full'] && ! $month['is_counted'];
    }

    private function note(string $state, bool $isReady, string $because): string
    {
        $month = $this->check->month();
        $reason = $this->check->draft['reason'] ?? null;
        if (in_array($state, ['none', 'failed'], true) && ! $isReady && $month['is_full']) {
            return $this->say($month['limit'] === 0 ? 'month_none' : 'month_full').'. '.$this->say('month_safe');
        }

        return match (true) {
            $state === 'failed' => trim($this->say(['key' => 'fail_key', 'words' => 'fail_words', 'money' => 'fail_money'][$reason] ?? 'fail_wait').($isReady ? ' '.$this->say('fail_part') : '')),
            $state === 'waiting' && $reason === 'asked' => $this->say('asked_reason'),
            $state === 'waiting' && $reason === 'longer' => $this->say('longer'),
            default => $because,
        };
    }

    /**
     * What the call is best for while nobody has asked for its page: the same rule (WhatNow) over what the reading has found already.
     *
     * @return array{0: string, 1: string, 2: bool} the way, why, and whether there is a price or a day in it
     */
    private function bestFor(): array
    {
        $file = $this->check->file;
        $door = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $this->owner->id);
        $heard = $door->heardIn($this->check->call->id);
        $words = $this->check->call->finalTranscript()->first();
        // Nobody knows the day of a file that was brought in, so no model reads it until its owner wants the page. Our own rules can say
        // whether an amount or a date is in it, for nothing.
        $isFile = $heard['state'] === 'skipped' && $this->check->call->origin !== null && app(PageDrafts::class)->mayMake($file, $this->owner);
        if (! ($heard['state'] === 'read' || $isFile) || $words?->status !== TranscriptStatus::Completed) {
            return ['', '', false];
        }
        $facts = array_filter($heard['facts'], static fn (array $fact): bool => $fact['verdict'] !== 'not_important');
        $has = static fn (array $kinds): bool => array_any($facts, static fn (array $fact): bool => in_array($fact['kind'], $kinds, true));
        $zone = app(SettingsRepository::class)->timezoneFor($this->owner);
        $country = (new \DateTimeZone($zone))->getLocation()['country_code'] ?? null;
        $about = ['day' => $this->check->call->started_at->copy()->setTimezone($zone)->format('Y-m-d'), 'countries' => [$country === '??' ? null : $country], 'private' => [], 'topics' => [], 'people' => []];
        // Two voices, and nobody said yet which one is the owner's: both sides are there, and which of them is whose changes nothing
        // here. But the reading keeps no price of theirs until then, so our own rules look for one as in a file.
        $me = $door->mySpeaker($this->check->call->id, $words->id);
        $voices = $me === null ? CallReader::voices($words->segments ?? []) : [];
        $isOpen = $isFile || $voices !== [];
        $said = Lines::ofCall($words->segments ?? [], $me ?? $voices[0] ?? null);
        $lines = Points::call($said, $about)['lines'];
        $hasPrice = $has(self::DATES) || $has(self::PRICES) || ($isOpen && array_any($said, self::namesPrice(...)));
        if ($isOpen && ! $hasPrice && ! $has(self::TASKS)) {
            return ['', '', false]; // It was not read to its end, so nobody can say that there is nothing in it.
        }

        return [...WhatNow::for([
            'lines' => array_values(array_map(static fn (array $line): array => ['side' => $line['side'], 'lang' => $line['lang'], 'text' => $line['text']], $lines)),
            'price' => self::highest($facts),
            'date' => $hasPrice,
            'task' => $has(self::TASKS),
            'country' => $about['countries'][0],
        ]), $hasPrice];
    }

    /** An amount with its money, or a date, in the words themselves. */
    private static function namesPrice(Line $line): bool
    {
        return array_any(KeyFacts::read($line->text, $line->lang()), static fn (Fact $fact): bool => $fact->kind === 'date' || ($fact->kind === 'amount' && $fact->unit !== null));
    }

    private function isStillRead(): bool
    {
        $file = $this->check->file;
        $state = ProjectFacts::of($file->id, (int) $file->workspace_id, (int) $this->owner->id)->heardIn($this->check->call->id)['state'];

        return ! in_array($state, ['read', 'skipped', 'failed'], true);
    }

    /**
     * Of the prices that are sure: of 600,000 and 60,000 for one thing nobody may hear "this is a big amount". What is in doubt, was
     * replaced or waits for its second reading (HeardSoFar) is still a price, but says nothing of how big it is. Of two prices for one thing
     * only the later one is marked as in doubt (ProjectFacts), so the other one of that thing waits with it.
     *
     * @param  array<int, array<string, mixed>>  $facts
     * @return array{0: int, 1: string}|null
     */
    private static function highest(array $facts): ?array
    {
        $facts = array_filter($facts, static fn (array $fact): bool => in_array($fact['kind'], self::PRICES, true) && $fact['replaced_at'] === null);
        $isOpen = static fn (array $fact): bool => $fact['in_doubt'] || ($fact['second'] !== null && $fact['verdict'] === null);
        $waiting = array_filter(array_column(array_filter($facts, $isOpen), 'topic_id'));
        $prices = [];
        foreach ($facts as $fact) {
            if ($isOpen($fact) || in_array($fact['topic_id'], $waiting, true)) {
                continue;
            }
            [$value, $unit] = [$fact['value']['value'] ?? null, $fact['value']['unit'] ?? null];
            if ((is_int($value) || is_float($value)) && $value >= 0 && is_string($unit) && PageMoney::isUnit($unit)) {
                $prices[] = [(int) round($value * 10 ** PageMoney::places($unit)), $unit];
            }
        }
        usort($prices, static fn (array $one, array $other): int => $other[0] <=> $one[0]);

        return $prices[0] ?? null;
    }

    /**
     * The lines of the page beside "What now?". A line with an open question shows no value: two ears did not agree, or nobody looked.
     *
     * @return list<array{name: string, value: string}>
     */
    private function heardOnPage(CheckSheet $sheet): array
    {
        $rows = [];
        foreach (array_merge(...array_column($sheet->groups(), 'rows')) as ['line' => $line, 'shown' => $shown, 'isReady' => $isReady]) {
            $name = implode(' · ', array_filter([$shown['who'], $shown['about']]));
            $rows[] = $isReady ? ['name' => $name, 'value' => implode(' · ', array_filter([$shown['says'], $shown['more']]))] : ['name' => $sheet->name($line, $sheet->language), 'value' => ''];
        }

        return array_slice($rows, 0, self::MOST_HEARD);
    }

    /**
     * The same before there is a page: what was heard only in the words it was said in, and never a value that code read out of them,
     * for nobody has looked at it yet. What is in doubt is not among them (HeardSoFar).
     *
     * @param  list<string>  $words
     * @return list<array{name: string, value: string}>
     */
    private function inItsWords(array $words): array
    {
        [$before, $after] = $this->language === 'ar' ? ['«', '»'] : ['“', '”'];

        return array_map(static fn (string $said): array => ['name' => '', 'value' => $before.$said.$after], array_values(array_unique($words)));
    }

    // ---- Check --------------------------------------------------------------------------------------------------------

    /** @return array<string, mixed> */
    private function sheet(): array
    {
        $check = $this->check;
        $languages = $check->languages();
        // The page as the other person will see it: in their language, when there are two.
        $sheet = new CheckSheet($check, $languages[count($languages) - 1]);
        $own = in_array($this->language, $languages, true) ? new CheckSheet($check, $this->language) : null;
        $means = $own === null || $own->language === $sheet->language ? [] : array_column(array_map(self::shownOf(...), array_merge(...array_column($own->groups(), 'rows'))), 'says', 'id');
        $isOpen = ! $check->isSent();
        $isEach = ($check->draft['page']['now'][0] ?? '') === CheckPage::LOOK;
        $question = $isOpen ? $check->question() : null;

        return [
            'language' => $sheet->language,
            'them' => $check->them(),
            'title' => $this->say('kind'),
            'call' => $sheet->call(),
            'each' => $isEach,
            'groups' => array_map(fn (array $group): array => ['title' => $group['title'], 'rows' => array_map(fn (array $row): array => $this->row($row, $sheet, $means, $isOpen, $isEach), $group['rows'])], $sheet->groups()),
            'question' => $question === null ? null : $this->question($question),
            'out' => $isOpen ? array_values(array_map(fn (array $line): array => ['id' => $line['id'], 'name' => $sheet->name($line, $this->language)], array_filter($check->lines(), static fn (array $line): bool => $line['out']))) : [],
            'open' => $check->waiting(),
            'seen' => $isOpen ? $check->page()?->fingerprint() : null,
            'send' => $isOpen ? $this->message($sheet->language) : null,
            'units' => array_map(static fn (string|array $name): string => is_array($name) ? $name['other'] : $name, PageWords::table()['money'][$this->language]),
        ];
    }

    /**
     * The message as it would go out, so that it is read before the press that opens WhatsApp. Null while the page cannot be made.
     *
     * @return array{message: string, means: string, lock_text: string}|null
     */
    private function message(string $language): ?array
    {
        $page = $this->check->page();
        if ($page === null) {
            return null;
        }
        $in = function (string $language) use ($page): string {
            $name = FirstName::onPage($page, $page->owner, $language);

            return SendWords::say($language, SendWords::of($page->kind, 'to_message'), ['name' => FirstName::of($name) ?? $name]);
        };
        $them = $this->check->them();

        return ['message' => $in($language), 'means' => $language === $this->language ? '' : $in($this->language),
            'lock_text' => SendWords::say($this->language, SendWords::of($page->kind, 'lock_text'), ['person' => "\u{2068}".(FirstName::of($them) ?? $them)."\u{2069}"])];
    }

    /**
     * @param  Row  $row
     * @return array{id: string, says: string}
     */
    private static function shownOf(array $row): array
    {
        return ['id' => $row['line']['id'], 'says' => implode(' · ', array_filter([$row['shown']['who'], $row['shown']['about'], $row['shown']['says']]))];
    }

    /**
     * @param  Row  $row
     * @param  array<string, string>  $means
     * @return array<string, mixed>
     */
    private function row(array $row, CheckSheet $sheet, array $means, bool $isOpen, bool $isEach): array
    {
        ['line' => $line, 'shown' => $shown, 'isReady' => $isReady] = $row;
        $value = $line['value'];
        $isLook = $isOpen && $isEach && in_array(CheckPage::LOOK, $line['open'], true);

        return [
            'id' => $line['id'],
            'group' => $line['group'],
            'who' => $shown['who'],
            'about' => $shown['about'],
            'says' => $shown['says'],
            'small' => array_values(array_filter([$shown['more'], $shown['note'], $shown['added'] ? $sheet->words['added'] : ''])),
            'means' => $means[$line['id']] ?? '',
            'minute' => $line['start_ms'] === null ? null : ClientWorkspace::clock($line['start_ms']),
            'start_ms' => $line['start_ms'],
            'ready' => $isReady,
            'held' => $isReady ? '' : $this->say($line['waits'] ? 'waits_price' : 'has_question'),
            // Only one side was recorded: a tick for each line, and it stays off the page without one.
            'tick' => $isLook ? $this->press($this->say('yes'), 'yes', $line['id'], ['ask' => CheckPage::LOOK, 'is' => $this->check->seen($line)]) : null,
            // What else was said about it, for our user alone: it is on no page and in no message.
            'only_you' => $isOpen ? $line['only_you'] : [],
            // Something free stands there as it was said. Only this tap says that it is in the price, and the other one brings the words back.
            'gift' => match (true) {
                $isOpen && CheckPage::canBeInPrice($line) => $this->press($this->say('in_price'), 'in_price', $line['id'], ['is' => $this->check->seen($line)]),
                $isOpen && $line['gift'] === 'in_price' => $this->press($this->say('as_said'), 'as_said', $line['id'], ['is' => $this->check->seen($line)]),
                default => null,
            },
            'edit' => ! $isOpen ? null : [
                'label' => (object) $this->both($line['label']), 'text' => (object) $this->both($line['text']),
                'money' => isset($value['money'], $value['unit']) ? PageFields::amount($value['money'], $value['unit']) : '',
                'unit' => in_array('ask which money was meant', $line['open'], true) ? '' : ($value['unit'] ?? ''),
                'percent' => (string) ($value['percent'] ?? ''), 'date' => $value['date'] ?? '', 'time' => $value['time'] ?? '',
                'has' => isset($value['percent']) ? ['percent', 'date', 'time'] : (isset($value['money']) || $line['group'] === 'price_dates' ? ['money', 'date', 'time'] : ['date', 'time']),
                'who' => $line['group'] === 'tasks' ? (string) $line['who'] : null,
                'quote' => $line['quote'], 'mine' => $line['mine'],
            ],
        ];
    }

    /**
     * The words of a line in every language of the page, so each has its field.
     *
     * @param  array<string, string>  $words
     * @return array<string, string>
     */
    private function both(array $words): array
    {
        return $words === [] ? [] : array_merge(array_fill_keys($this->check->languages(), ''), $words);
    }

    /**
     * The one open question with a press for each answer, as "Check" in the browser asks it.
     *
     * @param  Question  $question
     * @return array<string, mixed>
     */
    private function question(array $question): array
    {
        $ask = $question['ask'];
        $count = ['n' => $question['n'], 'of' => $question['of'], 'count' => $this->say('count', ['n' => (string) $question['n'], 'of' => (string) $question['of']])];
        if ($ask === CheckPage::PERSON) {
            return [...$count, 'id' => '', 'title' => $this->say('ask_person'), 'quote' => '', 'parts' => [], 'presses' => [], 'day' => null, 'edit' => false, 'person' => true];
        }
        $check = $this->check;
        $sheet = new CheckSheet($check, $this->language);
        $line = $check->line($question['id']);
        [$id, $seen, $them] = [$line['id'], $check->seen($line), $check->them()];
        $isWhole = $ask === CheckPage::WHOLE;
        $isDay = $ask === Problem::TwoDays->value;
        $presses = match (true) {
            $isWhole => [$this->press($this->say('yes'), 'right', $id, ['is' => $seen])],
            $ask === Problem::Who->value => [$this->press($this->say('me'), 'who', $id, ['ask' => $ask, 'who' => 'me', 'is' => $seen]), $this->press($them, 'who', $id, ['ask' => $ask, 'who' => 'them', 'is' => $seen])],
            $ask === CheckPage::BROKEN => [],
            in_array($ask, self::PICKS, true) => array_map(fn (array $value, int $n): array => $this->press($sheet->answer($value, $this->language), 'pick', $id, ['ask' => $ask, 'n' => $n, 'is' => CheckPage::sign($value), 'line' => $seen]), $question['options'], array_keys($question['options'])),
            default => [$this->press($this->say(CheckPage::isYes($ask) ? 'yes' : 'as_it_is'), 'yes', $id, ['ask' => $ask, 'is' => $seen])],
        };
        $isDay ? $presses[] = $this->press($this->say('no_day_button'), 'no_day', $id, ['ask' => $ask, 'is' => $seen]) : null;
        $presses[] = $this->press($this->say('leave_out'), 'out', $id, []);

        return [...$count, 'id' => $id, 'title' => $isWhole ? $this->say('ask_whole') : $this->asks($ask), 'quote' => $line['quote'], 'parts' => $this->parts($question, $line, $sheet), 'presses' => $presses,
            'day' => $isDay ? $this->press($this->say('take_day'), 'day', $id, ['ask' => $ask, 'is' => $seen]) : null, 'edit' => true, 'person' => false];
    }

    /**
     * What one tap says yes to, so all of it is read before it. Two languages of a line stand there both.
     *
     * @param  Question  $question
     * @param  Checked  $line
     * @return list<array{asks: string, says: string}>
     */
    private function parts(array $question, array $line, CheckSheet $sheet): array
    {
        $in = fn (array $words): string => $words[$this->language] ?? $words['en'] ?? array_values($words)[0] ?? '';
        $wording = implode(': ', array_filter([$in($line['label']), $in($line['text']), $sheet->answer($line['value'], $this->language)]));
        $parts = [];
        foreach ($question['parts'] as $part => $is) {
            $parts[] = ['asks' => $this->asks($part), 'says' => match (true) {
                is_array($is) => $sheet->answer($is, $this->language),
                is_string($is) => $is === 'me' ? $this->say('me') : $this->check->them(),
                $part === Problem::WhichMoney->value => $sheet->answer($line['value'], $this->language),
                default => $wording,
            }];
        }
        if ($question['ask'] === Problem::BothLanguages->value) {
            foreach (array_keys([...$line['label'], ...$line['text']]) as $one) {
                $parts[] = ['asks' => ['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'][$one] ?? $one, 'says' => implode(': ', array_filter([$line['label'][$one] ?? '', $line['text'][$one] ?? '']))];
            }
        } elseif ($parts === []) {
            $parts[] = ['asks' => '', 'says' => $wording];
        }

        return $parts;
    }

    private function asks(string $ask): string
    {
        return Problem::tryFrom($ask)?->words()[$this->language] ?? $this->say(in_array($ask, [CheckPage::LOOK, CheckPage::CHANGED, CheckPage::BROKEN], true) ? 'ask_'.$ask : 'ask_look');
    }

    /**
     * @param  array<string, string|int>  $with
     * @return Press
     */
    private function press(string $text, string $do, string $id, array $with): array
    {
        return ['text' => $text, 'do' => $do, 'id' => $id, 'with' => (object) $with];
    }

    /** @param  array<string, string>  $with */
    private function say(string $key, array $with = []): string
    {
        return CheckWords::say($this->language, $key, $with);
    }
}
