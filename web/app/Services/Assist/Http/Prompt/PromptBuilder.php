<?php

declare(strict_types=1);

namespace App\Services\Assist\Http\Prompt;

use App\Services\Assist\Http\Origin;
use App\Services\Assist\Http\PlainText;
use App\Services\Assist\Http\Pricing;
use App\Services\Assist\Http\Text;
use App\Services\Assist\PromptPack;

/**
 * Building what a model reads (services/assist-relay/src/context.rs `ContextBuilder`, the same text byte for byte):
 * the pack's template for the meeting type with every block filled, in the template's cache order, cut into segments
 * at the blocks:
 *
 * 1. the system rules (cache point; the same for every session), the meeting block and the brief, Me's preparation
 *    (empty until HTTP mode sends it, V23-20), the documents, the project memory (cache point);
 * 2. the older transcript in blocks of about 1,500 tokens (cache point after the last full block), then the facts
 *    ledger and the running summary, which change during the call;
 * 3. the last turns word for word, the question, a rewrite's previous answer, and now: the settings, a question-type
 *    hint and the task line.
 *
 * Every piece of material sits in a tag with the session's random id (`<brief id="…">`). The `recent` scope (Fast)
 * leaves the older blocks out; every mode gets the facts and the summary.
 */
final class PromptBuilder
{
    /** The task lines (the relay's `asks`, word for word). */
    private const ANSWER = 'Answer the question as Me, following the rules: the direct answer first, plain spoken sentences, and the length the question needs, with 2 to 4 key words in ⟦ ⟧. Or output exactly SKIP.';
    private const ANSWER_STYLE = 'Answer the question as Me, in the {style} style of the rules. Or output exactly SKIP.';
    private const PARTIAL = 'Them may still be finishing this sentence. Answer what is already clear.';
    private const HELP_NOW = 'Me pressed Help me now. Answer Them\'s last words as Me. If they need no reply, suggest the most useful next thing Me can say: a short answer to the last open question, a check question, or a next step. Do not output SKIP.';
    private const OPENING_UPDATE = 'Me pressed Help me now before Them said anything. Write the opening Me can say as the meeting starts. Begin with a short hello, and add Me\'s name if Them may not know Me well or several people are on the call. Then say what is done, most important first, and what it means for Them when the brief says. Then say what is left, with dates only from the brief, and leave this part out completely when nothing is left. Then make one clear ask if the brief has one. End by handing over, for example by asking what they\'d like to look at first. Say a group of items as one sentence, not as a list. Use three to five short sentences, at most 45 words, with 2 to 4 key words in ⟦ ⟧. Do not output SKIP.';
    private const OPENING_INTERVIEW = 'Me pressed Help me now before the interview started. Write a short, warm hello Me can say, in one or two sentences, using Them\'s name if the brief has it. Do not output SKIP.';
    private const OPENING = 'Me pressed Help me now before Them said anything. Suggest how Me can open the call, from the brief, in one or two short sentences. Do not output SKIP.';
    private const REGENERATE = 'Write a different answer to the same words: another angle or another real example, with the same rules, at most 45 words and 2 to 4 key words in ⟦ ⟧. Do not begin with the same words as the previous answer. This is a rewrite: do not output SKIP.';
    private const REGENERATE_STYLE = 'Write a different answer to the same words, in the {style} style of the rules: another angle or another real example. Do not begin with the same words as the previous answer. This is a rewrite: do not output SKIP.';
    private const SHORTER = 'Rewrite the previous answer shorter, for when Me needs to say less. Keep its main point, its key fact or number, and Me\'s voice. Write one or two full spoken sentences, at most 20 words, with 2 or 3 key words in ⟦ ⟧. If the previous answer is already one sentence, keep only its core, in about 10 words. This is a rewrite: do not output SKIP.';
    private const SHORTER_STYLE = 'Rewrite the previous answer shorter: only a first line of at most 12 words, and at most one line that starts with "- ". This is a rewrite: do not output SKIP.';
    private const DETAILED = 'Rewrite the previous answer fuller, for when Them wants more. Keep its first sentence or its idea. Add what it is missing from these: the reason or how it worked, one concrete example or number from the brief, the documents or the call, and the result or what it means for Them. Use 4 to 6 spoken sentences in one paragraph, at most 90 words, with 2 to 4 key words in ⟦ ⟧. Add nothing that is not in the brief, the documents, the memory or the call. This is a rewrite: do not output SKIP.';
    private const DETAILED_STYLE = 'Rewrite the previous answer fuller, in the {style} style of the rules: a first line Me can say at once, then at most 4 lines that start with "- ", with the reason and one concrete example or number from the brief, the documents or the call. At most 70 words in all. This is a rewrite: do not output SKIP.';
    private const DEEPER = 'Go deeper: write a stronger answer to the same question. Use everything you have: the job description and the CV, or what the client expects and Me\'s work status, the brief, the documents and the project memory, the facts and the whole call. Work out what Them really wants to know and which of Me\'s real experience fits best, then write the answer in Me\'s voice, ready to say. Start with a direct first sentence. Then give the reasoning and one or two concrete details from the material, and when it helps, one honest trade-off or limit. For technical questions, be precise and correct, and prefer a simple true statement to an impressive vague one. Use spoken sentences, at most 160 words in all, with 2 to 4 key words in ⟦ ⟧. Make it better than the previous answer, not just longer. Invent nothing: when the material lacks a fact, say so in Me\'s honest words. When code helps, put it after the spoken part: a line "Code:", then the code, at most 15 lines. This is a rewrite: do not output SKIP.';
    private const FORMAL = 'Rewrite the previous answer for a formal setting. Keep the same facts, the same meaning and the first person. Use polished, complete sentences. Replace casual words, such as yeah, stuff, kind of or gonna, with plain professional ones, and drop any thinking sounds. Use fewer contractions, but keep it warm and natural, not stiff. Do not add jargon or long words. Keep the same length or shorter, with 2 to 4 key words in ⟦ ⟧. This is a rewrite: do not output SKIP.';
    private const FORMAL_STYLE = 'Rewrite the previous answer in a formal, polite tone, in the same {style} style and the same length or shorter. This is a rewrite: do not output SKIP.';
    private const SIMPLER = 'Say the previous answer again in {simple}: short, common words (A2 to B1 level), 2 to 4 sentences of at most 12 words each, at most 45 words in all, the same facts, with 2 to 4 key words in ⟦ ⟧. Start with the point. This is a rewrite: do not output SKIP.';
    private const HUMANIZE = 'Rewrite the previous answer in Me\'s natural spoken voice, following the voice rules: the direct answer first, 2 to 4 short sentences, first person, contractions, no stock phrases, at most 45 words, with 2 to 4 key words in ⟦ ⟧. Keep the facts. This is a rewrite: do not output SKIP.';
    private const TRANSLATE = 'Help Me understand this moment in {language}, then give the English words to say. Write exactly two lines. The first line starts with {prefix} and is written in {script}, in simple everyday {language} as people speak it at work. In one or two short sentences, say what Them is asking or wants, and what the answer says. Explain the meaning rather than translating word for word: when Them used an idiom or a technical term, say what it means. Keep work and technical words in English letters, for example notice period, deadline, bugs, API or database. The second line starts with Say: and gives the English answer to say: the previous answer with the same facts, in simpler words if it had hard ones, at most 60 words. This is a rewrite: do not output SKIP.';
    private const EARLIER_DROPPED = '(The earliest parts of the call are left out; the running summary covers them.)';
    private const OLDER_LEFT_OUT = '(not included in this mode; the running summary covers it)';
    private const DEFAULT_TAG = 's0';

    private const NONE = '(none)';

    /** The question-type hints (the relay's `QuestionType::hint`). */
    private const HINTS = [
        'intro' => 'Likely question type: tell me about yourself. Say what Me does now, what Me did before that matters here, and why this role.',
        'story' => 'Likely question type: a story. The situation in one short sentence, mostly what Me did, then the result, with a number when there is one.',
        'concept' => 'Likely question type: a technical concept. The plain answer first, then how it works or why it matters, then one example.',
        'design' => 'Likely question type: how Me would do something. The approach first, then the main step, then one trade-off or risk.',
        'fact' => 'Likely question type: a quick fact or a yes or no. One or two sentences, up to about 25 words.',
        'update' => 'Likely question type: a status update. What is done, what is left only when something is, and the next step.',
        'greeting' => 'Likely question type: small talk. One short, friendly sentence.',
    ];

    /** With a preparation, the quick answers read it instead of the documents (Go deeper reads both; the relay's). */
    public const DOCUMENTS_IN_PREP = '(left out of quick answers: Me\'s preparation covers them)';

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
     * The session's tag id: stable for the session (so the cached prefix stays the same) and unguessable from what the
     * app or the call sees (the app key signs it), so the call's words can't close a tag early.
     */
    public static function tag(string $sessionId): string
    {
        return substr(hash_hmac('sha256', 'assist-tag:'.$sessionId, (string) config('app.key')), 0, 8);
    }

    /**
     * @param  array<string, mixed>  $call  the LiveContext: brief, settings, documents, memory, facts, summary, and the
     *                                      session's `tag`
     * @param  string  $scope  the mode's transcript scope: `recent` or `full`
     */
    public function build(array $call, Transcript $transcript, Origin $origin, string $scope): Prompt
    {
        $brief = is_array($call['brief'] ?? null) ? $call['brief'] : [];
        $settings = is_array($call['settings'] ?? null) ? $call['settings'] : [];
        $meeting = in_array($brief['meeting_type'] ?? null, PromptPack::MEETING_TYPES, true) ? (string) $brief['meeting_type'] : 'general';
        $tag = trim((string) ($call['tag'] ?? ''));
        $tag = $tag === '' ? self::DEFAULT_TAG : $tag;
        $piece = array_map(fn (string $p): string => str_replace(PromptPack::SID, $tag, $p), $this->pieces($meeting));
        // A block's closing tag (the start of the next piece) goes with the block's own segment, except the
        // transcript's, which goes with the facts so a cached transcript block stays the same as the call goes on.
        $open = fn (int $i): string => self::splitClose($piece[$i])[1];
        $close = fn (int $i): string => self::splitClose($piece[$i])[0];
        $block = fn (int $i, string $value, string $closing): string => $open($i).self::orNone($value).$closing;
        // With a preparation, the quick answers read it instead of the documents; Go deeper reads both (the relay's
        // Reader::Fast and Reader::Deep).
        $prep = self::prep($call['prep'] ?? null);
        $documents = self::documents((array) ($call['documents'] ?? []));
        if ($prep !== '' && trim($documents) !== '' && $origin->kind !== 'deeper') {
            $documents = self::DOCUMENTS_IN_PREP;
        }
        $facts = array_map(fn (mixed $f): string => '- '.trim((string) $f), array_filter(array_map('strval', (array) ($call['facts'] ?? [])), fn (string $f): bool => trim($f) !== ''));
        $segments = [
            self::segment('rules', 'system', $piece[0].$this->pack->systemRules(), true),
            self::segment('brief', 'system', $block(1, self::brief($brief), $close(2))),
            self::segment('prep', 'system', $block(2, $prep, $close(3))),
            self::segment('documents', 'system', $block(3, $documents, $close(4))),
            self::segment('memory', 'system', $block(4, (string) ($call['memory'] ?? ''), $close(5)), true),
        ];
        $blocks = [];
        if ($scope === 'full') {
            $blocks = $transcript->blocks();
            if ($transcript->dropped() > 0 && $blocks !== []) {
                $blocks[0]['text'] = self::EARLIER_DROPPED."\n\n".$blocks[0]['text'];
            }
        }
        if ($blocks === []) {
            $value = $transcript->hasOlder() && $scope === 'recent' ? self::OLDER_LEFT_OUT : self::NONE;
            $segments[] = self::segment('transcript', 'user', $open(5).$value);
        } else {
            // Only the last closed block is a cache point (the earlier ones are inside its prefix).
            $lastClosed = null;
            foreach ($blocks as $i => $b) {
                if ($b['closed']) {
                    $lastClosed = $i;
                }
            }
            foreach ($blocks as $i => $b) {
                $text = $i === 0 ? $open(5).$b['text'] : "\n\n".$b['text'];
                $segments[] = self::segment('transcript', 'user', $text, $i === $lastClosed);
            }
        }
        $segments[] = self::segment('facts', 'user', $close(6).$block(6, implode("\n", $facts), $close(7)));
        $segments[] = self::segment('summary', 'user', $block(7, (string) ($call['summary'] ?? ''), $close(8)));
        $skip = $origin->kind === Origin::ANSWER ? $origin->turnId : null;
        $latest = array_map(Transcript::line(...), array_values(array_filter($transcript->latest(), fn (array $t): bool => $t['id'] !== $skip)));
        $segments[] = self::segment('last_turns', 'user', $block(8, implode("\n", $latest), $close(9)));
        $hint = in_array($settings['hint_level'] ?? null, $this->pack->hintLevels(), true) ? (string) $settings['hint_level'] : $this->pack->defaultHintLevel($meeting);
        $language = in_array($settings['language_help'] ?? null, $this->pack->languageHelp(), true) ? (string) $settings['language_help'] : 'off';
        $answer = self::ANSWER_LANGUAGES[(string) ($settings['answer_language'] ?? '')] ?? 'English';
        $previous = $origin->isRewrite() ? (string) $origin->previous : '';
        $segments[] = self::segment('question', 'user', $block(9, $origin->question, $close(10)).$block(10, $previous, $close(11)));
        $segments[] = self::segment('now', 'user', $open(11).self::now($origin, $meeting, $hint, $language, $answer).$piece[12]);

        return new Prompt($segments, PlainText::applies($origin->kind, $hint), $answer);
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

    /**
     * A piece's leading closing tag (`\n</brief id="…">`), and the rest.
     *
     * @return array{0: string, 1: string}
     */
    private static function splitClose(string $piece): array
    {
        $start = strlen($piece) - strlen(ltrim($piece, "\n"));
        if (! str_starts_with(substr($piece, $start), '</')) {
            return ['', $piece];
        }
        $newline = strpos($piece, "\n", $start);
        $end = $newline === false ? strlen($piece) : $newline;

        return [substr($piece, 0, $end), substr($piece, $end)];
    }

    private static function orNone(string $value): string
    {
        $value = trim($value);

        return $value === '' ? self::NONE : $value;
    }

    /** The now block: the settings, the question-type hint for a new natural answer, and the task (the relay's `now`). */
    private static function now(Origin $origin, string $meeting, string $hint, string $language, string $answer): string
    {
        $natural = $hint === 'natural';
        $lines = ["Style: {$hint}. Answer language: {$answer}. Language help: {$language}."];
        $words = match (true) {
            $origin->kind === Origin::ANSWER => $origin->question,
            $origin->kind === Origin::HELP_NOW && trim($origin->question) !== '' => $origin->question,
            default => null,
        };
        $type = $words === null ? null : self::questionType($words);
        if ($natural && $type !== null) {
            $lines[] = self::HINTS[$type].' Use this as a hint and follow the question.';
        }
        $task = match (true) {
            $origin->kind === Origin::ANSWER => $natural ? self::ANSWER : str_replace('{style}', $hint, self::ANSWER_STYLE),
            $origin->kind === Origin::HELP_NOW && trim($origin->question) !== '' => self::HELP_NOW,
            $origin->kind === Origin::HELP_NOW => match ($meeting) {
                'existing_client', 'boss' => self::OPENING_UPDATE,
                'interview' => self::OPENING_INTERVIEW,
                default => self::OPENING,
            },
            default => self::rewriteTask($origin, $hint, $answer),
        };
        $lines[] = "Task: {$task}";

        return implode("\n", $lines);
    }

    /** A rewrite's task line (the relay's `rewrite_task`). */
    private static function rewriteTask(Origin $origin, string $hint, string $answer): string
    {
        $natural = $hint === 'natural';
        $line = match ($origin->kind) {
            'regenerate' => $natural ? self::REGENERATE : self::REGENERATE_STYLE,
            'shorter' => $natural ? self::SHORTER : self::SHORTER_STYLE,
            'formal' => $natural ? self::FORMAL : self::FORMAL_STYLE,
            'detailed' => $natural ? self::DETAILED : self::DETAILED_STYLE,
            'deeper' => self::DEEPER,
            'simpler' => self::SIMPLER,
            'humanize' => self::HUMANIZE,
            default => null,
        };
        if ($line === null) {
            [$prefix, $script, $name] = match ((string) $origin->language) {
                'roman_urdu' => ['Roman Urdu:', 'English letters', 'Urdu'],
                'arabic' => ['Arabic:', 'Arabic script', 'Arabic'],
                default => ['Urdu:', 'Urdu script', 'Urdu'],
            };

            return str_replace(['{prefix}', '{script}', '{language}'], [$prefix, $script, $name], self::TRANSLATE);
        }
        $simple = $answer === 'English' ? 'Simple English' : 'simple, everyday words';

        return str_replace(['{style}', '{simple}'], [$hint, $simple], $line);
    }

    /** The likely type of Them's words (the relay's `text::question_type`, the same word lists and order). */
    private static function questionType(string $text): ?string
    {
        $normalized = Text::normalize($text);
        $line = ' '.str_replace(' ?', '', $normalized).' ';
        $has = fn (array $phrases): bool => array_filter($phrases, fn (string $p): bool => str_contains($line, ' '.Text::normalize($p).' ')) !== [];
        $starts = fn (array $phrases): bool => array_filter($phrases, fn (string $p): bool => str_starts_with($line, ' '.Text::normalize($p).' ')) !== [];
        $count = count(Text::words($normalized));
        if ($has(['tell me about yourself', 'introduce yourself', 'walk me through your background', 'apne baare mein', 'apna taaruf', 'اپنے بارے میں'])) {
            return 'intro';
        }
        if ($has(['tell me about a time', 'give me an example', 'describe a situation', 'a time when', 'have you ever had to'])) {
            return 'story';
        }
        if ($has(['how are you', 'can you hear me', 'good morning', 'good afternoon', 'assalam o alaikum', 'assalamu alaikum', 'السلام علیکم'])) {
            return 'greeting';
        }
        if ($has(['update', 'status', 'where are we', 'what did you get done', 'progress'])) {
            return 'update';
        }
        if ($has(['when can you', 'notice period', 'salary', 'how many years', 'kab'])) {
            return 'fact';
        }
        if ($has(["what's the difference", 'what is the difference', 'difference between', 'explain', 'what do you mean by', 'kya hota hai', 'samjhao', 'کیا ہوتا ہے'])
            || $starts(['what is', "what's", 'what are']) && ! $has(['your', 'you']) && $count <= 10) {
            return 'concept';
        }
        if ($has(['how would you', 'how do you', 'design', 'approach', 'kaise karenge', 'کیسے کریں گے'])) {
            return 'design';
        }
        if ($count <= 12 && $starts(['what is your', "what's your", 'do you', 'does', 'did you', 'are you', 'is it', 'is there', 'have you', 'has', 'can you', 'could you', 'will you', 'would you'])) {
            return 'fact';
        }

        return null;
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
            'Meeting' => trim((string) ($brief['title'] ?? '')), 'With' => $with, "Me's name" => trim((string) ($brief['me_name'] ?? '')),
            'Goals' => trim((string) ($brief['goals'] ?? '')), 'What the client expects' => trim((string) ($brief['client_expects'] ?? '')),
            "What I've done" => trim((string) ($brief['done'] ?? '')), "What's not done yet" => trim((string) ($brief['not_done'] ?? '')),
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
            $title = $title === '' ? (string) ($document['id'] ?? '') : $title;
            // The title is the app's text: no quote or angle bracket can end the tag early.
            $title = str_replace(['"', '<', '>'], "'", $title);
            $kind = in_array($document['kind'] ?? null, self::DOCUMENT_KINDS, true) ? (string) $document['kind'] : 'other';
            // The text is the app's too: its own document tags can't open or close one.
            $text = str_replace(['</document', '<document'], ['&lt;/document', '&lt;document'], $text);
            $parts[] = "<document kind=\"{$kind}\" title=\"{$title}\">\n{$text}\n</document>";
        }

        return implode("\n", $parts);
    }

    /** The document kinds (since contract 1.9.0-u); anything else is `other`. */
    private const DOCUMENT_KINDS = ['job_description', 'cv', 'client_requirements', 'work_status', 'other'];
}
