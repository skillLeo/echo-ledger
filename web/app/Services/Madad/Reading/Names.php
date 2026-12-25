<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Services\Madad\Facts\Line;
use App\Services\Madad\Facts\Nearby;
use App\Services\Madad\Facts\Words;
use App\Services\Madad\KeyFacts\Text;

/** Where a line names the topics of a source. All their names and words are looked for at once, however many there are. */
final class Names
{
    /** @var array<string, array<string, list<array{0: array-key, 1: list<string>, 2: bool}>>> by the language a line is read in */
    private array $index = [];

    /** @param  array<string, NamedTopic>  $topics */
    public function __construct(private readonly array $topics) {}

    /**
     * What [$line] names, in the order it stands. Of names that share a word the longer one is meant: "the app store" is not
     * the app. Several topics can have one name.
     *
     * @return list<Named>
     */
    public function in(Line $line): array
    {
        $lang = $line->lang();
        $places = [];
        foreach (Words::find($this->index[$lang] ??= $this->ready($lang), $line->text, $lang) as [$from, $to, $key]) {
            $places["{$from} {$to}"][(string) $key] = $this->topics[$key];
        }
        $named = [];
        foreach ($places as $place => $topics) {
            [$from, $to] = array_map(intval(...), explode(' ', $place));
            $named[] = new Named($from, $to, array_values($topics));
        }
        $isPart = static fn (Named $one): bool => array_any($named, static fn (Named $other): bool => $other->from < $one->to && $other->to > $one->from && $other->to - $other->from > $one->to - $one->from);
        $named = array_values(array_filter($named, static fn (Named $one): bool => ! $isPart($one)));
        usort($named, static fn (Named $a, Named $b): int => $a->from <=> $b->from);

        return $named;
    }

    /**
     * Each name as it is and as one or many of it: "menus" for "menu", "landing pages" for "landing page".
     *
     * @return array<string, list<array{0: array-key, 1: list<string>, 2: bool}>>
     */
    private function ready(string $lang): array
    {
        $names = [];
        foreach ($this->topics as $key => $topic) {
            foreach ($topic->all() as $name) {
                $words = array_map(static fn ($token): string => $token->word, Text::tokens($name, $lang));
                while (count($words) > 1 && Nearby::isOnly(['before_thing'], $words[0], $lang)) {
                    array_shift($words); // "The app" is meant by "an app" and "your app" too.
                }
                $names[$key][] = $name;
                $names[$key][] = implode(' ', $words);
                $last = array_pop($words);
                foreach ($last === null ? [] : Words::oneAndMany($last, $lang) as $other) {
                    $names[$key][] = implode(' ', [...$words, $other]);
                }
            }
        }

        return Words::index($names, $lang);
    }
}
