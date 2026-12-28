<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

/** A page that everybody said yes to, as the door of a project (ProjectFacts) gives it for what is remembered of it. */
final readonly class AgreedPage
{
    /**
     * @param  string  $id  that of its first version
     * @param  string|null  $recordingId  the call it is from; null when it was made without one, and when the call is gone
     */
    public function __construct(public string $id, public string $fileId, public Page $page, public ?string $recordingId = null) {}

    /**
     * The moment of the last yes: before it nothing was agreed. Whoever asked for changes that were all accepted had said yes to them
     * before; for them it is the moment at which the version with these changes went out.
     */
    public function at(): int
    {
        return max(array_map(fn (string $person): int => (int) ($this->page->answerOf($person)['at'] ?? $this->sentAt() ?? 0), $this->page->others));
    }

    /** The moment at which its owner sent the version that everybody said yes to: the owner's own word for it. */
    public function sentAt(): ?int
    {
        return array_find(array_reverse($this->page->events()), fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $this->page->version())['at'] ?? null;
    }

    public function strength(): Strength
    {
        return $this->page->state() === State::Signed ? Strength::Signed : Strength::Confirmed;
    }

    /**
     * Who said yes, as the page names them.
     *
     * @return list<string>
     */
    public function names(string $lang): array
    {
        $names = array_column($this->page->body()['people'] ?? [], 'name', 'id');

        return array_values(array_filter(array_map(static fn (string $person): string => self::in($names[$person] ?? [], $lang), $this->page->others)));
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
