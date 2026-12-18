{{--
    Send feedback (PR-H09), opened from the account menu: what it is about as three chips (Idea, Problem, Other; one
    radio group the arrows move through), the words (up to 2000 characters, with the count near the end), and Send.
    Thanks comes as a toast and the window closes; too many in an hour says when to try again, under the words.
--}}
<div data-send-feedback>
    <x-filament::modal :id="\App\Livewire\SendFeedback::MODAL" width="md" :heading="__('Send feedback')"
        :description="__('An idea, a problem, anything. We read every message.')">
        <form wire:submit="send" class="el-feedback-form" id="el-send-feedback-form"
            x-data="{ kind: $wire.entangle('kind'), length: 0 }">
            <span class="el-segmented el-feedback-kinds" role="radiogroup" aria-label="{{ __('Kind') }}" data-radio-keys>
                @foreach ($kinds as $value => $label)
                    <button type="button" role="radio" x-bind:aria-checked="kind === '{{ $value }}' ? 'true' : 'false'"
                        x-bind:tabindex="kind === '{{ $value }}' ? 0 : -1" x-on:click="kind = '{{ $value }}'">{{ $label }}</button>
                @endforeach
            </span>
            <label class="el-feedback-label" for="el-feedback-message">{{ __('Your message') }}</label>
            <textarea id="el-feedback-message" class="el-feedback-text" wire:model="message" rows="5" maxlength="2000" dir="auto"
                x-on:input="length = $event.target.value.length" aria-describedby="el-feedback-count"
                @error('message') aria-invalid="true" aria-errormessage="el-feedback-error" @enderror></textarea>
            <span class="el-feedback-foot">
                @error('message')<span class="el-feedback-error" id="el-feedback-error" role="alert">{{ $message }}</span>@enderror
                @error('kind')<span class="el-feedback-error" role="alert">{{ $message }}</span>@enderror
                <span class="el-feedback-count" id="el-feedback-count" data-words="{{ __(':count of :max characters', ['count' => ':count', 'max' => '2,000']) }}" x-show="length > 1800" x-cloak x-text="$el.dataset.words.replace(':count', length.toLocaleString('en'))"></span>
            </span>
        </form>
        <x-slot name="footerActions">
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: '{{ \App\Livewire\SendFeedback::MODAL }}' })">{{ __('Cancel') }}</x-filament::button>
            <x-filament::button type="submit" form="el-send-feedback-form" wire:loading.attr="disabled" wire:target="send">{{ __('Send') }}</x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
