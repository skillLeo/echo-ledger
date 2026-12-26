<?php

declare(strict_types=1);

namespace Tests\Unit\Madad\Agreed\Support;

use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use Closure;

/** One life of a page out of the shared table agreed_page.json: every press in its order, and what is true at the end. */
final class Story
{
    public Page $page;

    /** What the owner saw at the last "look". */
    private string $then = '';

    /** @param  array<string, array<string, mixed>>  $pages  the pages of the table, by name */
    public function __construct(private readonly array $pages, string $page, string $owner, array $others, string $kind)
    {
        $this->page = Page::draft($pages[$page], $owner, $others, Kind::from($kind));
    }

    /** The word of the table for what a press led to: a state, or "refused: " and the reason. */
    public static function attempt(Closure $press): mixed
    {
        try {
            $got = $press();
        } catch (Refused $refused) {
            return 'refused: '.$refused->reason->value;
        }

        return $got instanceof State ? $got->value : $got;
    }

    /** @param  array<string, mixed>  $with */
    public function press(string $what, array $with): string
    {
        $page = $this->page;
        if ($what === 'look') {
            $this->then = $page->standing();

            return $page->state()->value;
        }
        // The owner answers what stands there, everybody else the page itself.
        $seen = $with['seen'] ?? 'now';
        $with['seen'] = match (true) {
            $seen === 'v1' => PageText::fingerprint($page->versions()[0]),
            $seen === 'then' => $this->then,
            default => in_array($what, ['reply', 'send_new_version'], true) ? $page->standing() : $page->fingerprint(),
        };
        if (in_array($what, ['opened', 'take_back', 'close', 'take_answer_back'], true)) {
            unset($with['seen']);
        }
        if (isset($with['body'])) {
            $with['body'] = $this->pages[$with['body']];
        }
        if (isset($with['code_ok'])) {
            $with['codeOk'] = $with['code_ok'];
            unset($with['code_ok']);
        }

        return self::attempt(fn (): State => $page->{lcfirst(str_replace('_', '', ucwords($what, '_')))}(...$with));
    }

    /**
     * What the table asks about the end, answered in its own words.
     *
     * @param  array<string, mixed>  $asked
     * @return array<string, mixed>
     */
    public function end(array $asked): array
    {
        $page = $this->page;
        $agreed = $page->state()->isAgreed();
        $lines = array_column(($agreed ? $page->agreedBody() : $page->body())['points'], null, 'id');
        $memory = $page->forMemory();
        $of = fn (string $field): array => array_combine(array_keys($asked[$field]), array_map(fn (string $line): mixed => match ($field) {
            'text' => $lines[$line]['text']['en'] ?? null,
            'tag', 'topic' => $lines[$line][$field] ?? null,
            default => $lines[$line]['value'][$field] ?? null,
        }, array_keys($asked[$field])));
        $end = [];
        foreach ($asked as $key => $want) {
            $end[$key] = match ($key) {
                'state' => $page->state()->value,
                'version' => $page->version(),
                'events' => count($page->events()),
                'money', 'date', 'text', 'tag', 'topic' => $of($key),
                'memory' => implode(', ', array_unique(array_map(fn (array $one): string => $one['strength']->value, $memory))) ?: null,
                'remembered' => array_column($memory, 'line'),
                'not_in_memory' => array_values(array_diff($want, array_column($memory, 'topic'))),
            };
        }

        return $end;
    }
}
