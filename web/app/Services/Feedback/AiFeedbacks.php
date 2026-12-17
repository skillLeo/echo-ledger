<?php

declare(strict_types=1);

namespace App\Services\Feedback;

use App\Models\AiFeedback;
use App\Models\User;
use Illuminate\Validation\Rule;

/**
 * Thumbs up or down and "Report this answer" on AI answers (PR-H08): the one set of rules for the apps' API and the
 * console's Ask page, and the one place a row is written. The person is always the signed-in one; nothing in the body
 * names anyone. Free text is trimmed and kept to its limit; the answer's text is kept only with a thumbs down or a
 * report (the Privacy Policy says so), never with a thumbs up alone.
 */
final class AiFeedbacks
{
    /** @return array<string, list<mixed>> */
    public static function rules(): array
    {
        return [
            'surface' => ['required', 'string', Rule::in(array_keys(AiFeedback::SURFACES))],
            // A row says something: a rating, a reason, or both.
            'rating' => ['nullable', 'string', Rule::in(AiFeedback::RATINGS), 'required_without:reason'],
            'reason' => ['nullable', 'string', Rule::in(array_keys(AiFeedback::REASONS))],
            'note' => ['nullable', 'string', 'max:'.AiFeedback::NOTE_MAX],
            'answer_excerpt' => ['nullable', 'string', 'max:'.AiFeedback::EXCERPT_MAX],
            'client' => ['required', 'string', Rule::in(array_keys(AiFeedback::CLIENTS))],
        ];
    }

    /** @param  array{surface: string, client: string, rating?: string|null, reason?: string|null, note?: string|null, answer_excerpt?: string|null}  $data */
    public function record(User $user, array $data): AiFeedback
    {
        return AiFeedback::query()->create([
            'user_id' => $user->id,
            'surface' => $data['surface'],
            'client' => $data['client'],
            'rating' => $data['rating'] ?? null,
            'reason' => $data['reason'] ?? null,
            'note' => self::text($data['note'] ?? null, AiFeedback::NOTE_MAX),
            // The Privacy Policy's promise: the answer's text is kept with a thumbs down or a report only.
            'answer_excerpt' => self::keepsAnswer($data['rating'] ?? null, $data['reason'] ?? null)
                ? self::text($data['answer_excerpt'] ?? null, AiFeedback::EXCERPT_MAX) : null,
        ]);
    }

    /**
     * Changes [$row]'s rating, reason, note or answer text (the console's Ask page, where one answer keeps one row).
     *
     * @param  array{rating?: string|null, reason?: string|null, note?: string|null, answer_excerpt?: string|null}  $data
     */
    public function change(AiFeedback $row, array $data): AiFeedback
    {
        foreach (['note' => AiFeedback::NOTE_MAX, 'answer_excerpt' => AiFeedback::EXCERPT_MAX] as $field => $max) {
            if (array_key_exists($field, $data)) {
                $data[$field] = self::text($data[$field], $max);
            }
        }
        $row->forceFill(array_intersect_key($data, array_flip(['rating', 'reason', 'note', 'answer_excerpt'])))->save();

        return $row;
    }

    /** Whether a row keeps the answer's text: with a thumbs down or a report, never with a thumbs up alone. */
    public static function keepsAnswer(?string $rating, ?string $reason): bool
    {
        return $reason !== null || $rating === 'down';
    }

    /** Spaces and new lines around a person's text, gone (Unicode spaces too); what the length limits count. */
    public static function trim(string $text): string
    {
        return (string) preg_replace('/^[\s\x{00A0}\x{200B}\x{FEFF}]+|[\s\x{00A0}\x{200B}\x{FEFF}]+$/u', '', $text);
    }

    private static function text(?string $text, int $max): ?string
    {
        $text = self::trim((string) $text);

        return $text === '' ? null : mb_substr($text, 0, $max);
    }
}
