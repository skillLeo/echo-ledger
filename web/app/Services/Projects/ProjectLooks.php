<?php

declare(strict_types=1);

namespace App\Services\Projects;

use App\Models\Client;
use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * A project's look (docs/API.md "Project looks and Overview", 2.0.0-cd): an icon from a fixed list, a colour token and a
 * one-line description, plus what the apps sort and show by (its files and its last activity).
 */
final class ProjectLooks
{
    /** The Projects picker's icons (Tabler names), all in the shared icon list of "Icons and colours". */
    public const ICONS = [
        'briefcase', 'building', 'building-store', 'user', 'users', 'phone', 'device-mobile', 'code', 'heart', 'home',
        'star', 'rocket', 'school', 'stethoscope', 'scale', 'shopping-cart', 'truck', 'plane', 'camera', 'microphone',
        'music', 'palette', 'book', 'file-text', 'chart-bar', 'coin', 'tool', 'leaf', 'world', 'flag',
    ];

    /** The colours a project's default is picked from, in this order (CRC-32 of the name modulo 8). */
    public const DEFAULT_TOKENS = ['teal', 'blue', 'indigo', 'purple', 'pink', 'red', 'amber', 'green'];

    /** Every colour a person may pick: the labels' presets and grey ("Icons and colours"). */
    public const COLOR_TOKENS = [...self::DEFAULT_TOKENS, 'orange', 'yellow', 'lime', 'cyan', 'grey'];

    public const DESCRIPTION_MAX = 140;

    /** The attribute withActivity reads a project's newest submission into. */
    private const NEWEST_SUBMISSION = 'request_submissions_max_created_at';

    /** The colour a project answers while none was chosen: picked from its name, so every app shows the same one. */
    public static function defaultToken(string $name): string
    {
        return self::DEFAULT_TOKENS[crc32(mb_strtolower(trim($name), 'UTF-8')) % count(self::DEFAULT_TOKENS)];
    }

    public static function token(Client $client): string
    {
        return in_array($client->color_token, self::COLOR_TOKENS, true) ? (string) $client->color_token : self::defaultToken((string) $client->name);
    }

    /**
     * One line, as it is kept: line breaks and tabs become a space; control and format characters (the bidi embeddings,
     * overrides and isolates among them) are removed, except the joiners and the direction marks (U+200C–U+200F) inside
     * the text, which Urdu and mixed text need; trimmed. Empty is null; text that is not UTF-8 too.
     */
    public static function description(mixed $value): ?string
    {
        $text = self::clean($value);

        return $text === null || $text === '' ? null : $text;
    }

    /**
     * The text cleaned as description() keeps it, or null when it cannot be (not UTF-8, or a pattern gave up). Each
     * pattern reads the text once: the end is trimmed only from the start of the last run of spaces (the look-behind),
     * so a long run is never read again from each of its characters.
     */
    private static function clean(mixed $value): ?string
    {
        if (! is_string($value) || preg_match('//u', $value) !== 1) {
            return null;
        }
        $text = preg_replace('/(?:\R|\t)++/u', ' ', $value);
        $text = $text === null ? null : preg_replace('/(?![\x{200C}-\x{200F}])[\p{Cc}\p{Cf}]/u', '', $text);

        return $text === null ? null : preg_replace('/^[\s\x{200C}-\x{200F}]++|(?<![\s\x{200C}-\x{200F}])[\s\x{200C}-\x{200F}]++$/u', '', $text);
    }

    /**
     * The validation of `description`: text, at most DESCRIPTION_MAX characters once cleaned (pasted text with a line
     * break or a stray mark still saves).
     *
     * @return list<mixed>
     */
    public static function descriptionRules(): array
    {
        return ['sometimes', 'nullable', 'string', function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value)) {
                return;
            }
            $clean = self::clean($value);
            if ($clean === null) {
                $fail('validation.string')->translate();
            } elseif (mb_strlen($clean) > self::DESCRIPTION_MAX) {
                $fail('validation.max.string')->translate(['max' => (string) self::DESCRIPTION_MAX]);
            }
        }];
    }

    /**
     * Adds what a project's payload counts beyond its recordings: its files, and the newest recording, file and
     * submission (2.0.0-cc, its maker's) for its last activity.
     *
     * @template TBuilder of BuilderContract
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function withActivity(BuilderContract $query): BuilderContract
    {
        return $query->withCount('files')->withMax('captureSessions', 'started_at')->withMax('files', 'created_at')
            ->addSelect([self::NEWEST_SUBMISSION => DB::table('request_submissions')->selectRaw('max(created_at)')
                ->whereColumn('request_submissions.client_id', 'clients.id')->whereColumn('request_submissions.user_id', 'clients.user_id')]);
    }

    /** The same for one project already read. */
    public static function loadActivity(Client $client): Client
    {
        $client->loadCount('files')->loadMax('captureSessions', 'started_at')->loadMax('files', 'created_at');

        return $client->setAttribute(self::NEWEST_SUBMISSION, DB::table('request_submissions')->where('client_id', $client->id)->where('user_id', $client->user_id)->max('created_at'));
    }

    /** The newest of a recording started in it, a file added and a submission received, or null (read by withActivity). */
    public static function lastActivity(Client $client): ?Carbon
    {
        $newest = null;
        foreach (['capture_sessions_max_started_at', 'files_max_created_at', self::NEWEST_SUBMISSION] as $attribute) {
            $value = $client->getAttribute($attribute);
            if ($value === null || $value === '') {
                continue;
            }
            $at = Carbon::parse((string) $value, 'UTC');
            if ($newest === null || $at->gt($newest)) {
                $newest = $at;
            }
        }

        return $newest;
    }

    /**
     * The look fields of a project's payload (2.0.0-cd).
     *
     * @return array{icon: ?string, color_token: string, color_token_chosen: bool, description: ?string, file_count: int, last_activity_at: ?string}
     */
    public static function payload(Client $client): array
    {
        return [
            'icon' => in_array($client->icon, self::ICONS, true) ? $client->icon : null,
            'color_token' => self::token($client),
            'color_token_chosen' => in_array($client->color_token, self::COLOR_TOKENS, true),
            'description' => $client->description,
            'file_count' => (int) $client->getAttribute('files_count'),
            'last_activity_at' => self::lastActivity($client)?->toAtomString(),
        ];
    }
}
