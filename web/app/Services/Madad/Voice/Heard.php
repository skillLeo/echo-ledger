<?php

declare(strict_types=1);

namespace App\Services\Madad\Voice;

/**
 * One spoken message as it is kept once its sound is gone: what each of the two engines heard, and where the model points in the
 * words of the first one. The model gives no value and no yes: SaidChanges reads those out of the words.
 *
 * @phpstan-type Point array{line: string, words: string, about: string, do: 'add'|'change'|'remove', why: 'said'|'want', needs: list<int>, group: string, who: string}
 */
final readonly class Heard
{
    /** One answer takes no more changes (Agreed\PageChanges). */
    public const MOST = 20;

    /**
     * @param  list<Point>  $points  `line` is the number of a line of the page, empty for a new one; `needs` are numbers of this list
     * @param  string  $question  the words with which they only ask something; empty when they do not
     */
    public function __construct(public string $first, public string $second, public array $points = [], public string $question = '') {}

    /**
     * What came from the model or from our own row, with only what a point can have. What is none is left out.
     *
     * @param  array<mixed>  $points
     */
    public static function of(string $first, string $second, array $points, mixed $question = ''): self
    {
        $clean = [];
        $places = [];
        foreach (array_slice(array_values($points), 0, self::MOST) as $n => $point) {
            $text = static fn (string $name): string => is_array($point) && is_string($point[$name] ?? null) ? trim($point[$name]) : '';
            if ($text('words') === '' || ! in_array($text('do'), ['add', 'change', 'remove'], true) || preg_match('/\A\d{0,3}\z/', $text('line')) !== 1 || ($text('line') === '') !== ($text('do') === 'add')) {
                continue;
            }
            $places[$n] = count($clean);
            $clean[] = ['line' => $text('line'), 'words' => $text('words'), 'about' => $text('about'), 'do' => $text('do'), 'why' => $text('why') === 'said' ? 'said' : 'want',
                'needs' => array_values(array_filter(is_array($point['needs'] ?? null) ? $point['needs'] : [], is_int(...))), 'group' => $text('group'), 'who' => $text('who')];
        }
        foreach ($clean as &$point) {
            // What it hangs on and is no point stays named: then this one is no change either (SaidChanges).
            $point['needs'] = array_map(static fn (int $need): int => $places[$need] ?? -1, $point['needs']);
        }

        return new self($first, $second, $clean, is_string($question) ? trim($question) : '');
    }

    /** @return array{first: string, second: string, points: list<Point>, question: string} */
    public function toArray(): array
    {
        return ['first' => $this->first, 'second' => $this->second, 'points' => $this->points, 'question' => $this->question];
    }
}
