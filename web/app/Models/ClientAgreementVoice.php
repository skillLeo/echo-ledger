<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\Voice\Heard;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One spoken message of the other person about a page after a call (App\Services\Madad\Voice\PageVoices). It belongs to the page's
 * owner and goes with their project.
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string $link_id through whose link it came
 * @property string $fingerprint of the page they spoke about
 * @property string $sha256 of the sound
 * @property string $state one of the constants
 * @property int $asked how often the model was asked about the words
 * @property string|null $path the sound; null once it is erased
 * @property array<string, mixed>|null $heard as Heard writes it, with the ids of the `lines` and the texts of the `new` lines they spoke about
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class ClientAgreementVoice extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasUlids, OwnedByMaker;

    /** Its sound is there, and nobody has heard it. */
    public const WAITS = 'waits';

    public const HEARING = 'hearing';

    /** Both engines have heard it and its sound is gone; the model has not pointed yet. */
    public const WORDS = 'words';

    public const HEARD = 'heard';

    /** Two days later: its changes were sent and its words are erased. Which of the changes were spoken is still there. */
    public const SENT = 'sent';

    public const FAILED = 'failed';

    protected $fillable = ['workspace_id', 'user_id', 'client_id', 'link_id', 'fingerprint', 'sha256', 'state', 'asked', 'path', 'heard'];

    protected $hidden = ['heard', 'path', 'sha256'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['heard' => 'encrypted:array', 'asked' => 'integer'];
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return ['link_id' => ['client_agreement_links', ['client_id' => 'client_id', 'user_id' => 'user_id']]];
    }

    public function words(): Heard
    {
        $heard = $this->heard ?? [];

        return Heard::of(is_string($heard['first'] ?? null) ? $heard['first'] : '', is_string($heard['second'] ?? null) ? $heard['second'] : '', is_array($heard['points'] ?? null) ? $heard['points'] : [], $heard['question'] ?? '');
    }
}
