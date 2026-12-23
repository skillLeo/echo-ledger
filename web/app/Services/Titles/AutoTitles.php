<?php

declare(strict_types=1);

namespace App\Services\Titles;

use App\Enums\TranscriptKind;
use App\Enums\TranscriptStatus;
use App\Jobs\MakeAutoTitleJob;
use App\Models\CaptureSession;
use App\Models\Transcript;
use App\Models\UsageLedgerEntry;
use App\Services\CredentialVault;
use App\Services\Usage\AiPause;
use App\Services\Views\TranscriptViews;
use App\Stt\ScriptCheck;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Automatic titles (since v1.5, Phase 1C; docs/API.md "Easy, trustworthy, clear"): when a recording's final transcript
 * is ready and nobody gave it a title, it gets a short one from what was said (Claude Haiku; the first words when no
 * key is set), marked `title_auto`. A title set by a person is never replaced. A call whose person is known (a name,
 * a meeting's name or a number) shows them ("Call with Omar Khan"), so it gets none (docs/API.md "Title from the person").
 *
 * Since U19 a recording that opens in Roman Urdu (Urdu and mixed calls by default) gets its title in Roman Urdu: from the
 * Roman Urdu view when it is made, else the writer is asked for Roman Urdu. An automatic title already in Urdu letters
 * is written again in Roman Urdu when that view is in (afterViews); a person's own title is never touched.
 */
final class AutoTitles
{
    public const MAX = 60;

    /** Words the first-words title takes at most. */
    private const FIRST_WORDS = 8;

    /** Common endings of web addresses that mail apps link without a scheme ("pay.com", "shop.pk"). */
    private const LINKED_ENDINGS = ['com', 'net', 'org', 'info', 'biz', 'io', 'co', 'ai', 'app', 'dev', 'me', 'xyz', 'site',
        'online', 'shop', 'store', 'link', 'click', 'top', 'live', 'pro', 'page', 'pk', 'uk', 'us', 'in', 'ae', 'sa', 'de',
        'ru', 'cn', 'tk', 'ly', 'to', 'gg', 'cc', 'tv', 'ws', 'vip', 'club', 'email', 'support', 'help', 'win', 'work'];

    public function __construct(private readonly TitleWriter $writer, private readonly CredentialVault $vault) {}

    /**
     * Whether [$session] has no title of its own and nothing better to show. Since v1.6 a title nobody chose ("Voice
     * note", a file's name such as "PTT-20261108-WA0012") counts as none (GenericTitles), and since 2.0.0-ah so does
     * the name of any imported file ("WhatsApp Video 2026-12-02 at 12.07.41 (1)"), kept in `file_name`.
     */
    public static function wanted(CaptureSession $session): bool
    {
        // Since 2.0.0-k: never where a person is known (a name, or a number), as the title is theirs.
        return ! $session->title_by_person && $session->titleNobodyChose() && $session->personTitle() === null;
    }

    /** Queues the title of [$transcript]'s recording when it is a finished final transcript of an untitled one. Never throws. */
    public function afterTranscript(Transcript $transcript): void
    {
        try {
            if ($transcript->kind !== TranscriptKind::Final || $transcript->status !== TranscriptStatus::Completed) {
                return;
            }
            $session = CaptureSession::withTrashed()->withoutGlobalScopes()->find($transcript->capture_session_id);
            if ($session !== null && self::wanted($session)) {
                MakeAutoTitleJob::dispatch($session->id);
            }
        } catch (Throwable $e) {
            Log::info('Automatic title not started', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** A title cleared by a person: the automatic one is asked for again when the transcript is ready. Never throws. */
    public function ask(CaptureSession $session): void
    {
        $final = Transcript::query()->where('capture_session_id', $session->id)->where('kind', TranscriptKind::Final->value)->first();
        if ($final !== null) {
            $this->afterTranscript($final);
        }
    }

    /** Writes the title (on the queue). Leaves a recording that got a title in the meantime alone. */
    public function make(CaptureSession $session): void
    {
        $final = Transcript::query()->where('capture_session_id', $session->id)->where('kind', TranscriptKind::Final->value)
            ->where('status', TranscriptStatus::Completed->value)->first();
        if ($final === null || ! self::wanted($session)) {
            return;
        }
        $roman = self::opensInRoman($final);
        $romanText = $roman ? self::romanText($final) : '';
        $text = $romanText !== '' ? $romanText : self::plainText($final);
        if ($text === '') {
            return;
        }
        $title = $this->write($session, $text, TranscriptViews::sourceLanguage($final), $roman);
        $title = $title !== null && $title !== '' ? $title : self::firstWords($text);
        if ($title === '') {
            return;
        }
        // Only while still untitled (or still the title nobody chose): a person who named it meanwhile wins.
        $before = $session->title;
        $saved = CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($session->id)
            // Since 2.0.0-k: never over a title a person gave by renaming meanwhile, even the same generic words.
            ->where('title_by_person', false)
            ->where(function ($q) use ($before): void {
                $q->whereNull('title')->orWhere('title', '');
                if ($before !== null && $before !== '') {
                    $q->orWhere('title', $before);
                }
            })
            ->update(['title' => $title, 'title_auto' => true, 'updated_at' => now()]);
        if ($saved > 0) {
            $session->forceFill(['title' => $title, 'title_auto' => true]);
        }
    }

    /**
     * Since U19: once the Roman Urdu view of a recording that opens in it is made, an automatic title still in Urdu
     * letters ("میٹنگ ٹائم اور ٹیکس فارم کی اصلاح") is written again in Roman Urdu from that view. Only an automatic
     * title (never one a person gave, whatever its words), only while it is still the same. Never throws.
     * Without [$askWriter] the title is the view's first words, with no call to the title writer (nothing billed).
     */
    public function afterViews(Transcript $transcript, bool $askWriter = true): void
    {
        try {
            if ($transcript->kind !== TranscriptKind::Final || ! self::opensInRoman($transcript)) {
                return;
            }
            $session = CaptureSession::withTrashed()->withoutGlobalScopes()->find($transcript->capture_session_id);
            if ($session === null || ! self::wantsRoman($session)) {
                return;
            }
            $text = self::romanText($transcript);
            if ($text === '') {
                return;
            }
            // [$askWriter] false (echoledger:roman-titles --from-view-only): the view's first words, no model call.
            $title = $askWriter ? $this->write($session, $text, TranscriptViews::sourceLanguage($transcript), true) : null;
            // The words from the view when the writer still answered in Urdu letters (or there is no key).
            if ($title === null || $title === '' || self::hasUrduLetters($title)) {
                $title = self::firstWords($text);
            }
            if ($title === '' || self::hasUrduLetters($title)) {
                return;
            }
            $saved = CaptureSession::withTrashed()->withoutGlobalScopes()->whereKey($session->id)
                ->where('title_by_person', false)->where('title_auto', true)->where('title', $session->title)
                ->update(['title' => $title, 'updated_at' => now()]);
            if ($saved > 0) {
                $session->forceFill(['title' => $title]);
            }
        } catch (Throwable $e) {
            Log::info('Automatic title not made Roman', ['transcript' => $transcript->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);
        }
    }

    /** Whether [$session]'s title is an automatic one in Urdu letters (one a person gave is theirs, in any script). */
    public static function wantsRoman(CaptureSession $session): bool
    {
        return $session->title_auto && ! $session->title_by_person && self::hasUrduLetters((string) $session->title);
    }

    /** Whether [$final] opens in its Roman Urdu view (Settings → Transcription; Urdu and mixed calls by default). */
    public static function opensInRoman(Transcript $final): bool
    {
        return TranscriptViews::defaultView(TranscriptViews::available($final), TranscriptViews::sourceLanguage($final)) === 'roman';
    }

    /** The Roman Urdu view's words without speakers or markers (as plainText), or '' while it is not made. */
    public static function romanText(Transcript $final): string
    {
        $lines = app(TranscriptViews::class)->textsFor($final, 'roman');
        if ($lines === null) {
            return '';
        }

        return self::plainText(new Transcript(['segments' => array_map(fn (?string $l): array => ['text' => (string) $l], $lines)]));
    }

    public static function hasUrduLetters(string $text): bool
    {
        return ScriptCheck::counts($text)['arabic'] > 0;
    }

    /**
     * The writer's title (billed), or null without a key or when it could not answer; since launch (2.3) also while the
     * month's AI spend is at its stop (AiPause): the title is then the first words, as without a key.
     */
    private function write(CaptureSession $session, string $text, string $language, bool $roman): ?string
    {
        if (! $this->configured() || AiPause::on()) {
            return null;
        }
        try {
            $answer = $this->writer->title($text, $language, $roman);
            $this->bill($session, $answer);

            return self::clean($answer['title']);
        } catch (Throwable $e) {
            Log::info('Automatic title fell back to the first words', ['session' => $session->id, 'error' => mb_substr($e->getMessage(), 0, 200)]);

            return null;
        }
    }

    /** The transcript's words without speakers or markers. */
    public static function plainText(Transcript $transcript): string
    {
        $lines = array_map(fn (array $s): string => (string) ($s['text'] ?? ''), $transcript->segments ?? []);
        $text = implode(' ', $lines !== [] ? $lines : [(string) $transcript->text]);
        $text = (string) preg_replace('/\[(?:unclear(?::[^\]]*)?)\]/u', ' ', $text);
        $text = (string) preg_replace('/\[\?([^\]]+)\]/u', '$1', $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }

    /**
     * One line, no quotes or closing full stop, at most 60 characters cut at a word, and no web or email address: the
     * title goes into the "Transcript ready" email, where many mail apps turn one into a link (SW-17). Empty when
     * fewer than 2 words are left without them: the recording's first words are used instead.
     */
    public static function clean(string $title): string
    {
        $title = trim((string) preg_replace('/\s+/u', ' ', $title));
        $title = trim($title, " \t\"'“”‘’«»");
        $title = (string) preg_replace('/[.。۔]+$/u', '', $title);
        $words = explode(' ', $title);
        $kept = self::withoutAddresses($words);
        if (count($kept) < count($words)) {
            $title = count($kept) < 2 ? '' : implode(' ', $kept);
        }

        return self::fit($title);
    }

    /** The first words of the transcript, as the title without a key. */
    public static function firstWords(string $text): string
    {
        $words = array_slice(self::withoutAddresses(preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: []), 0, self::FIRST_WORDS);
        $title = rtrim(implode(' ', $words), ' ,،.۔;:!?؟');

        return self::fit($title);
    }

    /**
     * [$words] without the ones a mail app may turn into a link: a web address (with a scheme, www. or a path), an
     * email address, or a name ending in a common domain ("pay.com"). "Node.js", "v1.2" and "3.5" stay.
     *
     * @param  list<string>  $words
     * @return list<string>
     */
    private static function withoutAddresses(array $words): array
    {
        return array_values(array_filter($words, function (string $word): bool {
            $word = trim($word, " \t\"'“”‘’«»()[]{}<>,،.۔;:!?؟");
            if (preg_match('#^[a-z][a-z0-9+.-]*://|^www\.|^[^@\s]+@[^@\s]+\.\p{L}{2,}$#iu', $word) === 1) {
                return false;
            }
            if (preg_match('#^(?:[\p{L}\p{N}-]+\.)+(\p{L}{2,24})([/?\#:]\S*)?$#u', $word, $m) !== 1) {
                return true;
            }

            return ($m[2] ?? '') === '' && ! in_array(mb_strtolower($m[1]), self::LINKED_ENDINGS, true);
        }));
    }

    private static function fit(string $title): string
    {
        if (mb_strlen($title) <= self::MAX) {
            return $title;
        }
        $cut = mb_substr($title, 0, self::MAX - 1);
        $space = mb_strrpos($cut, ' ');

        return rtrim($space !== false && $space > 20 ? mb_substr($cut, 0, $space) : $cut, ' ,،-—').'…';
    }

    private function configured(): bool
    {
        $key = $this->vault->get('anthropic', 'api_key');

        return $key !== null && $key !== '';
    }

    /** @param  array{input_tokens: int, output_tokens: int, model: string}  $usage */
    private function bill(CaptureSession $session, array $usage): void
    {
        [$in, $out] = ClaudeTitleWriter::PRICES[$usage['model']] ?? ClaudeTitleWriter::PRICES[ClaudeTitleWriter::MODEL];
        UsageLedgerEntry::query()->withoutGlobalScopes()->create([
            'user_id' => $session->user_id,
            'workspace_id' => $session->workspace_id,
            'device_id' => $session->device_id,
            'capture_session_id' => $session->id,
            'client_id' => $session->client_id,
            'report_id' => 'title/'.$session->id.'/'.Str::ulid(),
            'source' => UsageLedgerEntry::SOURCE_SERVER,
            'use_case' => 'auto_title',
            'provider' => 'claude',
            'model' => mb_substr($usage['model'], 0, 64),
            'duration_ms' => 0,
            'channels' => 1,
            'billed_ms' => 0,
            'input_tokens' => $usage['input_tokens'],
            'output_tokens' => $usage['output_tokens'],
            'unit_price_usd' => 0,
            'cost_usd' => round(($usage['input_tokens'] * $in + $usage['output_tokens'] * $out) / 1_000_000, 6),
            'billable' => true,
            'occurred_at' => now(),
        ]);
    }
}
