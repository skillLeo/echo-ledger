<?php

declare(strict_types=1);

namespace App\Stt;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Models\CaptureSession;
use App\Models\Scopes\WorkspaceScope;
use App\Models\Transcript;

/**
 * Whether a recording on Auto is most likely in Urdu, before an engine hears it. AssemblyAI-STT-3.7 writes Urdu it was
 * not told about in Hindi letters (5 of 5 recordings, measured 2026-12-25), and the server then runs it once more as
 * Urdu (TranscriptStore): paid for twice and waited for twice. Only the model depends on this answer, never the language.
 */
final class UrduExpected
{
    /** How many recordings before this one count, and how many of them must have a known language. */
    private const LAST = 5;

    private const KNOWN = 2;

    /** Urdu from this share of the letters: from here on Hindi letters are run again too (ScriptCheck::wrongScript). */
    private const SHARE = 0.2;

    /** Letters Urdu writes and Arabic never does: ٹ ڈ ڑ ں ھ ہ ۃ ی ے ۓ ک. */
    private const URDU_ONLY = '/[\x{0679}\x{0688}\x{0691}\x{06BA}\x{06BE}\x{06C1}\x{06C3}\x{06CC}\x{06D2}\x{06D3}\x{06A9}]/u';

    /** Text in Arabic script is Urdu when at least this share of it is such letters (one name in an Arabic call is less). */
    private const URDU_ONLY_SHARE = 0.1;

    /** The recording's own captions, else the last recordings of its project, else those of its person. */
    public static function in(CaptureSession $session): bool
    {
        return self::captions($session)
            ?? ($session->client_id === null ? null : self::lastOnes($session, 'client_id'))
            ?? self::lastOnes($session, 'user_id')
            ?? false;
    }

    /** What the live captions say, or null without them or with too few words. */
    private static function captions(CaptureSession $session): ?bool
    {
        $text = (string) $session->liveTranscript()->value('text');
        $c = ScriptCheck::counts($text);
        $letters = $c['arabic'] + $c['devanagari'] + $c['latin'];
        if ($letters < ScriptCheck::MIN_LETTERS) {
            return null;
        }
        $urdu = (int) preg_match_all(self::URDU_ONLY, $text) >= self::URDU_ONLY_SHARE * $c['arabic'] ? $c['arabic'] : 0;

        return ($urdu + $c['devanagari']) / $letters >= self::SHARE;
    }

    /** Whether most of the last recordings with the same [$column] were in Urdu, or null when too few are known. */
    private static function lastOnes(CaptureSession $session, string $column): ?bool
    {
        $same = CaptureSession::query()->withoutGlobalScope(WorkspaceScope::class)->where('workspace_id', $session->workspace_id)
            ->where($column, $session->getAttribute($column))->whereKeyNot($session->id)->select('id');
        $heard = Transcript::query()->whereIn('capture_session_id', $same)->where('kind', TranscriptKind::Final)->where('status', TranscriptStatus::Completed)
            ->latest('completed_at')->latest('id')->limit(self::LAST)->pluck('language')
            ->map(fn (?string $language): ?string => LanguageChoice::normalize($language))->filter();

        return $heard->count() < self::KNOWN ? null : $heard->filter(fn (string $language): bool => $language === 'ur')->count() * 2 > $heard->count();
    }
}
