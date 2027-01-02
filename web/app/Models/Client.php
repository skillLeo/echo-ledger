<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Projects\ProjectTree;
use App\Services\Sharing\LinkYes;
use Database\Factories\ClientFactory;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A client "folder" whose keyterms boost transcription accuracy. The apps call it a project (v1.5): it can sit
 * inside another one (`parent_id`, at most MAX_DEPTH levels; App\Services\Projects\ProjectTree keeps the tree).
 *
 * @property string $id
 * @property int $user_id
 * @property string|null $parent_id the project it sits in; null = top level (v1.5)
 * @property string $name
 * @property string|null $color
 * @property string|null $avatar one emoji or up to two letters shown on the folder (B15)
 * @property bool $pinned listed first (B15)
 * @property bool|null $keep_forever STO-A: "Keep this project's recordings forever" (null = off)
 * @property int|null $retention_days this client's recordings are deleted after these days; null = the general setting (B17)
 * @property string|null $language
 * @property string|null $notes
 * @property list<array<string, mixed>>|null $replacements text replacements applied to this client's final transcripts
 * @property array<string, string|null>|null $speaker_names the people it knows, by the speaker label each was last given at, others under their own name; read with VoiceNames, a label can stand there without one
 * @property bool $ai_notes call notes and memory after each call (v1.4); off = no Claude request for this client
 * @property bool $screens the desktop keeps screen moments of its meetings (v1.5); default on
 * @property Carbon|null $link_yes_at its maker said yes: a share link may open what came into it by itself too (2.0.0-dt, App\Services\Sharing\LinkYes)
 * @property Carbon|null $archived_at archived, with every subproject in it (2.0.0-ai, UX-09); hidden from the default list
 * @property string|null $icon a name from ProjectLooks::ICONS; null = the initials (2.0.0-cd)
 * @property string|null $color_token a name from ProjectLooks::COLOR_TOKENS; null = the one picked from the name (2.0.0-cd)
 * @property string|null $description one line of at most 140 characters (2.0.0-cd)
 * @property string|null $kind one of KINDS, shown next to the name; it changes nothing in how the project works (People & projects)
 * @property array<string, string>|null $spoken_to_as how a page after a call speaks to a person of the file (her, him, both), by name; who is not there was not asked about (App\Services\Madad\SpeakTo)
 * @property int|null $facts_saved_ms when something of what it knows was saved or taken away last
 */
class Client extends Model
{
    /** @use HasFactory<ClientFactory> */
    use BelongsToWorkspace, HasFactory, HasUlids, OwnedByMaker;

    /** Projects nest at most this many levels (docs/API.md "Projects", `too_deep`). */
    public const MAX_DEPTH = 4;

    /** What a file is (People & projects), shown next to its name; null = not said. */
    public const KINDS = ['client', 'supplier', 'developer', 'team', 'project', 'interview'];

    protected $fillable = ['workspace_id', 'user_id', 'parent_id', 'name', 'color', 'avatar', 'pinned', 'language', 'retention_days', 'keep_forever', 'notes', 'speaker_names', 'replacements', 'ai_notes', 'screens', 'transcribe_calls', 'icon', 'color_token', 'description', 'kind'];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<self, $this> the project this one sits in (v1.5) */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /** @return HasMany<self, $this> its subfolders (v1.5) */
    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /** @return HasMany<FilingRule, $this> recordings that end without a project are filed here by these (v1.5) */
    public function filingRules(): HasMany
    {
        return $this->hasMany(FilingRule::class);
    }

    /** @return HasMany<ClientFile, $this> */
    public function files(): HasMany
    {
        return $this->hasMany(ClientFile::class);
    }

    /** @return HasMany<ClientKeyterm, $this> */
    public function keyterms(): HasMany
    {
        return $this->hasMany(ClientKeyterm::class);
    }

    /** @return HasMany<ClientContact, $this> people at this client, to match callers (since v1.2) */
    public function contacts(): HasMany
    {
        return $this->hasMany(ClientContact::class);
    }

    /** @return HasMany<CaptureSession, $this> */
    public function captureSessions(): HasMany
    {
        return $this->hasMany(CaptureSession::class);
    }

    /** @return list<string> */
    public function keytermList(): array
    {
        return $this->keyterms()->orderBy('id')->pluck('term')->map(fn ($t): string => (string) $t)->values()->all();
    }

    /**
     * Since 2.0.0-i a library item carries `expires_at`, which follows the project's days: when they change, its
     * recordings get a new updated_at so the other devices sync the new date (from the API and the console alike).
     */
    protected static function booted(): void
    {
        static::updating(function (Client $client): void {
            // In another place other people's links open it: a yes said before was not for them (LinkYes).
            if ($client->isDirty('parent_id')) {
                $client->link_yes_at = null;
            }
        });
        static::updated(function (Client $client): void {
            if ($client->wasChanged('parent_id')) {
                app(LinkYes::class)->movedWith($client);
            }
            if ($client->wasChanged('retention_days')) {
                CaptureSession::query()->withoutGlobalScopes()->where('client_id', $client->id)->whereNull('deleted_at')->update(['updated_at' => now()]);
            }
            if ($client->wasChanged(['keep_forever', 'parent_id'])) {
                // STO-A: kept or not any more, or moved under another project, its recordings (and those of every folder
                // below) are warned again before retention moves them, never on an older warning.
                $trees = app(ProjectTree::class)->treesOf([$client]);
                $folders = [$client->id, ...ProjectTree::below((string) $client->id, $trees[$client->workspace_id][$client->user_id] ?? [])];
                CaptureSession::query()->withoutGlobalScopes()->whereIn('client_id', $folders)->whereNotNull('retention_warned_at')->update(['retention_warned_at' => null]);
            }
        });
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['speaker_names' => 'array', 'spoken_to_as' => 'array', 'replacements' => 'array', 'pinned' => 'boolean', 'retention_days' => 'integer', 'keep_forever' => 'boolean', 'ai_notes' => 'boolean', 'screens' => 'boolean', 'archived_at' => 'datetime', 'link_yes_at' => 'datetime', 'facts_saved_ms' => 'integer'];
    }
}
