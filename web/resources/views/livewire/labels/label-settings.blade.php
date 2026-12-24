{{--
    Settings › Labels (App\Livewire\Labels\LabelSettings, labels_v2): with no label yet, what labels are for and the two
    ways to start (Add suggested labels, New label); else Your labels, each with its colour, name, how many recordings
    it is on, Edit and Delete, then New label and Restore default labels, and what that adds.
--}}
<div class="v2-label-settings" data-label-settings>
    @if ($labels === [])
        <x-el.section :title="__('Labels')" data-labels-section="empty">
            <div class="v2-label-settings__empty">
                <p class="v2-label-settings__empty-text">{{ __('Labels help you sort recordings.') }}</p>
                @unless ($readOnly)
                    <div class="v2-label-settings__actions">
                        <x-filament::button wire:click="addSuggested" wire:loading.attr="disabled" wire:target="addSuggested" data-labels-suggest>{{ __('Add suggested labels') }}</x-filament::button>
                        <x-filament::button color="gray" icon="heroicon-o-plus" x-on:click="Livewire.dispatch('el-label-new')" data-labels-new>{{ __('New label') }}</x-filament::button>
                    </div>
                @endunless
            </div>
        </x-el.section>
    @else
        <x-el.section :title="__('Your labels')" :footer="__('Drag labels in the sidebar to change their order.')" data-labels-section="list">
            @foreach ($labels as $label)
                <div class="el-set-row v2-label-settings__row" data-label-row="{{ $label['key'] }}">
                    <span @class(['v2-lbl', 'v2-lbl-dot', $label['look']['class']]) aria-hidden="true" @if ($label['look']['style'] !== null) style="{{ $label['look']['style'] }}" @endif></span>
                    <span class="el-set-text">
                        <span class="el-set-title" dir="auto"><bdi>{{ $label['name'] }}</bdi></span>
                        <span class="el-set-sub">{{ trans_choice(':count recording|:count recordings', $label['count'], ['count' => \Illuminate\Support\Number::format($label['count'])]) }}</span>
                    </span>
                    @unless ($readOnly)
                        <span class="el-set-trailing">
                            <x-filament::button size="sm" color="gray" x-on:click="Livewire.dispatch('el-label-edit', { key: {{ \Illuminate\Support\Js::from($label['key']) }} })"
                                :aria-label="__('Edit :name', ['name' => $label['name']])" data-label-edit>{{ __('Edit') }}</x-filament::button>
                            <x-filament::icon-button icon="heroicon-o-trash" color="gray" :label="__('Delete :name', ['name' => $label['name']])"
                                x-on:click="Livewire.dispatch('el-label-delete', { key: {{ \Illuminate\Support\Js::from($label['key']) }} })" data-label-remove />
                        </span>
                    @endunless
                </div>
            @endforeach
        </x-el.section>
        @unless ($readOnly)
            <div class="v2-label-settings__actions">
                <x-filament::button color="gray" icon="heroicon-o-plus" x-on:click="Livewire.dispatch('el-label-new')" data-labels-new>{{ __('New label') }}</x-filament::button>
                <x-filament::button color="gray" wire:click="addSuggested" wire:loading.attr="disabled" wire:target="addSuggested" data-labels-restore>{{ __('Restore default labels') }}</x-filament::button>
            </div>
        @endunless
    @endif
    <p class="v2-label-settings__note">{{ __("Restore default labels adds Urgent, Pending, In progress, Follow up and Done where you don't have them. Nothing you have changes.") }}</p>
</div>
