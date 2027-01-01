<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Models\ShareLink;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Support\EmailAddress;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * What other people still have of somebody whose account is erased (AccountEraser): items in their bells, a link or an
 * invitation that names the address, a reset, a mail that could not be sent. The Privacy Policy keeps an event, and of a
 * payment its reference and amount; never who it was.
 *
 * It is found by the row's own link to the account (notifications.actor_id), or by the whole address where a row is made of
 * one; never by a name in its words. Each row is on its own: one that cannot be changed is reported, without what it says,
 * and holds up neither the others nor the erasure.
 */
final class ErasedPeople
{
    /** An address in an item's words. */
    private const ADDRESS = '[^\s()<>]+@[^\s()<>]+';

    /** What comes after the person at the start of an item that stays: a request's, a card payment's, the mail server's. */
    private const AFTER_WHO = ' (?:· |cancelled their |paid |has |was refunded\.|opened a dispute |\(Freemius |changed )';

    /** Everything of [$user], whose account goes now. */
    public function forget(User $user): void
    {
        $this->inBells($user->id);
        // These cannot be found again once the address is gone, so a short fault is waited for.
        foreach (self::addressesOf($user) as $email) {
            self::quietly(fn () => $this->inLinks($email), tries: 3);
            foreach (['workspace_invitations', 'password_reset_tokens', 'email_codes'] as $table) {
                self::quietly(fn () => $this->madeOfAddress($table, $email), tries: 3);
            }
            self::quietly(fn () => $this->inFailedJobs($email), tries: 3);
        }
        // Old devices that were put together with a newer one (2026_11_28_000007), with their names and internet addresses.
        self::quietly(fn () => DB::table('device_merges')->where('device->user_id', $user->id)->delete(), tries: 3);
    }

    /**
     * The addresses others may have [$user] under: the account's, and the one before it that the account still knows
     * (EmailChange), unless somebody else has an account with that one by now.
     *
     * @return list<string>
     */
    public static function addressesOf(User $user): array
    {
        $before = (string) $user->email_restore_address;
        $theirs = $before !== '' && ! User::query()->whereKeyNot($user->id)->whereIn('email', EmailAddress::spellings($before))->exists();

        return [(string) $user->email, ...($theirs ? [$before] : [])];
    }

    /** Items about accounts that are gone by now: one that could not be changed then, or was written since. Reads the index only. */
    public function leftovers(): void
    {
        self::quietly(function (): void {
            $last = 0;
            while (($gone = (int) self::aboutNobody()->where('actor_id', '>', $last)->orderBy('actor_id')->value('actor_id')) > 0) {
                $this->inBells($last = $gone);
            }
        });
    }

    /**
     * Once for the accounts erased before (the migration, and `echoledger:forget-erased` to do it again): every item gets the
     * person it is about, [$step] rows at a time, and then what is about nobody any more is cleaned or goes. Never throws, and
     * changes nothing the second time.
     *
     * @return int how many items and rows were about an account that is gone
     */
    public function cleanUp(int $step = 500): int
    {
        self::quietly(fn () => DB::table('notifications')->whereNull('actor_id')
            ->select(['id', 'data->viewData->actor_id as actor', 'data->viewData->kind as kind', 'data->viewData->url as url'])
            ->chunkById(max(1, $step), function (Collection $items): void {
                foreach ($items->groupBy(fn (object $item): int => self::personOf($item->actor, $item->kind, $item->url)) as $person => $theirs) {
                    if ($person > 0) {
                        DB::table('notifications')->whereIn('id', $theirs->pluck('id'))->update(['actor_id' => $person]);
                    }
                }
            }, 'id'));
        $about = 0;
        self::quietly(function () use (&$about): void {
            $about = self::aboutNobody()->count();
        });
        $this->leftovers();

        $noAccount = fn (string $column): Closure => fn (Builder $q) => $q->select(DB::raw('1'))->from('users')->whereColumn('users.email', $column);
        // An invitation is read by nobody once it was accepted, and a reset helps nobody without an account.
        self::quietly(function () use (&$about, $noAccount): void {
            $about += DB::table('workspace_invitations')->whereNotNull('accepted_at')->whereNotExists($noAccount('workspace_invitations.email'))->delete();
        });
        self::quietly(function () use (&$about, $noAccount): void {
            $about += DB::table('password_reset_tokens')->whereNotExists($noAccount('password_reset_tokens.email'))->delete();
        });
        self::quietly(function () use (&$about): void {
            foreach (DB::table('device_merges')->get(['id', 'device->user_id as person']) as $merge) {
                $about += DB::table('users')->where('id', (int) $merge->person)->exists() ? 0 : DB::table('device_merges')->where('id', $merge->id)->delete();
            }
        });

        return $about;
    }

    /**
     * Whom an item is about, from what it carries: its actor_id, else the customer's page it opens (unusual use and a few of a
     * payment had no more). 0: nobody.
     */
    public static function personOf(mixed $actor, mixed $kind = null, mixed $url = null): int
    {
        if (is_int($actor) || (is_string($actor) && ctype_digit($actor))) {
            return (int) $actor;
        }
        $theirs = in_array($kind, ['unusual_usage', 'upgrade_requested'], true) && preg_match('~/customers/(\d+)(?:[/?#]|$)~', (string) $url, $page) === 1;

        return $theirs ? (int) $page[1] : 0;
    }

    private static function aboutNobody(): Builder
    {
        return DB::table('notifications')->where('actor_id', '>', 0)
            ->whereNotExists(fn (Builder $q) => $q->select(DB::raw('1'))->from('users')->whereColumn('users.id', 'notifications.actor_id'));
    }

    /** Every item about [$person] in the bells of others: without them, or gone. */
    private function inBells(int $person): void
    {
        self::quietly(function () use ($person): void {
            foreach (DatabaseNotification::query()->where('actor_id', $person)->select(['id', 'data'])->lazyById(100) as $item) {
                self::quietly(function () use ($item, $person): void {
                    // Still about them: a recording that somebody else sent meanwhile has a newer item in its place. Past the
                    // model, which saves no unread item while a restored copy is brought up to date (Deletions\Silence).
                    $row = DatabaseNotification::query()->whereKey($item->id)->where('actor_id', $person);
                    $left = self::withoutPerson((array) $item->data);
                    $left === null ? $row->delete() : $row->update(['data' => (string) json_encode($left), 'actor_id' => null]);
                });
            }
        });
    }

    /**
     * What an item still says without the person; null when that is nothing: an unusual use, a budget, a recording they sent.
     * What was asked and paid for stays, as money may have to go back, and so does a change of the mail server. An item that
     * names them in words not known here goes: there is no telling where the name begins.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>|null
     */
    private static function withoutPerson(array $data): ?array
    {
        $view = (array) ($data['viewData'] ?? []);
        $payment = ($view['kind'] ?? null) === 'upgrade_requested';
        if (! $payment && ($view['kind'] ?? null) !== ActivityFeed::SERVER_PROBLEM) {
            return null;
        }
        $escaped = ($view['escaped'] ?? false) === true; // ActivityFeed::make()
        $read = fn (string $field): string => $escaped ? htmlspecialchars_decode((string) ($data[$field] ?? ''), ENT_QUOTES) : (string) ($data[$field] ?? '');
        $title = $read('title');
        // "Nida Shah (nida@example.test) cancelled …", or the address alone when there was no name.
        $body = (string) preg_replace('/^(?:.+? \('.self::ADDRESS.'\)|'.self::ADDRESS.')(?='.self::AFTER_WHO.')/su', 'Somebody (account deleted)', $read('body'), 1, $named);
        unset($view['actor_id'], $view['lines']);
        if ($payment) {
            unset($view['url']); // their page; without it the item opens Upgrade requests
            $title = (string) preg_replace('/^(Card payment[^:]*):.*$/su', '$1', $title);
            // The one wording that names them at its end, and a transaction ID that is an address.
            $body = (string) preg_replace(['/(?<= was changed for ).+(?=\.$)/su', '/ Transaction ID [^@]*@\S*\.(?= |$)/u'], ['somebody (account deleted)', ''], $body);
        }
        // The mail server's change has addresses of its own.
        if ($payment ? preg_match('/'.self::ADDRESS.'/u', $title.' '.$body) === 1 : $named === 0) {
            return null;
        }

        return [...$data, 'title' => $escaped ? e($title) : $title, 'body' => $escaped ? e($body) : $body, 'viewData' => $view];
    }

    /** The links of others that name [$email] open for whoever else they name; with nobody left, for nobody. */
    private function inLinks(string $email): void
    {
        $links = ShareLink::query()->withoutGlobalScopes()->where('audience', 'people')->whereJsonContains('people', EmailAddress::normalize($email))->pluck('id');
        foreach ($links as $id) {
            DB::transaction(function () use ($id, $email): void {
                $link = ShareLink::query()->withoutGlobalScopes()->whereKey($id)->lockForUpdate()->first();
                $link?->forceFill(['people' => array_values(array_filter($link->people ?? [], fn (string $named): bool => ! User::sameAddress($named, $email)))])->save();
            });
        }
    }

    /** The rows of [$table] with this address, and none with one that the database only takes for it. */
    private function madeOfAddress(string $table, string $email): void
    {
        $key = $table === 'password_reset_tokens' ? 'email' : 'id';
        $rows = DB::table($table)->whereIn('email', EmailAddress::spellings($email))->get(array_unique([$key, 'email']))
            ->filter(fn (object $row): bool => User::sameAddress($row->email, $email))->pluck($key);
        DB::table($table)->whereIn($key, $rows)->delete();
    }

    /** Mails are encrypted in there, but what went wrong can name the address. All of them go after 30 days (routes/console.php). */
    private function inFailedJobs(string $email): void
    {
        $table = (string) config('queue.failed.table', 'failed_jobs');
        $jobs = DB::table($table)->where('exception', 'like', "%{$email}%")->orWhere('payload', 'like', "%{$email}%")->get(['id', 'exception', 'payload'])
            ->filter(fn (object $job): bool => AccountEraser::namesAddress($job->exception.' '.$job->payload, $email))->pluck('id');
        DB::table($table)->whereIn('id', $jobs)->delete();
    }

    /** What goes wrong in [$step] is told without the words it was about, which a database error has in it, and stops nothing. */
    private static function quietly(Closure $step, int $tries = 1): void
    {
        try {
            retry($tries, $step, 100);
        } catch (Throwable $e) {
            report(new RuntimeException('What others have of an erased account could not be taken out: '.$e::class
                .($e instanceof QueryException ? ' (SQLSTATE '.(string) ($e->errorInfo[0] ?? $e->getCode()).')' : '')));
        }
    }
}
