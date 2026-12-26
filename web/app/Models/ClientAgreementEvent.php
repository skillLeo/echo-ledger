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
 * @phpstan-import-type Event from Page
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $agreement_id version 1 of the page
 * @property int $n from 1, without a gap
 * @property int $version
 * @property string $what
 * @property string $event the whole event as its exact text
 * @property string $hash
 * @property string|null $link_id through which link it came
 * @property Carbon $created_at
 */
class ClientAgreementEvent extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'agreement_id', 'n', 'version', 'what', 'event', 'hash', 'link_id', 'created_at'];

    protected static function booted(): void
    {
        $never = static fn (): never => throw new LogicException('A press on a page is never changed; a new one is added.');
        static::updating($never);
        static::deleting($never);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['n' => 'integer', 'version' => 'integer', 'event' => 'encrypted'];
    }

    /**
     * The columns of [$event].
     *
     * @param  Event  $event
     * @return array<string, mixed>
     */
    public static function row(array $event): array
    {
        return ['n' => $event['n'], 'version' => $event['version'], 'what' => $event['what'], 'event' => PageText::of($event), 'hash' => $event['hash'],
            'created_at' => Carbon::createFromTimestamp($event['at'])];
    }

    /**
     * The event as it was pressed; null when the row does not say what it holds.
     *
     * @return Event|null
     */
    public function press(): ?array
    {
        try {
            $event = json_decode(Crypt::decryptString($this->getAttributes()['event'] ?? ''), true);
        } catch (DecryptException) {
            return null;
        }

        return is_array($event) && [$event['n'] ?? null, $event['version'] ?? null, $event['what'] ?? null, $event['hash'] ?? null] === [$this->n, $this->version, $this->what, $this->hash] ? $event : null;
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['agreement_id' => ['client_agreements', ['client_id' => 'client_id']]];
    }
}
