<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Mail\DeletionScheduledMail;
use App\Mail\StudentEmailMail;
use App\Models\ShareLink;
use App\Models\User;
use App\Services\ActivityFeed;
use App\Support\EmailAddress;
use App\Support\WebAddresses;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * What is left of somebody whose account is erased (AccountEraser) outside of it: items in other people's bells, a link or an
 * invitation that names the address, a reset, a mail that waits or could not be sent. The Privacy Policy keeps an event, and
 * of a payment its reference and amount; never who it was.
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

    /** Jobs that waited with somebody who is erased since: their ids, and until when each is kept. Nothing else of them. */
    private const WAITED = 'erased-accounts:jobs-that-waited';

    private const WAITED_DAYS = 3;

    /** @var array<string, int> those ids while `cache:clear` empties the cache (holdWaited) */
    private static array $held = [];

    /** Everything of [$user], whose account goes now. */
    public function forget(User $user): void
    {
        $this->inBells($user->id);
        // These cannot be found again once the address is gone, so a short fault is waited for.
        $addresses = self::addressesOf($user);
        foreach ($addresses as $email) {
            self::quietly(fn () => $this->inLinks($email), tries: 3);
            foreach (['workspace_invitations', 'password_reset_tokens', 'email_codes'] as $table) {
                self::quietly(fn () => $this->madeOfAddress($table, $email), tries: 3);
            }
        }
        $student = array_values(array_filter([(string) $user->student_email, (string) $user->student_pending_email]));
        // In this order: a job that fails meanwhile goes from the first table to the second, and one that somebody starts again
        // (`queue:retry`) from the second to the first.
        self::quietly(fn () => $this->inWaitingJobs($addresses, $student), tries: 3);
        self::quietly(fn () => $this->inFailedJobs($addresses, $student), tries: 3);
        self::quietly(fn () => $this->inWaitingJobs($addresses, $student), tries: 3);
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

    /**
     * What came after an erasure, or could not be found or changed then, every hour (`echoledger:erase-accounts`): items about
     * accounts that are gone by now, accepted invitations to an address that no account has any more, jobs that were being
     * done at an erasure and failed for good since, and the mail about the deletion when it failed that late.
     */
    public function leftovers(): void
    {
        self::quietly(function (): void {
            $last = 0;
            while (($gone = (int) self::aboutNobody()->where('actor_id', '>', $last)->orderBy('actor_id')->value('actor_id')) > 0) {
                $this->inBells($last = $gone);
            }
        });
        self::quietly(fn () => $this->acceptedByNobody());
        self::quietly(fn () => $this->failedSince());
        self::quietly(fn () => $this->lateGoodbyes());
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
        self::quietly(function () use (&$about, $step): void {
            $about += $this->acceptedByNobody(max(1, $step));
        });
        $this->leftovers();
        // A reset helps nobody without an account.
        self::quietly(function () use (&$about): void {
            $about += DB::table('password_reset_tokens')->whereNotExists(self::account('password_reset_tokens.email'))->delete();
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

    /** The account with the address in [$column], if there is one. */
    private static function account(string $column): Closure
    {
        return fn (Builder $q) => $q->select(DB::raw('1'))->from('users')->whereColumn('users.email', $column);
    }

    /**
     * Invitations that were accepted, so that nobody reads them any more, to an address that no account has: an address from
     * before two changes is in one of these only, and nothing ties it to its person. Open ones stay. [$step] at a time, from
     * the index that has both columns.
     *
     * @return int how many there were
     */
    private function acceptedByNobody(int $step = 500): int
    {
        $gone = 0;
        do {
            $some = DB::table('workspace_invitations')->where('accepted_at', '<=', now())->whereNotExists(self::account('workspace_invitations.email'))->limit($step)->pluck('id');
            $deleted = $some->isEmpty() ? 0 : DB::table('workspace_invitations')->whereIn('id', $some)->delete();
            $gone += $deleted;
        } while ($deleted === $step);

        return $gone;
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
        $rows->isEmpty() || DB::table($table)->whereIn($key, $rows)->delete();
    }

    /**
     * Jobs of the person that still wait, while the queue is a table of ours, but for the mail that says when the account is
     * erased: that one they still get. One that its worker has begun can fail after this, so their ids are kept for a while.
     *
     * @param  list<string>  $addresses  addressesOf()
     * @param  list<string>  $student
     */
    private function inWaitingJobs(array $addresses, array $student): void
    {
        $queue = (array) config('queue.connections.'.config('queue.default'));
        if (($queue['driver'] ?? null) !== 'database') {
            return;
        }
        $waiting = DB::connection($queue['connection'] ?? null)->table((string) $queue['table']);
        foreach ((clone $waiting)->select(['id', 'payload'])->lazyById(100) as $job) {
            if (! self::isTheirs($job->payload, $addresses, $student)) {
                continue;
            }
            $id = (string) (json_decode($job->payload, true)['uuid'] ?? '');
            self::quietly(fn () => self::waited([$id => now()->addDays(self::WAITED_DAYS)->getTimestamp()]));
            if (self::classOf($job->payload) !== DeletionScheduledMail::class) {
                (clone $waiting)->where('id', $job->id)->delete();
            }
        }
    }

    /**
     * Jobs of the person that failed for good go. Any other is somebody else's work and stays, to be run again: where only
     * its error names an address of the person, that address alone goes.
     *
     * @param  list<string>  $addresses  addressesOf()
     * @param  list<string>  $student
     */
    private function inFailedJobs(array $addresses, array $student): void
    {
        $failed = DB::table(self::failedTable());
        foreach ((clone $failed)->select(['id', 'payload', 'exception'])->lazyById(100) as $job) {
            if (self::isTheirs($job->payload, $addresses, $student)) {
                (clone $failed)->where('id', $job->id)->delete();

                continue;
            }
            self::blank((clone $failed)->where('id', $job->id), $job->exception, array_map(EmailAddress::whole(...), $addresses));
        }
    }

    /**
     * Takes [$addresses] out of the error of the job [$row]. Only while it still is the [$error] that was read: another
     * erasure may take its own address out of it at the same moment, and writing back what was read would bring that one back.
     *
     * @param  list<string>  $addresses  EmailAddress::whole()
     */
    private static function blank(Builder $row, string $error, array $addresses): void
    {
        for ($read = 0; $read < 10; $read++) {
            $without = preg_replace($addresses, '…', $error) ?? $error;
            if ($without === $error || (clone $row)->where('exception', $error)->update(['exception' => $without]) > 0) {
                return;
            }
            $error = (string) (clone $row)->value('exception');
        }
        throw new RuntimeException('The error of a failed job changed each time it was read.');
    }

    /** Jobs that waited with somebody at their erasure, and failed for good only afterwards. */
    private function failedSince(): void
    {
        $ids = self::waited();
        $ids === [] || DB::table(self::failedTable())->whereIn('uuid', $ids)->delete();
    }

    /** Before `cache:clear`, which every update runs (AppServiceProvider): the ids, for putBackWaited() to write them again. */
    public static function holdWaited(): void
    {
        self::quietly(fn () => self::$held = (array) Cache::get(self::WAITED));
    }

    /** After `cache:clear`: the ids holdWaited() read, each still until its own day. */
    public static function putBackWaited(): void
    {
        self::quietly(fn () => self::waited(self::$held));
        self::$held = [];
    }

    /**
     * The ids kept under WAITED, with [$more] and without those whose days are over.
     *
     * @param  array<string, int>  $more  until when, by id
     * @return list<string>
     */
    private static function waited(array $more = []): array
    {
        return Cache::lock(self::WAITED.':lock', 10)->block(3, function () use ($more): array {
            $now = now()->getTimestamp();
            $ids = array_filter([...(array) Cache::get(self::WAITED), ...$more], fn (int $until): bool => $until > $now);
            $ids === [] ? Cache::forget(self::WAITED) : Cache::put(self::WAITED, $ids, max($ids) - $now);

            return array_keys($ids);
        });
    }

    /**
     * The mail that says when an account is erased, when it failed for good after that: the one mail that is still sent then.
     * While an account has its address, the person may still keep it, and the mail can be sent again.
     */
    private function lateGoodbyes(): void
    {
        $failed = DB::table(self::failedTable());
        foreach ((clone $failed)->where('payload', 'like', '%'.class_basename(DeletionScheduledMail::class).'%')->select(['id', 'payload'])->lazyById(100) as $job) {
            if (self::classOf($job->payload) !== DeletionScheduledMail::class || preg_match_all('/s:7:"address";s:\d+:"([^"]+)"/', self::carried($job->payload), $to) < 1) {
                continue;
            }
            if (! User::query()->whereIn('email', array_merge(...array_map(EmailAddress::spellings(...), $to[1])))->exists()) {
                (clone $failed)->where('id', $job->id)->delete();
            }
        }
    }

    /**
     * Whether a job is the person's: it carries one of [$addresses]. The link for the student offer went to one of [$student],
     * which they only typed (StudentOffer), so any other job with that one may be somebody else's.
     *
     * @param  list<string>  $addresses
     * @param  list<string>  $student
     */
    private static function isTheirs(string $payload, array $addresses, array $student): bool
    {
        $carried = self::carried($payload);

        return array_any([...$addresses, ...(self::classOf($payload) === StudentEmailMail::class ? $student : [])],
            fn (string $email): bool => preg_match(EmailAddress::whole($email), $carried) === 1);
    }

    /** The mail, or the job, that [$payload] is of. */
    private static function classOf(string $payload): string
    {
        $class = json_decode($payload, true)['displayName'] ?? null;

        return is_string($class) ? $class : '';
    }

    /**
     * What a job carries, to look for an address in it: its payload, with the command as its worker reads it
     * (CallQueuedHandler). One that cannot be opened has only what stands there in clear.
     */
    private static function carried(string $payload): string
    {
        $command = json_decode($payload, true)['data']['command'] ?? null;
        $read = match (true) {
            ! is_string($command) => '',
            str_starts_with($command, 'O:') => $command,
            default => rescue(fn (): string => Crypt::decryptString($command), '', report: false),
        };

        return mb_scrub(WebAddresses::asTyped($payload."\n".$read), 'UTF-8');
    }

    private static function failedTable(): string
    {
        return (string) config('queue.failed.table', 'failed_jobs');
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
