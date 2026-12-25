<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One answer given on the client's page, by someone with the link: nobody knows who. Only ever added: an answer is never
 * changed, and it goes only with its link. `words` are a stranger's: plain text, shown escaped, and no AI and no fact gets
 * them before the person taps "Right".
 *
 * @property string $id
 * @property string $link_id
 * @property string $agreement_id the version that was shown, as plain text
 * @property int $version
 * @property string $fingerprint SHA-256 of the text that was shown
 * @property string $answer yes | different
 * @property int|null $line the line that was tapped, from 0
 * @property string|null $words
 * @property string $code_hash
 * @property Carbon $created_at
 */
class ClientAgreementAnswer extends Model
{
    use HasUlids;

    public const UPDATED_AT = null;

    protected $fillable = ['link_id', 'agreement_id', 'version', 'fingerprint', 'answer', 'line', 'words', 'code_hash'];

    protected $hidden = ['code_hash'];

    protected static function booted(): void
    {
        $never = static fn (): never => throw new LogicException('An answer of a client is never changed; a new one is added.');
        static::updating($never);
        static::deleting($never);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['version' => 'integer', 'line' => 'integer', 'words' => 'encrypted'];
    }
}
