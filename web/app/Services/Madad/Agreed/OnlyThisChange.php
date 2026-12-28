<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Pack\Known;
use App\Services\Madad\Signing\SignSwitch;
use App\Services\Madad\TwoValues;
use Illuminate\Support\Carbon;

/**
 * "Send a page with only this change": both sides said yes to a page, and in a later call something else was said about one line of
 * it. The page stands until the other side says yes to a new one, so "What now?" offers one with that line and with what is counted
 * from it, and with nothing else.
 *
 * It is offered only for words of that call that the person has looked at: a number that was only heard goes on no page. What cannot
 * be written without asking ("about 4,500", another tax, a day without its date, called off) is not offered: that is a page of its
 * own, made as every other one.
 *
 * @phpstan-import-type Change from AgreedMemory
 *
 * @phpstan-type Offer array{page: string, version: int, line: string, topic: array{id: string, names: array<string, string>}, fact: string, was: array<string, mixed>, now: array<string, mixed>|null, looked: bool}
 */
final readonly class OnlyThisChange
{
    /** @param  bool  $signs  whether its owner has the pages on which agreements are signed */
    private function __construct(private Known $known, private bool $signs) {}

    /**
     * What can be offered after the call [$recordingId]. `looked` is false while the person has not looked at the words: then there is
     * no `now`, and making the page is refused. It only reads.
     *
     * @return list<Offer>
     */
    public static function offers(Client $file, string $recordingId): array
    {
        $of = self::for($file);
        $offers = [];
        foreach ($of->known->changes as $change) {
            $fact = $change['fact'];
            $topic = $of->known->topics[$change['topic_id']] ?? null;
            if ($of->pageOf($change) === null || $fact === null || $topic === null || $fact['source']['recording_id'] !== $recordingId) {
                continue;
            }
            $looked = $fact['checked'] && ! $fact['in_doubt'];
            if ($looked && $of->draft($change) === null) {
                continue;
            }
            $offers[] = ['page' => $change['line']['page'], 'version' => $change['line']['version'], 'line' => $change['line']['line'], 'topic' => ['id' => $topic['slug'], 'names' => $topic['names']], 'fact' => $fact['id'],
                'was' => Known::value($change['line']['values'][0]), 'now' => $looked ? Known::value($fact['value'] ?? []) : null, 'looked' => $looked];
        }

        return $offers;
    }

    /**
     * Makes that page as a draft: nobody has it before its owner sends it. Pressed twice it is one page. Null when there is nothing to
     * offer any more: the page was replaced, the words were fixed, or nobody has looked at them.
     *
     * @return string|null the id of the new page
     */
    public static function make(Client $file, string $pageId, string $factId): ?string
    {
        $of = self::for($file);
        $change = array_find($of->known->changes, static fn (array $one): bool => $one['line']['page'] === $pageId && ($one['fact']['id'] ?? null) === $factId);
        $fact = $change['fact'] ?? null;
        $draft = $change === null || $fact === null || ! $fact['checked'] || $fact['in_doubt'] ? null : $of->draft($change);

        return $draft === null ? null : $of->known->door->addPage($draft->body(), $draft->owner, $draft->others, $draft->kind, $fact['source']['recording_id'], once: true);
    }

    private static function for(Client $file): self
    {
        $owner = User::query()->find($file->user_id);

        return new self(Known::of($file), $owner !== null && app(SignSwitch::class)->isOn($owner, (int) $file->workspace_id));
    }

    /**
     * The page that a change is about. None for an agreement while its owner cannot sign: the next version of it could not be opened.
     *
     * @param  Change  $change
     */
    private function pageOf(array $change): ?AgreedPage
    {
        $page = array_find($this->known->pages, static fn (AgreedPage $page): bool => $page->id === $change['line']['page']);

        return $page?->page->kind === Kind::Agreement && ! $this->signs ? null : $page;
    }

    /** @param  Change  $change */
    private function draft(array $change): ?Page
    {
        $fact = $change['fact'];
        $agreed = $this->pageOf($change);
        $call = $fact === null ? null : CaptureSession::query()->withoutGlobalScopes()->whereKey($fact['source']['recording_id'])->where(['client_id' => $this->known->door->projectId, 'deleted_at' => null])->first(['id', 'started_at']);
        if ($fact === null || $agreed === null || $call?->started_at === null) {
            return null;
        }
        try {
            $body = $agreed->page->agreedBody();
            $line = array_column($body['points'], null, 'id')[$change['line']['line']];
            $value = $this->valueFor($line['value'] ?? [], $fact['value'] ?? [], $change);
            if ($value === null) {
                return null;
            }
            $after = Body::withChanges($body, Body::changes([['id' => 'only-this', 'line' => $line['id'], 'kind' => 'change', 'why' => 'said', 'value' => $value]]));
            // Code wrote it again, from words of a call that the person looked at. Another line that was counted from it is as it was.
            $points = array_map(static fn (array $one): array => $one['id'] === $line['id'] && Body::isAsMade($body, $line) ? [...$one, 'made' => Body::mark($one)] : $one, $after['points']);
            $at = Carbon::parse($call->started_at)->setTimezone($this->known->zone);
            // A page as strong as the one it is to replace: a yes on a page does not change what was signed.
            $draft = Page::draft([...$after, 'points' => self::only($body['points'], $points), 'call' => ['day' => $at->toDateString(), 'time' => $at->format('H:i'), 'zone' => $this->known->zone]],
                $agreed->page->owner, $agreed->page->others, $agreed->page->kind);
        } catch (Refused) {
            return null;
        }

        return $draft;
    }

    /**
     * What the line says now, in the fields of a page; null when the words of the call leave something open.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $said
     * @param  Change  $change
     * @return array<string, int|string>|null
     */
    private function valueFor(array $old, array $said, array $change): ?array
    {
        $deal = $this->known->deals[$change['topic_id']]['value'] ?? [];
        $isOther = static fn (string $of): bool => isset($said[$of]) && $said[$of] !== ($deal[$of] ?? null);
        if (($said['soft'] ?? false) || $isOther('tax') || $isOther('per')) {
            return null;
        }
        $number = $said['value'] ?? null;

        return match ($said['kind'] ?? null) {
            'amount' => $this->money($old, $said),
            'percent' => is_int($number) && isset($old['percent']) ? ['percent' => $number] : null,
            'date', 'day', 'weekday' => isset($said['due'], $old['date']) ? ['date' => $said['due']] : null,
            'time' => is_int($number) && isset($old['time']) && in_array($said['unit'] ?? null, ['am', 'pm'], true)
                ? ['time' => sprintf('%02d:%02d', intdiv($number, 60) % 12 + ($said['unit'] === 'pm' ? 12 : 0), $number % 60)] : null,
            default => null,
        };
    }

    /**
     * Money in the page's own unit, when the words name no other one: "4,500 riyals" beside SAR is SAR.
     *
     * @param  array<string, mixed>  $old
     * @param  array<string, mixed>  $said
     * @return array{money: int, unit: string}|null
     */
    private function money(array $old, array $said): ?array
    {
        $number = $said['value'] ?? null;
        if (! isset($old['money'], $old['unit']) || ! (is_int($number) || is_float($number))) {
            return null;
        }
        $coins = $number * 10 ** PageMoney::places($old['unit']);
        $isSameMoney = TwoValues::isSame(['kind' => 'amount', 'value' => $number, 'unit' => $old['unit']], array_diff_key($said, ['per' => 0, 'tax' => 0, 'due' => 0]));

        return $isSameMoney && abs($coins - round($coins)) < 0.000001 ? ['money' => (int) round($coins), 'unit' => $old['unit']] : null;
    }

    /**
     * The lines that are not as they were, and those they are counted from: "50% first" says nothing without its price.
     *
     * @param  list<array<string, mixed>>  $before
     * @param  list<array<string, mixed>>  $after
     * @return list<array<string, mixed>>
     */
    private static function only(array $before, array $after): array
    {
        $before = array_column($before, null, 'id');
        $lines = array_column($after, null, 'id');
        $keep = array_filter($lines, static fn (array $line): bool => ! Body::same($line, $before[$line['id']] ?? []));
        do {
            $many = count($keep);
            foreach ($keep as $line) {
                $keep += array_intersect_key($lines, array_flip(Body::countedFrom($line)));
            }
        } while (count($keep) > $many);

        return array_values(array_intersect_key($lines, $keep));
    }
}
