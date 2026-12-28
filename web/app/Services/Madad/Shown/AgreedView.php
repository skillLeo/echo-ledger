<?php

declare(strict_types=1);

namespace App\Services\Madad\Shown;

use App\Services\Madad\Agreed\AgreedMemory;
use App\Services\Madad\Agreed\AgreedPage;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Strength;
use App\Services\Madad\OpenPoints;
use App\Services\Madad\Pack\AgreedInPack;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\ProjectFacts;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * The tab Agreed of People & projects (design picture 63): the pages both sides said yes to, what changed step by step, and how
 * strong each of it is. It shows what Pack\Known has, so the page, the next call and the bell never say two things.
 *
 * The words follow the strength: "asked" and "not on the page" beside what was only said, "both confirmed" for a page.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type Line from AgreedMemory
 * @phpstan-import-type Words from PeopleView
 *
 * @phpstan-type Row array{id: string, is: 'signed'|'confirmed'|'call', title: Words, about: string, state: string, open: string|null, hear: array{recording: string, ms: int}|null}
 * @phpstan-type Step array{is: 'was'|'stands'|'asked', value: string, about: string}
 */
final readonly class AgreedView
{
    /** Of one thing the last so many steps: what it was long before says nothing about today. */
    private const STEPS = 4;

    /** From the weakest to the strongest, with their words. */
    private const LEVELS = ['said' => Strength::Said, 'inCall' => Strength::BothInCall, 'confirmed' => Strength::Confirmed, 'signed' => Strength::Signed];

    public function __construct(private PeopleWords $words, private Clock $clock, private Known $known, private string $name, private bool $signs) {}

    /** @return array{pages: list<Row>, steps: list<array{topic: Words, steps: non-empty-list<Step>}>, levels: list<array{title: string, about: string, bars: int, best: bool}>, waits: bool, quotes: list<array{id: string, title: Words, about: string, open: string|null}>} */
    public function all(): array
    {
        $deals = array_filter($this->known->deals, static fn (array $deal): bool => $deal['agreed_page'] === null);
        $rows = [...array_map(fn (AgreedPage $page): array => [$page->at(), $this->page($page)], $this->known->pages),
            ...array_map(fn (array $deal): array => [(int) $deal['happened_at']?->getTimestamp(), $this->inCall($deal)], array_values($deals))];
        usort($rows, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return ['pages' => array_values(array_filter(array_column($rows, 1))), 'steps' => $this->steps(), 'quotes' => $this->quotes(), 'levels' => $this->levels(), 'waits' => $this->known->changes !== []];
    }

    /** @return Row */
    private function page(AgreedPage $agreed): array
    {
        $words = $this->words;
        $page = $agreed->page;
        $title = AgreedPage::in($page->agreedBody()['title'] ?? [], $words->lang);
        $title = $title === '' ? $words->w('agreed.noTitle') : $title;
        $signed = $agreed->strength() === Strength::Signed;

        return [
            'id' => $agreed->id, 'is' => $signed ? 'signed' : 'confirmed',
            'title' => PeopleView::said($page->version() === 1 ? $title : $words->w('agreed.withVersion', ['title' => $title, 'n' => $page->version()])),
            'about' => $words->dots($words->w($page->kind === Kind::Agreement ? 'agreed.agreement' : 'agreed.summary'), $this->clock->moment($this->at(Carbon::createFromTimestamp($agreed->at())))),
            'state' => $words->w($signed ? 'agreed.signed' : 'agreed.confirmed'), 'open' => self::address($agreed->id, $page->kind === Kind::Agreement, $this->signs), 'hear' => null,
        ];
    }

    /**
     * What both said yes to in a call, and no page says it yet.
     *
     * @param  FactRow  $deal
     * @return Row|null
     */
    private function inCall(array $deal): ?array
    {
        $topic = $this->topic($deal['topic_id']);
        $value = $deal['value'] === null ? null : ValueWords::text(Known::value($deal['value']), $this->words->lang);
        if ($topic === null || $value === null || $deal['happened_at'] === null || $deal['source']['recording_id'] === null) {
            return null;
        }

        return [
            'id' => $deal['id'], 'is' => 'call', 'title' => PeopleView::said($topic.': '.$this->words->own($value)), 'about' => $this->words->dots($this->words->w('source.call'), $this->clock->moment($this->at($deal['happened_at'])), $deal['source']['start_ms'] === null ? null : $this->words->w('minute', ['time' => Clock::at((int) $deal['source']['start_ms'])])),
            'state' => $this->words->w('agreed.inCall'), 'open' => null,
            'hear' => ($deal['proof'][0]['playable'] ?? true) === false ? null : ['recording' => $deal['source']['recording_id'], 'ms' => (int) $deal['source']['start_ms']],
        ];
    }

    // ---- What only the page says -----------------------------------------------------------------------------------------

    /**
     * Prices and days that are only quoted, word for word: a person wrote them, or no code can compare them. Which of them still counts
     * is for the person to see on the page.
     *
     * @return list<array{id: string, title: Words, about: string, open: string|null}> the newest page first
     */
    private function quotes(): array
    {
        $quotes = [];
        foreach ($this->known->agreed->lines as $line) {
            if (AgreedInPack::isTyped($line) || in_array($line['id'], array_column($this->known->look, 'id'), true)) {
                $page = array_find($this->known->pages, static fn (AgreedPage $page): bool => $page->id === $line['page']);
                $quotes[$line['quote']] ??= ['id' => $line['id'], 'title' => PeopleView::said($line['quote']), 'about' => $this->words->w('agreed.onPage', ['day' => $this->clock->short($this->at($line['at']))]),
                    'open' => self::address($line['page'], $page?->page->kind === Kind::Agreement, $this->signs)];
            }
        }

        return array_values($quotes);
    }

    // ---- What changed, step by step --------------------------------------------------------------------------------------

    /** @return list<array{topic: Words, steps: non-empty-list<Step>}> of each thing that did not stay as it was first */
    private function steps(): array
    {
        $all = [];
        foreach ($this->known->deals as $id => $deal) {
            $line = $deal['agreed_page'] === null ? null : array_find($this->known->agreed->lines, static fn (array $line): bool => $line['page'] === $deal['agreed_page']['id'] && $line['line'] === $deal['agreed_page']['line']);
            $topic = $this->topic((string) $id);
            if ($line === null || $topic === null) {
                continue;
            }
            $steps = [...$this->before($line), ['is' => 'stands', 'value' => $this->value($line['values'][0]), 'about' => $line['strength'] === Strength::Signed ? $this->words->w('agreed.step.signed', ['day' => $this->clock->short($this->at($line['at']))]) : $this->ofVersion($line['version'], $line['at'])], ...$this->asked((string) $id)];
            if (count($steps) > 1) {
                $all[] = ['topic' => PeopleView::said($topic), 'steps' => array_slice($steps, -self::STEPS)];
            }
        }

        return $all;
    }

    /**
     * What it was before: what both had said yes to before the page, on another page or in a call, and what its earlier versions said.
     * What nobody has looked at was never sure, so it is no step.
     *
     * @param  Line  $line
     * @return list<Step>
     */
    private function before(array $line): array
    {
        $was = [];
        foreach ([...$this->known->replaced, ...$this->known->facts] as $fact) {
            $isYes = in_array($fact['strength'], [Strength::BothInCall, Strength::Confirmed, Strength::Signed], true) || ($fact['checked'] && $fact['verdict'] !== 'fixed' && $fact['status'] !== 'cancelled');
            $at = $fact['happened_at'] ?? $fact['confirmed_at'];
            // Those that stand on a page come with their page.
            if (array_any($this->known->changes, static fn (array $one): bool => ($one['fact']['id'] ?? null) === $fact['id']) || $fact['topic_id'] !== $line['topic'] || $fact['kind'] === 'promise' || $fact['value'] === null || ! $isYes || $at === null || $at > $line['at'] || $fact['agreed_page'] !== null) {
                continue;
            }
            $was[] = [$at->getTimestamp(), $fact['value'], fn (): string => $this->words->w(['document' => 'agreed.step.paper', 'user' => 'agreed.step.note'][$fact['source']['type']] ?? 'agreed.step.call', ['day' => $this->clock->short($this->at($at))])];
        }
        foreach ($this->known->pages as $page) {
            $isOwn = $page->id === $line['page'];
            $about = $isOwn ? $line : array_find($this->known->agreed->lines, static fn (array $one): bool => $one['page'] === $page->id && $one['topic'] === $line['topic'] && $one['group'] === 'price_dates' && $one['values'] !== []);
            if ($about === null || $page->at() > $line['at']->getTimestamp()) {
                continue;
            }
            foreach ($page->page->versions() as $n => $body) {
                $sent = $n + 1 === $about['version'] ? $page->at() : (array_find($page->page->events(), static fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $n + 1)['at'] ?? null);
                $says = $isOwn && $n + 1 === $line['version'] ? null : $this->known->agreed->saidIn($body, $about);
                if ($says !== null && $sent !== null) {
                    $was[] = [$sent, $says, fn (): string => $this->ofVersion($n + 1, Carbon::createFromTimestamp($sent))];
                }
            }
        }
        usort($was, static fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $steps = [];
        foreach ($was as $i => [, $value, $about]) {
            // Said twice the same, it is one step: the last time before it changed.
            if (! TwoValues::isSame($value, $was[$i + 1][1] ?? $line['values'][0]) && ($text = $this->value($value)) !== '') {
                $steps[] = ['is' => 'was', 'value' => $text, 'about' => $about()];
            }
        }

        return $steps;
    }

    /** @return list<Step> what was asked for since, and nobody said yes to on a page */
    private function asked(string $topicId): array
    {
        $change = array_find($this->known->changes, static fn (array $one): bool => $one['topic_id'] === $topicId);
        if ($change === null) {
            return [];
        }
        $words = $this->words;
        if ($change['page'] !== null) {
            return [['is' => 'asked', 'value' => $this->value($change['page']['values'][0]), 'about' => $words->w('agreed.step.otherPage', ['day' => $this->clock->short($this->at($change['page']['at']))])]];
        }
        $fact = $change['fact'];
        $day = $this->clock->short($this->at($fact['happened_at'] ?? $fact['confirmed_at'] ?? now()));
        $who = match (true) {
            in_array($fact['status'], ['accepted', 'agreed'], true) => $words->w('agreed.step.bothYes', ['day' => $day]),
            $fact['said_by'] === 'me' => $words->w('agreed.step.meAsked', ['day' => $day]),
            $fact['said_by'] === 'them' => $words->w('agreed.step.theyAsked', ['name' => $this->name, 'day' => $day]),
            default => $words->w($fact['source']['type'] === 'document' ? 'agreed.step.paper' : 'agreed.step.call', ['day' => $day]),
        };
        // A number that was only heard is not written here as if it were sure.
        $value = match (true) {
            OpenPoints::isCalledOff($fact) => $words->w('agreed.step.off'),
            ! $fact['checked'] => $words->w('agreed.notLooked'),
            default => $this->value($fact['value'] ?? []),
        };

        return [['is' => 'asked', 'value' => $value, 'about' => $words->dots($who, $words->w('agreed.notOnPage'))]];
    }

    // ---- How strong is it? -----------------------------------------------------------------------------------------------

    /** @return list<array{title: string, about: string, bars: int, best: bool}> */
    private function levels(): array
    {
        $has = [...array_column($this->known->deals, 'strength'), ...array_map(static fn (AgreedPage $page): Strength => $page->strength(), $this->known->pages)];
        $best = array_find_key(array_reverse(self::LEVELS), static fn (Strength $level): bool => in_array($level, $has, true));
        $levels = [];
        foreach (array_keys(self::LEVELS) as $n => $level) {
            $levels[] = ['title' => $this->words->w("agreed.is.{$level}", $level === 'said' ? ['name' => $this->name] : []), 'about' => $this->words->w("agreed.is.{$level}.about"), 'bars' => $n + 1, 'best' => $level === $best];
        }

        return $levels;
    }

    // ---- Words -----------------------------------------------------------------------------------------------------------

    private function ofVersion(int $version, ?Carbon $at): string
    {
        return $this->words->w('agreed.step.version', ['n' => $version, 'day' => $at === null ? '' : $this->clock->short($this->at($at))]);
    }

    /** @param  array<string, mixed>  $value */
    private function value(array $value): string
    {
        return (isset($value['due']) ? ValueWords::day((string) $value['due'], $this->words->lang, short: true) : null) ?? (string) ValueWords::text(Known::value($value), $this->words->lang);
    }

    private function topic(?string $id): ?string
    {
        $names = $this->known->topics[$id ?? '']['names'] ?? [];

        return $names[$this->words->lang] ?? $names['en'] ?? array_first($names);
    }

    /** Where a page opens: an agreement to sign has no answer to read. Null while the addresses of the pages are shut, or while [$signs] is off. */
    public static function address(string $page, bool $isToSign, bool $signs): ?string
    {
        if ($isToSign && ! $signs) {
            return null;
        }
        $name = $isToSign ? 'madad.pages.send' : 'madad.pages.answer';

        return Route::has($name) ? route($name, ['page' => $page]) : null;
    }

    private function at(Carbon $at): string
    {
        return (string) $this->known->at($at);
    }
}
