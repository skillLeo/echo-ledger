<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Services\Feedback\AppFeedbacks;
use Illuminate\Foundation\Http\FormRequest;

/**
 * POST /api/v1/feedback's body (PR-H09): the words are trimmed before they are checked, so only spaces are no message,
 * and spaces around 2000 characters never refuse feedback the server would keep.
 */
final class AppFeedbackRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return AppFeedbacks::rules();
    }

    protected function prepareForValidation(): void
    {
        $this->merge(collect(['message', 'app_version'])
            ->filter(fn (string $field): bool => is_string($this->input($field)))
            ->mapWithKeys(fn (string $field): array => [$field => AppFeedbacks::trim((string) $this->input($field))])
            ->all());
    }
}
