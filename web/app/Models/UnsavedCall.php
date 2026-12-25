<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A call read without saving, while it runs (App\Services\UnsavedCalls). Never a recording: nothing of the call is kept
 * here, only what its captions need to start. The row goes when the call ends.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $device_id
 * @property string $client_ref
 * @property string|null $language the caption language chosen at the start
 * @property Carbon $started_at when the server opened it (its own clock)
 */
final class UnsavedCall extends Model
{
    use BelongsToWorkspace, HasUlids, OwnedByMaker;

    public $timestamps = false;

    protected $fillable = ['workspace_id', 'user_id', 'device_id', 'client_ref', 'language', 'started_at'];

    /**
     * What the app gets back: `keep` tells it that the server understood (one that does not know it answers without it).
     *
     * @return array{id: string, client_ref: string, keep: string, status: string, language: string|null, started_at: string}
     */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'client_ref' => $this->client_ref,
            'keep' => 'nothing',
            'status' => 'recording',
            'language' => $this->language,
            'started_at' => $this->started_at->toAtomString(),
        ];
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['started_at' => 'datetime'];
    }
}
