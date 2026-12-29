<?php

declare(strict_types=1);

namespace App\Services\Madad\Facts;

use App\Services\Madad\KeyFacts\Beside;
use App\Services\Madad\KeyFacts\Text;
use App\Services\Madad\KeyFacts\Token;
use Closure;

/**
 * One statement that two engines heard differently: "by 21 August", "by 25 August". It is no fact, and nobody but the person can say
 * which one is right. So it stands apart from all that is known, with both readings, until they do.
 */
final readonly class TwoWays
{
    /** Longer words are no reading a person can compare. */
    private const int LONGEST = 300;

    /**
     * @param  Found  $first  as the first engine heard it, whose words the transcript shows
     * @param  string  $words  what the second one heard there
     * @param  Found|null  $second  the same as a fact; null when its words are none: "we can not do it for 5,000"
     */
    public function __construct(public Found $first, public string $words, public ?Found $second) {}

    /** The same with another thing it is about, or with none. */
    public function about(?string $topic): self
    {
        return $topic === $this->first->topic ? $this : new self($this->first->about($topic), $this->words, $this->second?->about($topic));
    }

    /**
     * The columns of client_facts: those of the first reading, and the second one beside it.
     *
     * @param  Closure(Found): array<string, mixed>  $source  the columns only the caller knows
     * @return array<string, mixed>
     */
    public function columns(Closure $source): array
    {
        $other = $this->second === null ? null : [...$this->second->columns(), ...$source($this->second)];

        return [...$this->first->columns(), ...$source($this->first), 'proof_state' => 'doubt',
            'second' => $other === null ? ['quote' => $this->words] : ['quote' => $other['quote'], 'quote_start' => $other['quote_start'], 'quote_end' => $other['quote_end'], 'value' => $other['value'], 'status' => $other['status'], 'answer' => $other['answer']]];
    }

    /**
     * The words of [$other] that stand where [$quote] stands in its own line: from the word behind the last one that both have before it to
     * the word before the first one that both have after it, and never more than the sentence.
     */
    public static function beside(Span $quote, Line $other): Span
    {
        $lang = $quote->line->lang();
        [$own, $there] = [Text::tokens($quote->line->text, $lang), Text::tokens($other->text, $lang)];
        $beside = new Beside($own, $there);
        [$before, $in, $after] = [0, [], count($there)];
        foreach ($own as $i => $token) {
            if (! $beside->blocks[$beside->block(true, $i)]['equal']) {
                continue;
            }
            $at = $beside->other(true, $i)[0];
            if ($token->end <= $quote->from) {
                $before = $at + 1;
            } elseif ($token->start < $quote->to) {
                $in[] = $at;
            } else {
                $after = $at;
                break;
            }
        }
        if ($in === []) {
            return self::short(new Span($other, 0, mb_strlen($other->text, 'UTF-8')), $there);
        }
        [$from, $to] = Sentences::around($other->text, $there[$in[0]]->start, $there[end($in)]->end, clauses: false);

        return self::short(new Span($other, max($from, $there[$before]->start), $after < count($there) && $there[$after]->start < $to ? $there[$after - 1]->end : $to), $there);
    }

    /** @param  list<Token>  $tokens */
    private static function short(Span $words, array $tokens): Span
    {
        $last = array_find(array_reverse($tokens), static fn (Token $token): bool => $token->end <= $words->from + self::LONGEST);

        return $words->to - $words->from <= self::LONGEST || $last === null ? $words : new Span($words->line, $words->from, max($words->from, $last->end));
    }
}
