<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Feedback\AiFeedbacks;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/ai-feedback's body (PR-H08): the note and the answer's text are trimmed before their length is
 * checked, so spaces or new lines around 500 (or 2000) characters never refuse a report the server would keep.
 */
final class AiFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return AiFeedbacks::rules();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect(['note', 'answer_excerpt'])
            ->filter(fn (string $field): bool => is_string($this->input($field)))
            ->mapWithKeys(fn (string $field): array => [$field => AiFeedbacks::trim((string) $this->input($field))])
            ->all());
    }
}
