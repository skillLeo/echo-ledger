<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\PageFiles;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A file that the other person added to their changes on a page after a call (App\Services\Madad\PageFiles). It belongs to the
 * page's owner and goes with their project. Nothing reads what is in it.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $link_id through whose link it came
 * @property string $name
 * @property string $mime by its content once it is whole, before that by its name
 * @property int $size_bytes
 * @property string $sha256
 * @property int $chunk_size_bytes
 * @property int $total_chunks
 * @property string|null $path null while it is still coming
 * @property string|null $press the press of the page it was sent with; null: not sent
 * @property Carbon|null $sent_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ClientAgreementFile extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'link_id', 'name', 'mime', 'size_bytes', 'sha256', 'chunk_size_bytes', 'total_chunks', 'path', 'press', 'sent_at'];

    protected $hidden = ['name', 'path', 'sha256'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['name' => 'encrypted', 'size_bytes' => 'integer', 'chunk_size_bytes' => 'integer', 'total_chunks' => 'integer', 'sent_at' => 'datetime'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['link_id' => ['client_agreement_links', ['client_id' => 'client_id', 'user_id' => 'user_id']]];
    }

    /** Where its parts wait until all of them are there. */
    public function partsFolder(): string
    {
        return PageFiles::PARTS.'/'.$this->id;
    }
}
