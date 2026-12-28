<?php

declare(strict_types=1);

namespace App\Services\Madad\Shown;

use App\Services\Madad\Agreed\AgreedPage;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Pack\AgreedQuote;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\ProjectFacts;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;

/**
 * The tab Agreed of People & projects (design picture 63): the pages both sides said yes to and what both said yes to in a call, and the
 * newest page word for word, with what is asked for since. A page is only quoted (AgreedQuote): nothing here says which price counts.
 *
 * @phpstan-import-type FactRow from ProjectFacts
 * @phpstan-import-type Words from PeopleView
 *
 * @phpstan-type Row array{id: string, is: 'signed'|'confirmed'|'call', title: Words, about: string, state: string, open: string|null, hear: array{recording: string, ms: int}|null}
 */
final readonly class AgreedView
{
    public function __construct(private PeopleWords $words, private Clock $clock, private Known $known, private bool $signs) {}

    /** @return array{pages: list<Row>, quote: array{about: string, open: string|null, lines: list<Words>, asked: list<array{about: string, line: Words, open: string|null}>}|null} */
    public function all(): array
    {
        $rows = [...array_map(fn (AgreedPage $page): array => [$page->at(), $this->page($page)], $this->known->pages),
            ...array_map(fn (array $deal): array => [(int) $deal['happened_at']?->getTimestamp(), $this->inCall($deal)], array_values($this->known->deals))];
        usort($rows, static fn (array $a, array $b): int => $b[0] <=> $a[0]);

        return ['pages' => array_values(array_filter(array_column($rows, 1))), 'quote' => $this->quote()];
    }

    /** @return Row */
    private function page(AgreedPage $agreed): array
    {
        $words = $this->words;
        $page = $agreed->page;
        $title = AgreedPage::in($page->agreedBody()['title'] ?? [], $words->lang);
        $title = $title === '' ? $words->w('agreed.noTitle') : $title;
        $signed = $page->state() === State::Signed;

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

    /**
     * The newest page, word for word, and what the other side asks for since.
     *
     * @return array{about: string, open: string|null, lines: list<Words>, asked: list<array{about: string, line: Words, open: string|null}>}|null
     */
    private function quote(): ?array
    {
        $page = AgreedQuote::of($this->known, $this->words->lang);
        if ($page === null || $page['lines'] === []) {
            return null;
        }

        return [
            'about' => $page['about'], 'open' => $this->opens($page['id']),
            'lines' => array_map(static fn (array $line): array => PeopleView::said($line['text']), $page['lines']),
            'asked' => array_map(fn (array $one): array => ['about' => $this->words->w(isset($one['out']) ? 'agreed.asksOut' : 'agreed.asks', ['name' => $one['by']]), 'line' => PeopleView::said($one['text']),
                'open' => $this->opens($one['page'])], $page['asked'] ?? []),
        ];
    }

    private function opens(string $id): ?string
    {
        $page = array_find([...$this->known->pages, ...$this->known->asked], static fn (AgreedPage $page): bool => $page->id === $id);

        return $page === null ? null : self::address($id, $page->page->kind === Kind::Agreement, $this->signs);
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

    private function topic(?string $id): ?string
    {
        $names = $this->known->topics[$id ?? '']['names'] ?? [];

        return $names[$this->words->lang] ?? $names['en'] ?? array_first($names);
    }
}
