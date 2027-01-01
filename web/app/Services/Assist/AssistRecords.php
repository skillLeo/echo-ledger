<?php

declare(strict_types=1);

namespace App\Services\Assist;

use App\Http\Controllers\Api\Assist\AssistSessionController;
use App\Jobs\MakeAssistReportJob;
use App\Models\AssistPrep;
use App\Models\AssistSession;
use App\Models\ClientMemoryItem;
use App\Models\User;
use App\Support\AssistName;
use App\Support\NotRead;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the device API and the console do alike with a person's Call Assistant preps and sessions (v1.9 L1, L8): end a
 * session, also one whose app went away, erase one with every word of it, and write a report as Markdown.
 */
final class AssistRecords
{
    /**
     * A meeting type as people read it (the names the apps use, D4): an interview is a job interview, and a client's and
     * a boss's meeting are one kind.
     */
    public const MEETING_TYPES = ['interview' => 'Job interview', 'boss' => 'Client or boss meeting', 'existing_client' => 'Client or boss meeting', 'new_client' => 'Prospective client', 'general' => 'Other meeting'];

    /** Each type on its own, where one is chosen (a prep's Details, Call Assistant settings): the client or boss meeting's two as the apps' "with". */
    public const MEETING_CHOICES = ['interview' => 'Job interview', 'existing_client' => 'Client meeting', 'boss' => 'Boss or team meeting', 'new_client' => 'Prospective client', 'general' => 'Other meeting'];

    /** The modes a prep may keep (the apps set one from its Quality); never shown since the old speed modes went. */
    public const MODES = ['fast' => 'Fast', 'balanced' => 'Balanced', 'deep' => 'Deep', 'max' => 'Max'];

    public const HINT_LEVELS = ['keywords' => 'Keywords', 'outline' => 'Outline', 'full' => 'Full answer', 'natural' => 'Humanize answers'];

    public const LANGUAGE_HELP = ['off' => 'Off', 'urdu' => 'Urdu', 'roman_urdu' => 'Roman Urdu', 'arabic' => 'Arabic'];

    public const VERDICTS = ['good' => 'Good', 'weak' => 'Weak', 'missed' => 'Missed'];

    /** Deletes [$prep]: its texts and documents now; the soft-deleted row keeps only what a session started from it points at. */
    public static function erasePrep(AssistPrep $prep): void
    {
        // Since V23-32: the names and terms kept from it, while its key (its fields and items) still stands.
        PrepKeyTerms::forget($prep);
        // Since 1.9.0-t (Get ready): its bubbles and their originals, the preparation and the pack too.
        app(AssistPrepWork::class)->eraseItems($prep);
        $prep->forceFill([...array_fill_keys(AssistPrep::TEXT_FIELDS, null), 'my_name' => null, 'prep_result' => null, 'prep_pack' => null,
            'prep_input_hash' => null, 'prep_status' => 'none'])->save();
        $prep->documents()->detach();
        $prep->delete();
    }

    /**
     * Those of [$sessions] still on whose app went away. When that is, and where such a session ends (goneAt()), is said
     * here for everybody: the next start, the job of every 5 minutes (assist:sweep), the end and a delete. An app shows
     * that it is there at the start and with each new token (signOfLife()), which it asks for minutes before the last one
     * runs out; `assist.abandoned_after_seconds` without one, and it is gone. The relay cuts a call off where its token
     * runs out. HTTP mode does not: a call goes on there while its app cannot get a new one, so each of its lines that
     * arrives counts as well.
     *
     * @param  Builder<AssistSession>  $sessions
     * @return Builder<AssistSession>
     */
    public static function gone(Builder $sessions): Builder
    {
        $since = self::silentSince();

        return $sessions->where('status', 'active')
            ->where(fn (Builder $q) => $q->where('last_token_at', '<', $since)->orWhere(
                fn (Builder $q) => $q->whereNull('last_token_at')->where('started_at', '<', $since)))
            ->whereNot(fn (Builder $q) => $q->where('transport', AssistTransport::TRANSPORT_HTTP)
                ->whereHas('turns', fn (Builder $q) => $q->where('assist_turns.created_at', '>=', $since)));
    }

    /**
     * Where [$session] ends when its app went away: where its last token ran out (RelayToken::lasts()), so the time after
     * is not counted (in HTTP mode 15 minutes after it was asked for, or at its last line, if that came later), and never
     * later than now. Null while its app is there.
     */
    public static function goneAt(AssistSession $session): ?Carbon
    {
        $since = self::silentSince();
        $token = $session->last_token_at ?? $session->started_at;
        if (! $token->lt($since)) {
            return null;
        }
        $http = $session->transport === AssistTransport::TRANSPORT_HTTP;
        $at = $token->copy()->addSeconds($http ? (int) config('assist.token_ttl_seconds', 900) : app(RelayToken::class)->lasts($token));
        $line = $http ? $session->turns()->max('created_at') : null;
        if ($line !== null) {
            $line = Carbon::parse($line);
            if (! $line->lt($since)) {
                return null;
            }
            $at = $at->max($line);
        }

        return $at->isFuture() ? now() : $at;
    }

    /** A last sign of life before this is too old. In whole seconds, as the database keeps them: gone() and goneAt() agree. */
    private static function silentSince(): Carbon
    {
        return now()->startOfSecond()->subSeconds((int) config('assist.abandoned_after_seconds', 1200));
    }

    /**
     * [$session]'s app asks for a new token: it is there. False when the session was ended since it was read; it stays
     * ended then, and its app gets no token.
     */
    public static function signOfLife(AssistSession $session): bool
    {
        return DB::transaction(function () use ($session): bool {
            if (! self::readLocked($session) || $session->ended()) {
                return false;
            }
            $session->forceFill(['last_token_at' => now()])->save();

            return true;
        });
    }

    /**
     * Ends [$session]: now, or where its last token ran out when its app had gone away (goneAt()). True for the one who
     * ended it, who then asks for its report; false when somebody else did since it was read.
     */
    public static function endSession(AssistSession $session): bool
    {
        return self::endOnce($session, fn (AssistSession $now): Carbon => self::goneAt($now) ?? now());
    }

    /** Ends [$session] only if its app went away, and asks for its report. False when it is still on, or was ended already. */
    public static function endIfGone(AssistSession $session): bool
    {
        if (! self::endOnce($session, self::goneAt(...))) {
            return false;
        }
        MakeAssistReportJob::enqueue($session);

        return true;
    }

    /**
     * Its app, a delete, the next start and the job can end a session at the same moment. So its row is locked and read
     * again first, and only one still on is ended, where [$at] says for it as it is now (null: it stays on, its app came
     * back meanwhile). It has one end, and one of them gets true: one report.
     *
     * @param  Closure(AssistSession): ?Carbon  $at
     */
    private static function endOnce(AssistSession $session, Closure $at): bool
    {
        return DB::transaction(function () use ($session, $at): bool {
            $end = self::readLocked($session) && ! $session->ended() ? $at($session) : null;
            if ($end === null) {
                return false;
            }
            AssistSessionController::close($session, $end);
            // What its token held is free now: a report that waited for it comes.
            DB::afterCommit(fn () => MakeAssistReportJob::wake($session));

            return true;
        });
    }

    /** Reads [$session] again as it is now and locks its row until the transaction around it ends. False when it has no row left. */
    private static function readLocked(AssistSession $session): bool
    {
        $now = AssistSession::query()->withoutGlobalScopes()->whereKey($session->id)->lockForUpdate()->first();
        if (! $now instanceof AssistSession) {
            return false;
        }
        $session->setRawAttributes($now->getAttributes(), true);

        return true;
    }

    /** Deletes [$session] and every word of it (ending it first, as endSession() does); its usage stays counted. */
    public static function eraseSession(AssistSession $session): void
    {
        if (! $session->ended()) {
            self::endSession($session);
        }
        DB::transaction(function () use ($session): void {
            // As it is now, under its lock: a report stored since it was read goes too, and one being stored waits and then
            // finds the session gone.
            self::readLocked($session);
            $session->turns()->delete();
            $session->suggestions()->delete();
            // The lines of its report in a project's memory go with it, pinned ones too: no screen shows them (handedOn()).
            ClientMemoryItem::query()->withoutGlobalScopes()->where('assist_session_id', $session->id)->delete();
            $session->forceFill(['report' => null, 'summary' => null, 'facts' => null, 'report_status' => 'none'])->save();
            $session->delete();
        });
    }

    /**
     * The report as Markdown (the console's Download), from what GET …/report gives. Every word that came from the call
     * or the model goes through md(): nothing in it can become a link, an image, HTML or a table cell of its own. The
     * assistant's name is the one the ca_names flag gives [$user] (the signed-in person when null; AssistName).
     *
     * @param  array<string, mixed>  $report
     */
    public static function markdown(array $report, string $timezone, ?User $user = null): string
    {
        $one = fn (mixed $v): string => self::md((string) preg_replace('/\s+/u', ' ', is_scalar($v) ? (string) $v : ''));
        $when = isset($report['started_at']) ? now()->parse((string) $report['started_at'])->setTimezone($timezone)->format('j M Y, H:i') : '';
        $kind = ($report['practice'] ?? false) ? 'Practice' : AssistName::key('Call Assistant', $user);
        $title = trim((string) ($report['title'] ?? ''));
        $out = ['# '.($title !== '' ? $one($title) : $kind.' report'), ''];
        $out[] = self::md(sprintf('%s · %s · %s · %s', $kind, self::MEETING_TYPES[$report['meeting_type'] ?? 'general'] ?? 'Other meeting', $when, self::duration((int) ($report['seconds'] ?? 0), 'en')));
        $out[] = '';
        if (is_array($report['not_read'] ?? null)) {
            $out = [...$out, '**'.$one(NotRead::sentence($report['not_read'], 'en')).'** What was said there can be missing from this report.', ''];
        }
        if (is_string($report['summary'] ?? null) && trim($report['summary']) !== '') {
            $out = [...$out, '## Summary', '', self::paragraphs($report['summary']), ''];
        }
        if (is_array($report['summary_translation'] ?? null)) {
            $language = self::LANGUAGE_HELP[$report['summary_translation']['language'] ?? ''] ?? 'Translated';
            $out = [...$out, '## Summary ('.$language.')', '', self::paragraphs((string) ($report['summary_translation']['text'] ?? '')), ''];
        }
        // Since V23-30: the follow-up message, the questions to practice again and what came up from the prep.
        if (is_array($report['follow_up'] ?? null)) {
            $out = [...$out, '## Follow-up message', '', self::paragraphs((string) ($report['follow_up']['message'] ?? '')), ''];
        }
        if (($report['practice_again'] ?? []) !== []) {
            $out = [...$out, '## Practice again', '', ...array_map(fn (mixed $q): string => '- '.$one(is_array($q) ? ($q['question'] ?? '') : ''), (array) $report['practice_again']), ''];
        }
        if (is_array($report['prep_coverage'] ?? null)) {
            $out = [...$out, '## From my prep', '', sprintf((int) ($report['prep_coverage']['total'] ?? 0) === 1 ? '%d of %d question came up.' : '%d of %d questions came up.', (int) ($report['prep_coverage']['came_up'] ?? 0), (int) ($report['prep_coverage']['total'] ?? 0)),
                ...array_map(fn (mixed $q): string => '- '.$one($q), (array) ($report['prep_coverage']['questions'] ?? [])), ''];
        }
        if (($report['qa'] ?? []) !== []) {
            $out = [...$out, '## Questions and answers', '', '| # | Question | What I said | Suggested | How it went | A better answer |', '|---|---|---|---|---|---|'];
            foreach ((array) $report['qa'] as $row) {
                $out[] = sprintf('| %d | %s | %s | %s | %s | %s |', (int) ($row['index'] ?? 0), $one($row['question'] ?? ''), ($row['answer'] ?? null) === null ? '—' : $one($row['answer']),
                    ($row['hint']['text'] ?? null) === null ? '—' : $one($row['hint']['text']), self::VERDICTS[$row['verdict'] ?? ''] ?? '—', $one($row['better_answer'] ?? ''));
            }
            $out[] = '';
        }
        $lists = [
            ['mistakes', 'Against the facts', fn (mixed $m): string => is_array($m) ? $one($m['said'] ?? '').' — '.$one($m['fact'] ?? '') : $one($m)],
            ['promises', 'Promises I made', $one],
            ['action_items', 'Action items', $one],
        ];
        // A promise that Action items already lists is written there only.
        $report['promises'] = self::newPromises((array) ($report['promises'] ?? []), (array) ($report['action_items'] ?? []));
        foreach ($lists as [$key, $heading, $format]) {
            if (($report[$key] ?? []) !== []) {
                $out = [...$out, '## '.$heading, '', ...array_map(fn (mixed $item): string => '- '.$format($item), (array) $report[$key]), ''];
            }
        }
        $c = (array) ($report['coaching'] ?? []);
        $out = [...$out, '## Coaching', ''];
        $out[] = '- Words per minute: '.(is_int($c['words_per_minute'] ?? null) ? $c['words_per_minute'] : '—');
        $top = array_map(fn (mixed $f): string => $one($f['word'] ?? '').' ×'.(int) ($f['count'] ?? 0), (array) ($c['filler_words']['top'] ?? []));
        $out[] = '- Filler words: '.(int) ($c['filler_words']['count'] ?? 0).($top !== [] ? ' ('.implode(', ', $top).')' : '');
        $out[] = '- I talked: '.(is_int($c['talk_ratio']['me'] ?? null) ? $c['talk_ratio']['me'].'%' : '—');
        $out[] = '- Long pauses before an answer: '.(int) ($c['long_pauses']['count'] ?? 0);
        foreach ((array) ($c['grammar'] ?? []) as $fix) {
            $out[] = '- “'.$one($fix['said'] ?? '').'” → “'.$one($fix['better'] ?? '').'” ('.$one($fix['why'] ?? '').')';
        }
        $out[] = '';
        if (is_array($report['follow_up_email'] ?? null)) {
            $out = [...$out, '## Follow-up email', '', '**'.$one($report['follow_up_email']['subject'] ?? '').'**', '', self::paragraphs((string) ($report['follow_up_email']['body'] ?? '')), ''];
        }
        if (($left = (array) ($report['follow_up_email']['left_out'] ?? $report['email_left_out'] ?? [])) !== []) {
            $out = [...$out, 'Left out of the email, because nobody said this in the call: '.implode(', ', array_map(fn (mixed $sentence): string => '“'.$one($sentence).'”', $left)), ''];
        }
        if (($report['facts'] ?? []) !== []) {
            $out = [...$out, '## Facts noted during the call', '', ...array_map(fn (mixed $f): string => '- '.$one($f), (array) $report['facts']), ''];
        }

        return implode("\n", $out);
    }

    /**
     * One line of free text made inert in Markdown: the backslash first, then & and < as HTML entities (no tag, no
     * entity of its own), then every character Markdown reads (` * _ [ ] ( ) > # ! | ~), and a line-start marker
     * (- + or a number and a dot) so it cannot start a list. What shows is the text as written.
     */
    public static function md(string $text): string
    {
        $text = str_replace('\\', '\\\\', $text);
        $text = str_replace(['&', '<'], ['&amp;', '&lt;'], $text);
        $text = (string) preg_replace('/([`*_\[\]()>#!|~])/u', '\\\\$1', $text);
        $text = (string) preg_replace('/^(\s*)([-+])/u', '$1\\\\$2', $text);

        return (string) preg_replace('/^(\s*\d+)\./u', '$1\\\\.', $text);
    }

    /** Several lines of free text as escaped paragraphs, one a line. */
    public static function paragraphs(string $text): string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\R/u', $text) ?: []), fn (string $l): bool => $l !== ''));

        return implode("\n\n", array_map(fn (string $l): string => self::md((string) preg_replace('/\s+/u', ' ', $l)), $lines));
    }

    /**
     * A call's length in the console's language, a part that is 0 left out and none padded: 25 min, 25 min 7 s, 45 s,
     * 1 h 5 min, 2 h (25 منٹ 7 سیکنڈ in Urdu, with 1 گھنٹہ and 2 گھنٹے). The Markdown download asks for English.
     */
    public static function duration(int $seconds, ?string $locale = null): string
    {
        $seconds = max(0, $seconds);
        if ($seconds >= 3600) {
            [$hours, $minutes] = [intdiv($seconds, 3600), intdiv($seconds % 3600, 60)];

            // One "h" in English; Urdu says گھنٹہ for 1 and گھنٹے for more (its two forms in ur.json).
            return $minutes === 0 ? trans_choice(':hours h', $hours, ['hours' => $hours], $locale)
                : trans_choice(':hours h :minutes min', $hours, ['hours' => $hours, 'minutes' => $minutes], $locale);
        }
        [$minutes, $rest] = [intdiv($seconds, 60), $seconds % 60];

        return match (true) {
            $minutes === 0 => __(':seconds s', ['seconds' => $rest], $locale),
            $rest === 0 => __(':minutes min', ['minutes' => $minutes], $locale),
            default => __(':minutes min :seconds s', ['minutes' => $minutes, 'seconds' => $rest], $locale),
        };
    }

    /**
     * The promises Action items doesn't already say: the report's AI writes both lists, and a promise ("Send the code
     * sample by Friday") is often an action item word for word. Compared without case, spaces or a closing full stop.
     *
     * @param  array<int, mixed>  $promises
     * @param  array<int, mixed>  $actions
     * @return list<mixed>
     */
    public static function newPromises(array $promises, array $actions): array
    {
        $key = fn (mixed $line): string => is_string($line) ? mb_strtolower((string) preg_replace(['/\s+/u', '/[\s.。۔]+$/u'], [' ', ''], trim($line))) : '';
        $said = array_flip(array_filter(array_map($key, $actions)));

        return array_values(array_filter($promises, fn (mixed $p): bool => ! is_string($p) || ! isset($said[$key($p)])));
    }
}
