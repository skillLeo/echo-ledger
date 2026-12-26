<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToClient;
use App\Models\Concerns\BelongsToWorkspace;
use App\Models\Concerns\HasFixedValues;
use App\Models\Concerns\OwnedByMaker;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\AgreementOnPage;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * "Agreed": a deal read back and said yes to by both sides. Its text is frozen in all its languages as the card and the
 * client's page show it, so the agreement stands on its own: it stays when the call it was agreed in goes. A change
 * makes a new version; the earlier one stays readable, keeps its own yes and is never deleted with it.
 *
 * `text` is the exact text, `text_hash` its fingerprint (SHA-256) and `yes_hash` the fingerprint a yes was said to. The
 * text of a version never changes (refused here), and from the first yes on the database refuses another fingerprint
 * too. It cannot read the sealed text, so a text written past this class is found by `fits`: such a version is not given
 * out any more. Sealing the text again after a change of the server's key changes none of the three.
 *
 * Some agreements are a page both sides answer after a call (App\Services\Madad\Agreed). Then the text holds the page as plain
 * data too, `shown` is written from it, and every press is a row of client_agreement_events: only the door of a project
 * writes them, with the status of the version.
 *
 * @phpstan-import-type Shown from AgreementOnPage
 *
 * @phpstan-type Point array{topic?: string|null, fact?: string|null, value?: array<string, mixed>|null}
 * @phpstan-type PagePart array{kind: string, owner: string, others: list<string>, body: array<string, mixed>}
 *
 * @property string $id
 * @property int $workspace_id
 * @property int $user_id
 * @property string $client_id
 * @property string|null $capture_session_id the call it was agreed in, while it is there
 * @property string|null $root_id version 1 of a changed agreement; null on version 1
 * @property string|null $previous_id the version this one changed
 * @property int $version
 * @property string $status one of STATUSES
 * @property string $text the exact text (exactText)
 * @property string $text_hash its SHA-256
 * @property string|null $yes_hash the SHA-256 of the text the yes was said to
 * @property string $languages the languages of the text, as "en,ar"
 * @property array<string, mixed>|null $lines the read-back line and both yes lines, each with where it stands
 * @property Carbon|null $agreed_at
 * @property Carbon|null $sent_at
 * @property Carbon|null $withdrawn_at
 * @property string|null $client_answer yes | different; the first yes stays, a later "different" shows in `status` only
 * @property string|null $client_note what the client wrote last under "Something is different"; a yes after it keeps it
 * @property Carbon|null $client_answered_at
 * @property string|null $kind confirm | agreement: a version of a page both sides answer after a call; null: a deal read back in a call
 * @property string|null $page_state on version 1 of a page: where it stands (App\Services\Madad\Agreed\State), a copy
 * @property string|null $last_event_hash on version 1 of a page: the hash of its last press
 * @property Carbon $created_at
 */
class ClientAgreement extends Model
{
    use BelongsToClient, BelongsToWorkspace, HasFixedValues, HasUlids, OwnedByMaker;

    public const STATUSES = ['draft', 'read_back', 'agreed', 'sent', 'confirmed', 'different', 'withdrawn'];

    public const CLIENT_ANSWERS = ['yes', 'different'];

    /** What the client may write under "Something is different". */
    public const NOTE_LETTERS = 500;

    /** Never changed once the version is there. */
    private const FROZEN = ['root_id', 'previous_id', 'version', 'text', 'text_hash', 'languages', 'kind'];

    /** What says who must answer a page. Its owner chooses that until it is sent (Page::answeredBy). */
    private const WHO_ANSWERS = ['text', 'text_hash'];

    /** Written once, with the yes. */
    private const ONCE = ['lines', 'agreed_at', 'yes_hash'];

    /** The fingerprints and the languages are read from the text, never given. */
    protected $fillable = [
        'workspace_id', 'user_id', 'client_id', 'capture_session_id', 'root_id', 'previous_id', 'version', 'status', 'text',
        'lines', 'agreed_at', 'sent_at', 'withdrawn_at', 'client_answer', 'client_note', 'client_answered_at',
        'kind', 'page_state', 'last_event_hash',
    ];

    /** @var array<string, mixed> */
    protected $attributes = ['version' => 1, 'status' => 'draft'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'text' => 'encrypted',
            'lines' => 'encrypted:array',
            'agreed_at' => 'datetime',
            'sent_at' => 'datetime',
            'withdrawn_at' => 'datetime',
            'client_note' => 'encrypted',
            'client_answered_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $agreement): void {
            if (! $agreement->exists || $agreement->isDirty('text')) {
                $agreement->languages = self::languagesOf((string) $agreement->text, $agreement->version)
                    ?? throw new LogicException('An agreement shows who it is from, when the call was and every point, the same in each of its languages.');
                $agreement->text_hash = hash('sha256', $agreement->text);
            }
            if (! $agreement->saysWhatHappened()) {
                throw new LogicException("An agreement is not {$agreement->status} without the time, or the other side's answer, that makes it so.");
            }
            // Only for the first yes: a fingerprint that is there and was emptied is refused below, not put back in silence.
            if ($agreement->yes_hash === null && $agreement->getRawOriginal('yes_hash') === null && ($agreement->agreed_at !== null || $agreement->client_answer === 'yes')) {
                $agreement->yes_hash = $agreement->text_hash;
            }
        });
        static::updating(function (self $agreement): void {
            $once = array_filter(self::ONCE, fn (string $column): bool => $agreement->getRawOriginal($column) !== null);
            $yes = $agreement->getRawOriginal('client_answer') === 'yes' ? ['client_answer', 'client_answered_at'] : [];
            if ($agreement->isDirty([...array_diff(self::FROZEN, $agreement->isUnsentPage() ? self::WHO_ANSWERS : []), ...$once, ...$yes])) {
                throw new LogicException('A version of an agreement never changes, and neither does a yes to it; a change is a new version.');
            }
        });
        static::created(static fn (self $agreement) => $agreement->sent_at === null ? null : AgreementLinks::newVersionSent($agreement->root_id, $agreement->workspace_id, $agreement->user_id));
        static::updated(static fn (self $agreement) => $agreement->sent_at === null || ! $agreement->wasChanged('sent_at') ? null : AgreementLinks::newVersionSent($agreement->root_id, $agreement->workspace_id, $agreement->user_id));
    }

    /** A page after a call that was a draft without one press before this change: nobody but its owner has it. */
    private function isUnsentPage(): bool
    {
        return $this->getRawOriginal('kind') !== null && $this->getRawOriginal('root_id') === null && $this->getRawOriginal('status') === 'draft'
            && $this->getRawOriginal('sent_at') === null && $this->getRawOriginal('last_event_hash') === null;
    }

    /** Whoever reads only the status must not be told of a yes, a sending or an end that did not happen. */
    private function saysWhatHappened(): bool
    {
        return match ($this->status) {
            'agreed' => $this->agreed_at !== null,
            'sent' => $this->sent_at !== null,
            'confirmed' => $this->client_answer === 'yes',
            'different' => $this->client_answer !== null,
            'withdrawn' => $this->withdrawn_at !== null,
            default => true,
        };
    }

    /**
     * The exact text of a version, as it is sealed and as its fingerprint counts it: its number, a random key (nobody who
     * has only the table can find a price by guessing), what is shown in each language, and what each line is about, in
     * the same order. Code writes every date and number in it, never an AI.
     *
     * @param  Shown  $shown  by language, in the order of the card
     * @param  list<Point>  $points
     * @param  PagePart|null  $page  for a page both sides answer after a call: the page as plain data
     */
    public static function exactText(int $version, array $shown, array $points = [], ?array $page = null): string
    {
        return json_encode(['version' => $version, 'key' => bin2hex(random_bytes(16)), 'shown' => $shown, 'points' => $points] + ($page === null ? [] : ['page' => $page]),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    /** @return Shown */
    public function shown(): array
    {
        return json_decode($this->text, true, flags: JSON_THROW_ON_ERROR)['shown'];
    }

    /** @return list<Point> */
    public function points(): array
    {
        return json_decode($this->text, true, flags: JSON_THROW_ON_ERROR)['points'];
    }

    /** @return PagePart|null the page as plain data; null for an agreement that is none */
    public function page(): ?array
    {
        return json_decode($this->text, true, flags: JSON_THROW_ON_ERROR)['page'] ?? null;
    }

    /** False when the text is not the one this version was made with: then nobody may be shown it as agreed. */
    public function fits(): bool
    {
        try {
            $text = $this->fromEncryptedString($this->getAttributes()['text']);
        } catch (DecryptException) {
            return false;
        }

        return hash_equals($this->text_hash, hash('sha256', $text)) && self::languagesOf($text, $this->version) === $this->languages
            && ($this->yes_hash === null || hash_equals($this->yes_hash, $this->text_hash));
    }

    /**
     * The languages of an exact text, as "en,ar"; null when it is not whole. Each language says all of it, in the same
     * number of lines: a client who reads the other language must not miss a point.
     */
    private static function languagesOf(string $text, int $version): ?string
    {
        $all = json_decode($text, true);
        $shown = is_array($all) && ($all['version'] ?? null) === $version ? $all['shown'] ?? null : null;
        if (! is_array($shown) || $shown === [] || count($shown) > 3) {
            return null;
        }
        $said = fn (mixed $words): bool => is_string($words) && trim($words) !== '';
        $lines = null;
        foreach ($shown as $language => $page) {
            $points = $page['points'] ?? null;
            if (preg_match('/^[a-z]{2,3}(-[A-Za-z]{2,4})?$/', (string) $language) !== 1 || ! $said($page['from'] ?? null) || ! $said($page['when'] ?? null)
                || ! is_array($points) || $points === [] || ! array_is_list($points) || count($points) !== ($lines ??= count($points))) {
                return null;
            }
            foreach ($points as $point) {
                if (! is_array($point) || array_keys($point) !== [0, 1] || ! $said($point[0]) || ! $said($point[1])) {
                    return null;
                }
            }
        }

        return implode(',', array_keys($shown));
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** @return BelongsTo<CaptureSession, $this> */
    public function captureSession(): BelongsTo
    {
        return $this->belongsTo(CaptureSession::class);
    }

    /** @return BelongsTo<self, $this> */
    public function root(): BelongsTo
    {
        return $this->belongsTo(self::class, 'root_id');
    }

    /** @return BelongsTo<self, $this> */
    public function previous(): BelongsTo
    {
        return $this->belongsTo(self::class, 'previous_id');
    }

    /** @return HasMany<ClientFact, $this> */
    public function facts(): HasMany
    {
        return $this->hasMany(ClientFact::class, 'agreement_id');
    }

    /** @return array<string, array{0: string, 1: array<string, string>}> */
    protected static function projectLinks(): array
    {
        return [
            'capture_session_id' => ['capture_sessions', ['client_id' => 'client_id', 'user_id' => 'user_id']],
            'root_id' => ['client_agreements', ['client_id' => 'client_id']],
            'previous_id' => ['client_agreements', ['client_id' => 'client_id']],
        ];
    }

    /** @return array<string, list<string>> */
    protected static function fixedValues(): array
    {
        return ['status' => self::STATUSES, 'client_answer' => self::CLIENT_ANSWERS, 'kind' => array_column(Kind::cases(), 'value'), 'page_state' => array_column(State::cases(), 'value')];
    }
}
