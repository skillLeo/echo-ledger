<?php

declare(strict_types=1);

namespace App\Services\Assist\Http;

use App\Models\AssistSession;
use App\Models\AssistTurn;
use App\Support\HindiLetters;

/**
 * One app message of HTTP mode (the relay's client → relay messages, docs/API_ASSIST.md), answered on its event
 * stream. A message with nothing to say (a `me` turn, `context_update`) emits nothing and the stream just ends.
 */
class LiveHandler
{
    public const TYPES = ['context_update', 'turn_final', 'turn_partial', 'help_now', 'regenerate', 'shorter', 'formal', 'detailed', 'simpler', 'humanize', 'translate', 'deeper',
        'go_deeper', 'me_speaking', 'cancel', 'practice_next', 'practice_answered', 'practice_retry', 'practice_in_english', 'screen_help'];

    public function __construct(
        private readonly LiveContext $context,
        private readonly LiveState $state,
        private readonly ModeChoice $modes,
        private readonly SuggestionEngine $engine,
        private readonly PracticeEngine $practice,
        private readonly CallNotes $notes,
    ) {}

    /** @param  array<string, mixed>  $message */
    public function handle(AssistSession $session, array $message, EventStream $stream): void
    {
        match ($message['type'] ?? null) {
            'context_update' => $this->contextUpdate($session, $message, $stream),
            'turn_final' => $this->turnFinal($session, $message, $stream),
            'turn_partial' => $this->turnPartial($session, $message, $stream),
            'help_now' => $this->engine->helpNow($session, self::turnId($message), $stream),
            'regenerate', 'shorter', 'formal', 'detailed', 'simpler', 'humanize' => $this->engine->rewrite($session, (string) $message['type'], self::turnId($message, 'suggestion_id'), null, $stream),
            // Since 1.10.0 (the relay's V23-06): Go deeper for a turn (the card's answer when none), or the `deeper`
            // rewrite of a named suggestion; `me_speaking` says nothing back.
            'go_deeper' => $this->engine->goDeeper($session, self::turnId($message), null, $stream),
            'deeper' => $this->engine->goDeeper($session, null, self::turnId($message, 'suggestion_id'), $stream),
            'me_speaking' => $this->state->setSpeaking($session, ($message['on'] ?? false) === true),
            'translate' => $this->translate($session, $message, $stream),
            'practice_next' => $this->practice->next($session, $stream),
            // Since 1.9.0-t (pack 2.1): feedback on an answer, the same question again, an Urdu answer in English.
            'practice_answered' => $this->practice->answered($session, self::turnId($message, 'question_id'), false, $stream),
            'practice_in_english' => $this->practice->answered($session, self::turnId($message, 'question_id'), true, $stream),
            'practice_retry' => $this->practice->retry($session, $stream),
            // Screen help needs the relay (a picture over a stream); a code only, the apps hold the words.
            'screen_help' => $stream->error('screen_http_unavailable', ''),
            'cancel' => $this->engine->cancel($session, self::turnId($message, 'suggestion_id'), $stream),
            default => $stream->error('bad_message', 'That message is not supported.'),
        };
    }

    /** @param  array<string, mixed>  $message */
    private function contextUpdate(AssistSession $session, array $message, EventStream $stream): void
    {
        $error = $this->context->update($session, $message);
        if ($error === 'documents_too_large') {
            $stream->error('documents_too_large', 'Those documents are too large. Send the parts that matter.');
        } elseif ($error !== null) {
            $stream->error('bad_message', 'That update could not be read.');
        } else {
            $this->settings($session, $message, $stream);
            // The client opening (pack 2.1) comes with the first context that has one.
            $this->engine->opening($session, $stream);
        }
    }

    /** @param  array<string, mixed>  $message */
    private function settings(AssistSession $session, array $message, EventStream $stream): void
    {
        if (is_array($message['settings'] ?? null)) {
            $settings = $message['settings'];
            if (($settings['assist'] ?? null) === 'paused') {
                // No suggestion on the card while they are paused.
                $this->engine->cancel($session, null, $stream);
            }
            if (array_key_exists('mode', $settings)) {
                $this->modes->evaluate($session, $stream, 'settings');
            }
            if (array_key_exists('thinking', $settings) || array_key_exists('mode', $settings)) {
                // The level in use and each level's expected wait (the relay's `thinking`); from the next suggestion on.
                $stream->send('thinking', $this->engine->thinking($session));
            }
        }
    }

    /** @param  array<string, mixed>  $message */
    private function turnFinal(AssistSession $session, array $message, EventStream $stream): void
    {
        $turn = self::turn($message);
        if ($turn === null) {
            $stream->error('bad_message', 'That turn could not be read.');

            return;
        }
        $stored = AssistTurn::query()->firstOrCreate(
            ['assist_session_id' => $session->id, 'client_ref' => $turn['id']],
            ['channel' => $turn['channel'], 'start_ms' => $turn['start_ms'], 'end_ms' => $turn['end_ms'], 'text' => $turn['text'], 'language' => $turn['language'], 'is_question' => false],
        );
        if ($stored->wasRecentlyCreated && ! Text::isBackchannel($turn['text'])) {
            // The facts ledger and the running summary: in the background, on the queue.
            $this->notes->lineSeen($session);
        }
        if ($turn['channel'] === 'me') {
            $this->context->meSpoke($session, (int) floor(microtime(true) * 1000));

            return;
        }
        // A turn sent twice (the app's retry) is stored once and answered once. Whatever the other side says, a
        // question or not, ends the wait of a question held for budget.
        if ($stored->wasRecentlyCreated) {
            $this->engine->answer($session, $turn['id'], $turn['text'], $this->state->otherFinalSent($session), $stream);
        }
    }

    /** @param  array<string, mixed>  $message */
    private function translate(AssistSession $session, array $message, EventStream $stream): void
    {
        $language = $message['language'] ?? null;
        if (! is_string($language) || ! in_array($language, ['off', 'urdu', 'roman_urdu', 'arabic'], true)) {
            $stream->error('bad_message', 'That message could not be read.');

            return;
        }
        $this->engine->rewrite($session, 'translate', self::turnId($message, 'suggestion_id'), $language, $stream);
    }

    /**
     * An id field of a message (`turn_id`, `suggestion_id`), or null when absent.
     *
     * @param  array<string, mixed>  $message
     */
    private static function turnId(array $message, string $field = 'turn_id'): ?string
    {
        $id = $message[$field] ?? null;

        return is_string($id) && $id !== '' && mb_strlen($id) <= 64 ? $id : null;
    }

    /**
     * `turn_partial` is only for Me (it tells a held question or an upgrade that the moment has passed).
     *
     * @param  array<string, mixed>  $message
     */
    private function turnPartial(AssistSession $session, array $message, EventStream $stream): void
    {
        $turn = self::turn($message, false);
        if ($turn === null) {
            $stream->error('bad_message', 'That turn could not be read.');

            return;
        }
        if ($turn['channel'] === 'me' && trim($turn['text']) !== '') {
            $this->context->meSpoke($session, (int) floor(microtime(true) * 1000));
        }
    }

    /**
     * A turn message as the relay reads it: ids 1 to 64 characters, text up to 4,000, the `client` and `lang` aliases.
     *
     * @param  array<string, mixed>  $message
     * @return array{id: string, channel: string, text: string, language: string|null, start_ms: int, end_ms: int}|null
     */
    private static function turn(array $message, bool $needText = true): ?array
    {
        $id = $message['turn_id'] ?? null;
        $channel = $message['channel'] ?? null;
        $channel = $channel === 'client' ? 'other' : $channel;
        $text = $message['text'] ?? '';
        if (! is_string($id) || $id === '' || mb_strlen($id) > 64 || ! in_array($channel, ['me', 'other'], true) || ! is_string($text) || mb_strlen($text) > 4000) {
            return null;
        }
        // An engine that takes Urdu for Hindi writes Hindi letters: what is stored, answered and reported is in Urdu letters.
        // A line of a call has no list of its words: one that can mean two things says so itself, "[?word]".
        $text = trim(HindiLetters::inUrduMarked($text));
        if ($needText && $text === '') {
            return null;
        }
        $language = $message['language'] ?? $message['lang'] ?? null;
        $start = max(0, min(86400000, (int) ($message['start_ms'] ?? 0)));

        return ['id' => $id, 'channel' => $channel, 'text' => $text, 'language' => is_string($language) ? mb_substr($language, 0, 16) : null,
            'start_ms' => $start, 'end_ms' => max($start, min(86400000, (int) ($message['end_ms'] ?? $start)))];
    }
}
