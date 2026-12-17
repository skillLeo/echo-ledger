<?php

declare(strict_types=1);

namespace App\Livewire;

use App\Exceptions\ApiError;
use App\Filament\Support\Notice;
use App\Models\User;
use App\Services\Feedback\AppFeedbacks;
use Illuminate\Contracts\View\View;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * The console's Send feedback window (PR-H09), opened from the account menu: the kind as three chips (Idea, Problem,
 * Other), the words and Send. The same rules, count and row as the apps' POST /api/v1/feedback, from `web`. It sits once
 * at the end of the page; the menu opens it with Filament's open-modal event.
 */
class SendFeedback extends Component
{
    /** The window's id, for the menu's open-modal and the close after Send. */
    public const MODAL = 'el-send-feedback';

    public string $kind = 'other';

    public string $message = '';

    public function send(AppFeedbacks $feedback): void
    {
        $user = auth()->user();
        abort_unless($user instanceof User, 403);
        $this->message = AppFeedbacks::trim($this->message);
        $data = $this->validate(
            ['message' => AppFeedbacks::rules()['message'], 'kind' => ['required', ...array_slice(AppFeedbacks::rules()['kind'], 1)]],
            ['message.required' => __('Write a few words first.'), 'message.max' => __('Keep it under :max characters.'), 'kind.*' => __('Pick Idea, Problem or Other.')],
        );
        try {
            $feedback->record($user, null, ['message' => (string) $data['message'], 'kind' => (string) $data['kind']]);
        } catch (ApiError $error) {
            if ($error->getStatusCode() !== 429) {
                throw $error;
            }
            $wait = (int) ($error->getHeaders()['Retry-After'] ?? 60);
            throw ValidationException::withMessages(['message' => __('Too much feedback for now. Try again in :minutes minutes.', ['minutes' => AppFeedbacks::minutes($wait)])]);
        }
        $this->reset('kind', 'message');
        $this->dispatch('close-modal', id: self::MODAL);
        Notice::make()->title(__('Thanks. We read every message.'))->success()->send();
    }

    public function render(): View
    {
        return view('livewire.send-feedback', ['kinds' => ['idea' => __('Idea'), 'problem' => __('Problem'), 'other' => __('Other')]]);
    }
}
