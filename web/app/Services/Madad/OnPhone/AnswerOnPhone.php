<?php

declare(strict_types=1);

namespace App\Services\Madad\OnPhone;

use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Answering\AnswerPage;
use App\Services\Madad\Answering\AnswerWords;
use App\Services\Madad\Answering\CannotAnswer;
use App\Services\Madad\Shown\Clock;
use Closure;

/**
 * The answer to a page for the phone of its owner (docs/MADAD_API.md, AG-13), with the rules of Answering\AnswerPage: each change with
 * what stood there, what it would be, and the three ways to answer it. What the call and their own rules say is for the owner alone.
 *
 * @phpstan-import-type Asked from AnswerPage
 */
final readonly class AnswerOnPhone
{
    private const NO_REASONS = Page::REASONS;

    /** @param  Closure(int|null): string  $when  a moment as its owner reads it */
    public function __construct(private AnswerPage $answer, private string $language, private Closure $when) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $page = $this->answer->page;
        $state = $page->state();
        $screen = match (true) {
            $state->isAgreed() => 'agreed',
            $state === State::TakenBack, $state === State::Closed => 'ended',
            $state === State::No => 'no',
            $state === State::Changes => 'changes',
            $state->isOut() => 'waiting',
            default => 'draft',
        };
        $asked = $screen === 'changes' ? $this->answer->asked($this->language) : [];
        $askers = array_values(array_unique(array_column($asked, 'person')));
        [$title, $text] = $this->top($screen, $asked, $askers);

        return [
            'page' => $this->answer->pageId,
            'screen' => $screen,
            'version' => $page->version(),
            'seen' => $page->standing(),
            'project' => $this->answer->project(),
            'project_id' => $this->answer->projectId(),
            'recording' => $this->answer->recordingId(),
            'person' => implode(', ', array_map(fn (string $person): string => $this->answer->name($person, $this->language), $askers ?: $page->others)),
            'at' => $screen === 'agreed' ? ($this->when)($this->answer->lastAt()) : ($askers === [] ? '' : ($this->when)($this->answer->answeredAt($askers[0]))),
            'title' => $title,
            'text' => $text,
            'at_once' => $screen === 'changes' && $this->answer->canAgreeAtOnce(),
            // More than one person asked: one text goes to all of them, so the app writes none.
            'fair' => $screen === 'changes' && count($this->answer->whoSaid('changes')) === 1,
            'changes' => array_map($this->change(...), $asked),
            'lines' => in_array($screen, ['agreed', 'waiting'], true) ? $this->lines() : [],
            'late' => $screen === 'waiting' && $this->answer->isLate(),
            'words' => ['send' => $this->say('send', ['version' => (string) ($page->version() + 1)]), ...PhoneWords::ofAnswer($this->language, implode(', ', array_map(fn (string $person): string => $this->answer->name($person, $this->language), $askers ?: $page->others)))],
        ];
    }

    /**
     * @param  list<Asked>  $asked
     * @param  list<string>  $askers
     * @return array{0: string, 1: string}
     */
    private function top(string $screen, array $asked, array $askers): array
    {
        $page = $this->answer->page;
        $name = fn (string $person): string => $this->answer->name($person, $this->language);

        if ($screen === 'changes') {
            $isOne = count($askers) === 1;

            return [$isOne ? AnswerWords::count($this->language, 'asks', count($asked), $this->isolated(['person' => $name($askers[0])])) : AnswerWords::count($this->language, 'asks_all', count($asked)),
                $this->answer->canAgreeAtOnce() ? PhoneWords::own($this->language)['rest_yes'] : $this->say('nothing_yet')];
        }
        if ($screen === 'no') {
            $person = $this->answer->whoSaid('no')[0] ?? $page->others[0];
            $why = $page->answerOf($person);
            $reason = (int) array_search($why['data']['reason'] ?? '', self::NO_REASONS, true);
            $words = trim((string) ($why['data']['words'] ?? ''));

            return [$this->say('no_'.$reason, ['person' => $name($person)]), implode("\n", array_filter([$words === '' ? '' : "“{$words}”", $this->say('no_at', ['when' => ($this->when)($why['at'] ?? null)])]))];
        }

        return match ($screen) {
            'agreed' => [$this->say(count($page->others) === 1 ? 'both_yes' : 'all_yes'), $this->say('agreed_at', ['version' => (string) $page->version(), 'when' => ($this->when)($this->answer->lastAt())])],
            'ended' => [$this->say($page->state() === State::Closed ? 'ended_close' : 'ended_back'), $this->say('ended_text')],
            default => [count($page->others) === 1 ? $this->say('wait', ['person' => $name($page->others[0])]) : $this->say('wait_all'), $this->say($this->answer->isLate() ? 'wait_late' : 'wait_text')],
        };
    }

    /**
     * @param  Asked  $one
     * @return array<string, mixed>
     */
    private function change(array $one): array
    {
        $person = ['person' => $this->answer->name($one['person'], $this->language)];
        $isNew = $one['kind'] === 'add';
        $keeps = match (true) {
            $isNew => $this->say('keep_out'),
            $one['old'] !== '' && mb_strlen($one['old']) <= 34 => $this->say('keep_old', ['old' => $one['old']]),
            default => $this->say('keep'),
        };

        return [
            'id' => $one['id'],
            'about' => implode(' · ', array_filter([$isNew ? $this->say('new_line') : '', $one['about']])) ?: $this->say('says_now'),
            'why' => $this->say('why_'.$one['why'], $person),
            'voice' => $one['isSpoken'] ? $this->say('by_voice', $person) : '',
            'old' => $one['old'],
            'new' => $one['new'] !== '' ? $one['new'] : $this->say('goes'),
            'goes' => $one['new'] === '',
            // In another language the page would say this: it is read before it is accepted.
            'also' => array_values($one['also']),
            'does' => [...$one['does'], ...array_map(fn (string $need): string => $this->say('only_if', ['what' => $need]), $one['needs']), ...($one['isWords'] && $one['kind'] !== 'remove' ? [$this->say('exact_words')] : [])],
            'call' => $this->call($one),
            'rules' => array_map(fn (array $rule): array => ['text' => $this->say($rule['breaks'] ? 'rule_breaks' : 'rule_limit').' “'.$rule['text'].'”', 'breaks' => $rule['breaks']], $this->answer->rulesOf($one['person'], $one['id'])),
            'ways' => [['do' => 'accept', 'text' => $this->say('accept')], ['do' => 'keep', 'text' => $keeps], ...($one['fields'] === [] ? [] : [['do' => 'offer', 'text' => $this->say('offer')]])],
            'fields' => array_map(fn (string $part): array => ['part' => $part, 'name' => $this->say('f_'.$part).($part === 'money' ? ' · '.$one['unit'] : ''), 'now' => (string) ($one['typed'][$part] ?? $one['now'][$part] ?? '')], $one['fields']),
        ];
    }

    /**
     * What was said in the call, for the owner alone. A place the hearing was not sure of says so.
     *
     * @param  Asked  $one
     * @return list<array{text: string, quote: string, start_ms: int|null}>
     */
    private function call(array $one): array
    {
        if ($this->answer->recordingId() === null) {
            return []; // which call it was is not known here
        }
        $said = $this->answer->saidOf($one['person'], $one['id'], $this->language);
        $only = static fn (string $text): array => [['text' => $text, 'quote' => '', 'start_ms' => null]];
        if ($said === null) {
            return $only($this->say('call_words'));
        }
        if (! $said['hasCall']) {
            return $only($this->say('call_none'));
        }
        $places = [];
        foreach (array_filter([$said['new'], $said['old']]) as $place) {
            $places[] = ['text' => $this->say('call_said', ['what' => $place['says'], 'minute' => Clock::at($place['start_ms'])]).($place['sure'] ? '' : ' '.$this->say('call_unsure')), 'quote' => $place['quote'], 'start_ms' => $place['start_ms']];
        }
        $until = $said['until'] === null ? [] : $only($this->say('call_until', ['minute' => Clock::at($said['until'])]));

        return [...($places !== [] ? $places : $only($this->say('call_not'))), ...$until];
    }

    /** @return list<array{name: string, value: string}> the page as it stands, line by line */
    private function lines(): array
    {
        $rows = [];
        foreach ((new PageLook($this->answer->page, $this->answer->page->owner, $this->language))->groups() as $group) {
            foreach ($group['lines'] as $line) {
                $rows[] = ['name' => implode(' · ', array_filter([$line['who'], $line['about']])), 'value' => implode(' · ', array_filter([$line['says'], $line['more']]))];
            }
        }

        return $rows;
    }

    /** @return array<string, mixed> what is said when a press changed nothing */
    public function refused(CannotAnswer $no): array
    {
        return ['message' => $this->say($no->word, $no->with), 'code' => $no->word, 'field' => $no->change === 'note' ? 'note' : null, 'change' => $no->change,
            'rules' => array_values(array_unique(array_column($no->rules, 'text'))), 'sure' => implode(',', array_column($no->rules, 'key')), 'sure_text' => $no->rules === [] ? '' : $this->say('sure')];
    }

    /** @param  array<string, string>  $with */
    private function say(string $key, array $with = []): string
    {
        return AnswerWords::say($this->language, AnswerWords::of($this->answer->page->kind, $key), $this->isolated($with));
    }

    /**
     * @param  array<string, string>  $with
     * @return array<string, string>
     */
    private function isolated(array $with): array
    {
        return array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with);
    }
}
