{{--
    The label windows (App\Livewire\Labels\LabelWindows, labels_v2): the editor (the chip as it will look, the name, the
    13 colours as one radio group the arrows move through, and a custom colour by its code or the browser's picker),
    then Delete's question. Every word is the console's; the label's name is the person's own, isolated in either
    direction.
--}}
<div data-label-windows>
    <x-filament::modal :id="\App\Livewire\Labels\LabelWindows::EDITOR" width="md" :heading="$editing === null ? __('New label') : __('Edit label')">
        <form wire:submit="save" class="v2-label-editor" id="el-label-editor-form" novalidate
            x-data="{ name: $wire.entangle('name') }">
            @if ($refused !== null)
                <p class="v2-label-editor__refused" role="alert">{{ $refused }}</p>
            @endif
            <div class="v2-label-editor__preview" role="group" aria-label="{{ __('Preview') }}" data-label-preview>
                <span @class(['v2-lbl', 'v2-lbl-chip', $look['class']]) @if ($look['style'] !== null) style="{{ $look['style'] }}" @endif>
                    <span class="v2-lbl-dot" aria-hidden="true"></span>
                    <bdi x-text="name.trim() || @js(__('Label name'))">{{ trim($name) !== '' ? trim($name) : __('Label name') }}</bdi>
                </span>
            </div>

            <div class="v2-label-editor__field">
                <label class="v2-label-editor__label" for="el-label-name">{{ __('Name') }}</label>
                <x-filament::input.wrapper :valid="! $errors->has('name')">
                    <x-filament::input id="el-label-name" type="text" x-model="name" maxlength="{{ $maxName }}" autocomplete="off" spellcheck="false" dir="auto" autofocus
                        :aria-invalid="$errors->has('name') ? 'true' : null" :aria-errormessage="$errors->has('name') ? 'el-label-name-error' : null" data-label-name />
                </x-filament::input.wrapper>
                @error('name')<p class="v2-label-editor__error" id="el-label-name-error" role="alert">{{ $message }}</p>@enderror
            </div>

            <fieldset class="v2-label-editor__field">
                <legend class="v2-label-editor__label">{{ __('Colour') }}</legend>
                <div class="v2-swatches" data-label-colours>
                    @foreach ($order as $value)
                        <label class="v2-swatch" title="{{ $words[$value] }}">
                            <input type="radio" name="el-label-colour" value="{{ $value }}" wire:model.live="preset" aria-label="{{ $words[$value] }}">
                            <span @class(['v2-lbl', 'v2-lbl-dot', 'v2-lbl--'.$value]) aria-hidden="true"></span>
                        </label>
                    @endforeach
                    <label class="v2-swatch v2-swatch--custom" title="{{ __('Custom colour') }}">
                        <input type="radio" name="el-label-colour" value="custom" wire:model.live="preset" aria-label="{{ __('Custom colour') }}" data-label-custom>
                        @if ($custom !== null)
                            <span class="v2-lbl-dot" aria-hidden="true" style="background-color: {{ $custom }}; border-color: transparent"></span>
                        @else
                            <span class="v2-lbl-dot" aria-hidden="true"><x-el.v2.icon name="palette" /></span>
                        @endif
                    </label>
                </div>
            </fieldset>

            @if ($preset === 'custom')
                <div class="v2-label-editor__field v2-label-editor__custom">
                    <label class="v2-label-editor__label" for="el-label-code">{{ __('Colour code') }}</label>
                    <div class="v2-label-editor__code">
                        <x-filament::input.wrapper :valid="! $errors->has('code')">
                            <x-filament::input id="el-label-code" type="text" wire:model.live.debounce.250ms="code" maxlength="7" dir="ltr" autocomplete="off" spellcheck="false"
                                aria-describedby="el-label-code-hint" :aria-invalid="$errors->has('code') ? 'true' : null" data-label-code />
                        </x-filament::input.wrapper>
                        <input type="color" class="v2-label-editor__well" aria-label="{{ __('Pick a colour') }}" value="{{ $custom ?? '#e15f56' }}"
                            x-on:change="$wire.set('code', $event.target.value.toUpperCase())">
                    </div>
                    @error('code')<p class="v2-label-editor__error" role="alert">{{ $message }}</p>@enderror
                    <p class="v2-label-editor__hint" id="el-label-code-hint">{{ __('Shown with shades that read well in light and dark.') }}</p>
                </div>
            @endif
        </form>
        <x-slot name="footerActions">
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: '{{ \App\Livewire\Labels\LabelWindows::EDITOR }}' })">{{ __('Cancel') }}</x-filament::button>
            <x-filament::button type="submit" form="el-label-editor-form" wire:loading.attr="disabled" wire:target="save" data-label-save>{{ $editing === null ? __('Create') : __('Save') }}</x-filament::button>
        </x-slot>
    </x-filament::modal>

    <x-filament::modal :id="\App\Livewire\Labels\LabelWindows::DELETE" width="md" icon="heroicon-o-trash" icon-color="danger"
        :heading="$deleteTitle" :description="$deleteBody">
        <x-slot name="footerActions">
            <x-filament::button color="gray" x-on:click="$dispatch('close-modal', { id: '{{ \App\Livewire\Labels\LabelWindows::DELETE }}' })">{{ __('Cancel') }}</x-filament::button>
            <x-filament::button color="danger" wire:click="delete" wire:loading.attr="disabled" wire:target="delete" data-label-delete-confirm>{{ __('Delete') }}</x-filament::button>
        </x-slot>
    </x-filament::modal>
</div>
