<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/**
 * A page after a call that everybody said yes to, or on which somebody asks for changes, as the door of a project (ProjectFacts) gives
 * it. It is a document: what it says is only quoted, word for word. No code reads a price, a day or a topic out of it, and it raises,
 * replaces and deletes no fact.
 *
 * @phpstan-type Quote array{group: string, by: 'me'|'them'|null, text: string, lang: string, day: string|null}
 */
final readonly class AgreedPage
{
    /** The lines that are quoted: prices and days, and who does what. */
    private const QUOTED = ['price_dates', 'tasks'];

    /** @param  string  $id  that of its first version */
    public function __construct(public string $id, public Page $page) {}

    /**
     * The moment of the last yes: before it nothing was agreed. Whoever asked for changes that were all accepted had said yes to them
     * before; for them it is the moment at which the version with these changes went out.
     */
    public function at(): int
    {
        return max(array_map(fn (string $person): int => (int) ($this->page->answerOf($person)['at'] ?? $this->sentAt() ?? 0), $this->page->others));
    }

    /** The moment at which its owner sent the version that is open now: the owner's own word for it. */
    public function sentAt(): ?int
    {
        return array_find(array_reverse($this->page->events()), fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $this->page->version())['at'] ?? null;
    }

    /**
     * What it says of prices, days and who does what, as the page itself shows it, in one language.
     *
     * @return list<Quote>
     */
    public function lines(string $lang): array
    {
        return array_values($this->quoted($this->page->agreedBody(), $lang));
    }

    /** @return list<string> the days that stand on it, as 2027-01-14 */
    public function days(): array
    {
        return array_values(array_filter(array_column($this->lines('en'), 'day')));
    }

    /**
     * What somebody asks for on it and its owner has not answered: each line as it would be, or the line that they want out. All that one
     * person asks for goes onto the page together, as Page::ask() took it: 60 for one share fits only with 40 for the other.
     *
     * @return list<array{who: string, out: bool, text: string, lang: string}>
     */
    public function asked(string $lang): array
    {
        $body = $this->page->body();
        $names = array_column($body['people'] ?? [], 'name', 'id');
        $now = $this->quoted($body, $lang);
        $asked = [];
        foreach ($this->page->others as $person) {
            $data = $this->page->answerOf($person)['data'] ?? [];
            $changes = $data['changes'] ?? [];
            $wanted = $changes === [] ? [] : $this->quoted(Body::withChanges(Body::withPicks($body, $data['picks'] ?? []), $changes), $lang);
            foreach ($changes as $change) {
                $isOut = $change['kind'] === 'remove';
                $says = ($isOut ? $now : $wanted)[is_string($change['line']) ? $change['line'] : $change['line']['id']] ?? null;
                if ($says !== null) {
                    $asked[] = ['who' => self::in($names[$person] ?? [], $lang), 'out' => $isOut, 'text' => $says['text'], 'lang' => $says['lang']];
                }
            }
        }

        return $asked;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, Quote> by the id of the line
     */
    private function quoted(array $body, string $lang): array
    {
        $shown = PageCard::of($body, $this->page->owner);
        $lang = isset($shown[$lang]) ? $lang : (isset($shown['en']) ? 'en' : (string) array_key_first($shown));
        $quotes = [];
        foreach ($body['points'] as $n => $line) {
            if (in_array($line['group'], self::QUOTED, true)) {
                [$name, $says] = $shown[$lang]['points'][$n];
                // The words that stand beside a price belong to it: "plus VAT", "a month".
                $says = implode(' · ', array_filter([$says, $line['note'][$lang] ?? '']));
                $quotes[$line['id']] = ['group' => $line['group'], 'by' => isset($line['who']) ? ($line['who'] === $this->page->owner ? 'me' : 'them') : null,
                    'text' => $name === $says ? $says : "{$name}: {$says}", 'lang' => $lang, 'day' => $line['value']['date'] ?? null];
            }
        }

        return $quotes;
    }

    /** @return list<array<string, string>> the names of those who said yes, each by language */
    public function people(): array
    {
        return array_values(array_filter(array_intersect_key(array_column($this->page->body()['people'] ?? [], 'name', 'id'), array_flip($this->page->others))));
    }

    /** @return list<array<string, string>> what its lines are about, each by language */
    public function things(): array
    {
        return array_values(array_filter(array_column($this->page->agreedBody()['points'], 'label')));
    }

    /** @param  array<string, string>  $words */
    public static function in(array $words, string $lang): string
    {
        return $words[$lang] ?? $words['en'] ?? array_values($words)[0] ?? '';
    }
}
