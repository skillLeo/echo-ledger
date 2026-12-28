<?php

declare(strict_types=1);

namespace App\Services\Madad\Checking;

use App\Models\ClientPageCheck;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * What the owner did with a page before it is sent, saved with every press, so a closed tab loses nothing. A line is known by its
 * id and never by its place: when the call is written down better, another line gets another id and no tap lands on it.
 *
 * @phpstan-import-type Value from \App\Services\Madad\Agreed\Draft\Point
 *
 * `written`: by label or text, the language that was written for the owner to go with their own words. `together`: the questions of the
 * line that were answered with one tap.
 *
 * @phpstan-type OnLine array{mark?: string, value?: Value, who?: string, label?: array<string, string>, text?: array<string, string>, written?: array<string, string>, done?: list<string>, together?: list<string>, out?: bool, new?: bool}
 * @phpstan-type Added array{id: string, group: string, from: string, who?: string, label?: array<string, string>, text?: array<string, string>, value?: Value, written?: array<string, string>, asks?: string}
 * @phpstan-type Typed array<string, string|array<string, string>>
 * @phpstan-type Work array{lines?: array<string, OnLine>, added?: list<Added>, left?: list<string>, them?: string, open?: array{what: string, typed: Typed}, page?: array{id: string, seen: string}}
 */
final class OwnerWork
{
    /** Two presses at the same moment come one after the other. */
    private const WAIT_SECONDS = 5;

    /** @return Work */
    public static function of(string $draftId): array
    {
        return self::row($draftId)->work ?? [];
    }

    /**
     * One press: [$change] gets what is there and gives what is there after it. What it throws changes nothing.
     *
     * @param  Closure(Work): Work  $change
     * @return Work
     */
    public static function change(string $draftId, Closure $change): array
    {
        try {
            return Cache::lock('madad-page-check:'.$draftId, 30)->block(self::WAIT_SECONDS, static function () use ($draftId, $change): array {
                $work = $change(self::of($draftId));
                DB::transaction(static function () use ($draftId, $work): void {
                    $row = ClientPageCheck::query()->withoutGlobalScopes()->lockForUpdate()->find($draftId) ?? throw new CannotCheck('not_now');
                    $row->fill(['work' => $work])->save();
                });

                return $work;
            });
        } catch (LockTimeoutException) {
            throw new CannotCheck('busy');
        }
    }

    private static function row(string $draftId): ClientPageCheck
    {
        return ClientPageCheck::query()->withoutGlobalScopes()->find($draftId) ?? throw new CannotCheck('not_now');
    }
}
