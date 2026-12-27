<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageText;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use LogicException;

/**
 * One press on a page after a call (App\Services\Madad\Agreed\Page): sent, opened, yes, changes, no, signed, taken back. Only
 * ever added: it is never changed, and it goes only with its agreement. The row is written and read by the door of a project.
 *
 * Its head is kept beside it, encrypted too: who pressed what and when, without what they said. A page is read from the heads, and
 * a press is opened only when it still counts.
 *
 * @phpstan-import-type Event from Page
 * @phpstan-import-type Head from Page
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id version 1 of the page
 * @property int $n from 1, without a gap
 * @property int $version
 * @property string $what
 * @property string $head the event without what was said, and the page it belongs to
 * @property string $event the whole event as its exact text
 * @property string $hash
 * @property string|null $link_id through which link it came
 * @property Carbon $created_at
 */
class ClientAgreementEvent extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'n', 'version', 'what', 'head', 'event', 'hash', 'link_id', 'created_at'];

    protected static function booted(): void
    {
        $never = static fn (): never => throw new LogicException('A press on a page is never changed; a new one is added.');
        static::updating($never);
        static::deleting($never);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['n' => 'integer', 'version' => 'integer', 'head' => 'encrypted', 'event' => 'encrypted'];
    }

    /**
     * The columns of [$event] of the page [$pageId].
     *
     * @param  Event  $event
     * @return array<string, mixed>
     */
    public static function row(array $event, string $pageId): array
    {
        return ['agreement_id' => $pageId, 'head' => PageText::of(['page' => $pageId, ...Page::head($event)]), 'n' => $event['n'], 'version' => $event['version'], 'what' => $event['what'], 'event' => PageText::of($event), 'hash' => $event['hash'],
            'created_at' => Carbon::createFromTimestamp($event['at'])];
    }

    /**
     * Who pressed what and when; null when the row does not say what it holds, or belongs to another page.
     *
     * @return Head|null
     */
    public function head(): ?array
    {
        $head = $this->sealed('head');

        return $head !== null && [$head['page'] ?? null, $head['n'] ?? null, $head['version'] ?? null, $head['what'] ?? null, $head['hash'] ?? null] === [$this->agreement_id, $this->n, $this->version, $this->what, $this->hash]
            ? array_diff_key($head, ['page' => 0]) : null;
    }

    /**
     * The event as it was pressed; null when the row does not say what it holds.
     *
     * @return Event|null
     */
    public function press(): ?array
    {
        $event = $this->sealed('event');

        // The same as its head in everything the head has.
        return $event !== null && ! array_diff_key(['fingerprint' => 0, 'before' => 0, 'hash' => 0], $event) && PageText::of(Page::head($event)) === PageText::of($this->head() ?? []) ? $event : null;
    }

    /** @return array<string, mixed>|null */
    private function sealed(string $column): ?array
    {
        try {
            $text = json_decode(Crypt::decryptString($this->getAttributes()[$column] ?? ''), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($text) ? $text : null;
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['agreement_id' => ['client_agreements', ['client_id' => 'client_id']]];
    }
}
