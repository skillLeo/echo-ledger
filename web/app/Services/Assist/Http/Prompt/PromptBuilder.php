<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Prompt;

use App\Services\Assist\Http\Origin;
use App\Services\Assist\Http\PlainText;
use App\Services\Assist\Http\Pricing;
use App\Services\Assist\PromptPack;

/**
 * Building what a model reads (services/assist-relay/src/context.rs `ContextBuilder`): the pack's template for the
 * meeting type with every block filled, in the template's cache order, cut into segments at the blocks:
 *
 * 1. the system rules (cache point; the same for every session), the meeting's lines and the brief, Your preparation
 *    (pack 2.1; empty until HTTP mode sends it, V23-20), the documents, the project memory (cache point), then the
 *    facts ledger and the running summary;
 * 2. the older transcript in blocks of about 1,500 tokens (cache point after the last full block);
 * 3. the last turns word for word, "Now" (hint level and language help), and the question.
 *
 * The longest `recent` scope (Fast) leaves the older blocks out; every mode gets the facts and the summary.
 */
final class PromptBuilder
{
    /** The relay's own lines for asks the pack has no wording for (help now and the rewrites). */
    private const PARTIAL_NONE = '(none)';

    private const HELP_NOW = '(Me asked for help now: suggest what Me can say next.)';

    private const HELP_NOW_OPENING = '(Me asked for help now, before Them said anything: suggest how Me can open the call, from the brief.)';

    private const REGENERATE = 'Write a different suggestion for these words. Do not repeat the previous one.';

    private const SHORTER = 'Make the previous suggestion shorter: the first line only, at most 12 words, and at most one bullet.';

    private const FORMAL = 'Rewrite the previous suggestion in a more formal, polite tone. Keep the same facts; do not make it longer.';

    private const DETAILED = 'Make the previous suggestion more detailed: add the reason, or one example or number from the brief, the documents or the call.';

    private const HUMANIZE = 'Rewrite the previous suggestion the way Me would say it out loud: one short spoken paragraph, in Me\'s own voice.';

    private const TRANSLATE = 'Explain the previous suggestion in {language} in one or two simple lines, then give the English line to say.';

    private const REWRITE_NOW = "\n\n## Now\nRewrite the previous suggestion below. This is not a new answer: do not output SKIP, keep its facts, and add nothing that is not in the brief, the documents or the call.\n{target}\n\n## The suggestion to rewrite\nWhat Them said, the previous suggestion, and what Me asked for.\n\n";

    private const REWRITE_REGENERATE = 'Language: {language}. Write a different suggestion with the same shape as the previous one: a first line of at most 20 words, at most 2 bullets with the key words in **bold**, at most 35 words in all.';

    /** The natural style: a different suggestion in the same one spoken paragraph. */
    private const REWRITE_REGENERATE_NATURAL = 'Language: {language}. Write a different answer in the natural style: start with the point, 2 to 4 short spoken sentences, at most 45 words, first person, with contractions, 2 to 4 key words in ⟦ ⟧, and no question back. No bullets, no bold, no headings, no lists.';

    /** Said right after "Hint level: natural", so the paragraph is asked for before anything else in Now. */
    private const NATURAL_NOW = ' (one spoken paragraph of plain sentences with 2 to 4 key words in ⟦ ⟧: no bullets, no bold, no headings, no lists)';

    private const REWRITE_SHORTER = 'Language: {language}. Only a first line of at most 12 words, and at most one bullet.';

    private const REWRITE_FORMAL = 'Language: {language}. A formal, polite tone; the same shape and length as the previous suggestion.';

    private const REWRITE_DETAILED = 'Language: {language}. A first line Me can say at once, then at most 4 bullets with the key words in **bold**: the reason, and one concrete example or number from the brief, the documents or the call when there is one. At most 70 words in all.';

    private const REWRITE_HUMANIZE = 'Language: {language}. Rewrite it in the natural style. Start with the point: 2 to 4 short spoken sentences, at most 45 words, first person, with contractions, 2 to 4 key words in ⟦ ⟧, and no question back. No filler opener, no bullets, no bold, no lists.';

    private const SHORTER_NATURAL = 'Make the previous suggestion shorter: keep its main point, in 1 or 2 short sentences.';

    private const REWRITE_SHORTER_NATURAL = 'Language: {language}. The natural style, shorter: 1 or 2 short sentences, at most 20 words in all, with the main point and 2 or 3 key words in ⟦ ⟧. No bullets, no bold, no question back.';

    private const REWRITE_FORMAL_NATURAL = 'Language: {language}. A professional, polite tone, still spoken and plain: the same facts, 2 to 4 sentences, at most 45 words, 2 to 4 key words in ⟦ ⟧. Start with the point. No bullets, no bold, no question back.';

    private const REWRITE_DETAILED_NATURAL = 'Language: {language}. More detail in the natural style: 4 to 6 spoken sentences, at most 90 words in all, with one concrete example from the brief, the documents or the call, and 2 to 4 key words in ⟦ ⟧. Start with the point; plain sentences in one paragraph, no bullets, no bold, no question back.';

    private const REWRITE_TRANSLATE = 'Language: {language}, then English. First one or two simple lines in {language} that start with "{language}:" and explain the previous suggestion; then one line that starts with "Say:" and gives the English words to say.';

    private const EARLIER_DROPPED = '(The earliest parts of the call are left out; the running summary covers them.)';

    private const OLDER_LEFT_OUT = '(not included in this mode; the running summary covers it)';

    /** With a preparation, the quick answers read it instead of the documents (Go deeper reads both; the relay's). */
    public const DOCUMENTS_IN_PREP = '(left out of quick answers: Your preparation covers them)';

    public const LANGUAGES = ['urdu' => 'Urdu', 'roman_urdu' => 'Roman Urdu', 'arabic' => 'Arabic'];

    /** The answer language (settings.answer_language, contract 1.9.0-t) by its name in the prompt; English by default. */
    public const ANSWER_LANGUAGES = ['english' => 'English', 'en' => 'English', 'roman_urdu' => 'Roman Urdu', 'urdu' => 'Urdu', 'ur' => 'Urdu', 'arabic' => 'Arabic', 'ar' => 'Arabic'];

    /** @var array<string, list<string>> */
    private array $pieces = [];

    public function __construct(private readonly PromptPack $pack) {}

    public static function shipped(): self
    {
        return new self(PromptPack::shipped());
    }

    /**
     * @param  array<string, mixed>  $call  the LiveContext: brief, settings, documents, memory, facts, summary
     * @param  string  $scope  the mode's transcript scope: `recent` or `full`
     */
    public function build(array $call, Transcript $transcript, Origin $origin, string $scope): Prompt
    {
        $brief = is_array($call['brief'] ?? null) ? $call['brief'] : [];
        $settings = is_array($call['settings'] ?? null) ? $call['settings'] : [];
        $meeting = in_array($brief['meeting_type'] ?? null, PromptPack::MEETING_TYPES, true) ? (string) $brief['meeting_type'] : 'general';
        $piece = $this->pieces($meeting);
        $block = fn (int $i, string $value): string => $piece[$i].self::orNone($value);
        $prep = self::prep($call['prep'] ?? null);
        $documents = self::documents((array) ($call['documents'] ?? []));
        if ($prep !== '' && trim($documents) !== '' && $origin->kind !== 'deeper') {
            $documents = self::DOCUMENTS_IN_PREP;
        }
        $facts = array_map(fn (mixed $f): string => '- '.trim((string) $f), array_filter(array_map('strval', (array) ($call['facts'] ?? [])), fn (string $f): bool => trim($f) !== ''));
        $segments = [
            self::segment('rules', 'system', $piece[0].$this->pack->systemRules(), true),
            self::segment('brief', 'system', $block(1, self::brief($brief))),
            self::segment('prep', 'system', $block(2, $prep)),
            self::segment('documents', 'system', $block(3, $documents)),
            self::segment('memory', 'system', $block(4, (string) ($call['memory'] ?? '')), true),
            self::segment('facts', 'user', $block(5, implode("\n", $facts))),
            self::segment('summary', 'user', $block(6, (string) ($call['summary'] ?? ''))),
        ];
        $blocks = [];
        if ($scope === 'full') {
            $blocks = $transcript->blocks();
            if ($transcript->dropped() > 0 && $blocks !== []) {
                $blocks[0]['text'] = self::EARLIER_DROPPED."\n\n".$blocks[0]['text'];
            }
        }
        if ($blocks === []) {
            $value = $transcript->hasOlder() && $scope === 'recent' ? self::OLDER_LEFT_OUT : self::PARTIAL_NONE;
            $segments[] = self::segment('transcript', 'user', $piece[7].$value);
        } else {
            // Only the last closed block is a cache point (the earlier ones are inside its prefix).
            $lastClosed = null;
            foreach ($blocks as $i => $b) {
                if ($b['closed']) {
                    $lastClosed = $i;
                }
            }
            foreach ($blocks as $i => $b) {
                $text = $i === 0 ? $piece[7].$b['text'] : "\n\n".$b['text'];
                $segments[] = self::segment('transcript', 'user', $text, $i === $lastClosed);
            }
        }
        $skip = $origin->kind === Origin::ANSWER ? $origin->turnId : null;
        $latest = array_map(Transcript::line(...), array_values(array_filter($transcript->latest(), fn (array $t): bool => $t['id'] !== $skip)));
        $segments[] = self::segment('last_turns', 'user', $block(8, implode("\n", $latest)));
        $hint = in_array($settings['hint_level'] ?? null, $this->pack->hintLevels(), true) ? (string) $settings['hint_level'] : $this->pack->defaultHintLevel($meeting);
        $language = in_array($settings['language_help'] ?? null, $this->pack->languageHelp(), true) ? (string) $settings['language_help'] : 'off';
        $natural = $hint === 'natural' ? self::NATURAL_NOW : '';
        $answer = self::ANSWER_LANGUAGES[(string) ($settings['answer_language'] ?? '')] ?? 'English';
        // English, the default, adds nothing: the Now block is then the pack's, word for word.
        $answerLine = $answer === 'English' ? '' : "\nAnswer language: {$answer}";
        $now = $origin->isRewrite() ? self::rewriteNow($origin, $hint, $answer) : $piece[9].$hint.$natural.$piece[10].$language.$answerLine.$piece[11];
        $segments[] = self::segment('now', 'user', $now);
        $segments[] = self::segment('question', 'user', self::question($origin, $hint).$piece[12]);

        return new Prompt($segments, PlainText::applies($origin->kind, $hint));
    }

    /**
     * Your preparation's text (`context_update.prep.pack`; a plain string is taken as the pack too), as the relay puts
     * it in its block (context.rs `prep_block`): without its own "## Your preparation" heading, and every other line
     * that starts a Markdown heading made a plain line.
     */
    public static function prep(mixed $prep): string
    {
        $pack = is_string($prep) ? $prep : (is_array($prep) && is_string($prep['pack'] ?? null) ? $prep['pack'] : '');
        $lines = [];
        $first = true;
        foreach (preg_split('/\r\n|\n|\r/', $pack) ?: [] as $line) {
            $trimmed = ltrim($line);
            if ($first && $trimmed !== '') {
                $first = false;
                if (str_starts_with($trimmed, '#') && strcasecmp(trim(ltrim($trimmed, '#')), 'your preparation') === 0) {
                    continue;
                }
            }
            $lines[] = str_starts_with($trimmed, '#') ? ltrim(ltrim($trimmed, '#')) : $line;
        }

        return trim(implode("\n", $lines));
    }

    /** @return list<string> */
    private function pieces(string $meeting): array
    {
        return $this->pieces[$meeting] ??= $this->pack->pieces($meeting);
    }

    /** @return array{kind: string, role: string, text: string, tokens: int, cache: bool} */
    private static function segment(string $kind, string $role, string $text, bool $cache = false): array
    {
        return ['kind' => $kind, 'role' => $role, 'text' => $text, 'tokens' => Pricing::estimateTokens($text), 'cache' => $cache];
    }

    private static function orNone(string $value): string
    {
        $value = trim($value);

        return $value === '' ? self::PARTIAL_NONE : $value;
    }

    /** A rewrite's own Now block: no SKIP, no hint-level shape, and the language to write in (the relay's rewrite_now). */
    private static function rewriteNow(Origin $origin, string $hint, string $answer = 'English'): string
    {
        $natural = $hint === 'natural';
        $target = match ($origin->kind) {
            'regenerate' => $natural ? self::REWRITE_REGENERATE_NATURAL : self::REWRITE_REGENERATE,
            'shorter' => $natural ? self::REWRITE_SHORTER_NATURAL : self::REWRITE_SHORTER,
            'formal' => $natural ? self::REWRITE_FORMAL_NATURAL : self::REWRITE_FORMAL,
            'detailed' => $natural ? self::REWRITE_DETAILED_NATURAL : self::REWRITE_DETAILED,
            'humanize' => self::REWRITE_HUMANIZE,
            default => null,
        };
        if ($target === null) {
            $label = self::LANGUAGES[(string) $origin->language] ?? 'English';

            return str_replace('{target}', str_replace('{language}', $label, self::REWRITE_TRANSLATE), self::REWRITE_NOW);
        }

        return str_replace('{target}', str_replace('{language}', $answer, $target), self::REWRITE_NOW);
    }

    /** The question block: Them's words, and for help now and the rewrites what Me asked for. */
    private static function question(Origin $origin, string $hint = 'full'): string
    {
        if ($origin->kind === Origin::ANSWER) {
            return trim($origin->question);
        }
        if ($origin->kind === Origin::HELP_NOW) {
            return trim($origin->question) !== '' ? trim($origin->question)."\n\n".self::HELP_NOW : self::HELP_NOW_OPENING;
        }
        $label = self::LANGUAGES[(string) $origin->language] ?? 'English';
        $ask = match ($origin->kind) {
            'regenerate' => self::REGENERATE,
            'shorter' => $hint === 'natural' ? self::SHORTER_NATURAL : self::SHORTER,
            'formal' => self::FORMAL,
            'detailed' => self::DETAILED,
            'humanize' => self::HUMANIZE,
            default => str_replace('{language}', $label, self::TRANSLATE),
        };
        $words = trim($origin->question) === '' ? '(Me asked for help.)' : trim($origin->question);

        return $words."\n\nThe previous suggestion:\n".trim((string) $origin->previous)."\n\n".$ask;
    }

    /** @param  array<string, mixed>  $brief */
    private static function brief(array $brief): string
    {
        $person = trim((string) ($brief['counterpart'] ?? ''));
        $company = trim((string) ($brief['company'] ?? ''));
        $with = match (true) {
            $person === '' && $company === '' => '',
            $company === '' => $person,
            $person === '' => $company,
            default => "{$person} ({$company})",
        };
        $lines = [];
        foreach ([
            'Title' => trim((string) ($brief['title'] ?? '')), 'With' => $with, 'Goals' => trim((string) ($brief['goals'] ?? '')),
            'Done' => trim((string) ($brief['done'] ?? '')), 'Not done' => trim((string) ($brief['not_done'] ?? '')),
            'To discuss' => trim((string) ($brief['to_discuss'] ?? '')), "Me's instructions" => trim((string) ($brief['instructions'] ?? '')),
        ] as $label => $value) {
            if ($value !== '') {
                $lines[] = "{$label}: {$value}";
            }
        }

        return implode("\n", $lines);
    }

    /** @param  array<int, mixed>  $documents */
    private static function documents(array $documents): string
    {
        $parts = [];
        foreach ($documents as $document) {
            $text = trim((string) (is_array($document) ? ($document['text'] ?? '') : ''));
            if ($text === '') {
                continue;
            }
            $title = trim((string) ($document['title'] ?? ''));
            $parts[] = '['.($title === '' ? (string) ($document['id'] ?? '') : $title)."]\n".$text;
        }

        return implode("\n\n", $parts);
    }
}
