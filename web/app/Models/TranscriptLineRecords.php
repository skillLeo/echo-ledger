<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * What stood on the screen of a captioned call: the last record of every line (docs/MADAD_CONTRACT.md, section 4), kept
 * with its live transcript and gone with it. Only App\Services\Madad\CallLines writes and reads it. No relation leads here
 * from a transcript, so no page and no list can load megabytes by accident.
 *
 * @property string $id
 * @property string $transcript_id
 * @property string $contract the version of the contract the records are written in
 * @property int $line_count
 * @property string $records the lines as JSON, packed; sealed in the database
 * @property Carbon $created_at
 */
class TranscriptLineRecords extends Model
{
    use HasUlids;

    protected $table = 'transcript_line_records';

    protected $fillable = ['transcript_id', 'contract', 'line_count', 'records'];

    protected $hidden = ['records'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['line_count' => 'integer', 'records' => 'encrypted'];
    }
}
