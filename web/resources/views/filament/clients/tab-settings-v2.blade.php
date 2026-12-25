{{--
    A project's Settings in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 3; the apps' ProjectSettings.tsx):
    its look, name and line in one form with one Save (an empty name says so under it), keeping its recordings forever
    and its filing rules (moved here from Recordings and Rules), the rest of its settings (language, keeping,
    corrections) on its settings page, then Archive and Delete. Its colour is one of the 6 the apps draw; the icons
    come later, with the shared icon list.
--}}
@php
    $archived = $client->archived_at !== null;
@endphp
<div class="v2-ps" data-project-settings>
    @if ($readOnly || $archived)
        <section class="v2-po-card" aria-labelledby="ps-project">
            <h3 id="ps-project" class="v2-po-title">{{ __('Project') }}</h3>
            <div class="v2-ps-row">
                <x-el.v2.project-icon :project="$client" size="lg" />
                <div class="v2-ps-text">
                    <span class="v2-ps-value" dir="auto">{{ $client->name }}</span>
                    @if (filled($client->description))
                        <span class="v2-po-muted" dir="auto">{{ $client->description }}</span>
                    @endif
                </div>
            </div>
        </section>
    @else
        <form class="v2-po-card v2-ps-form" wire:submit="saveSettings" aria-labelledby="ps-project" novalidate data-settings-form>
            <h3 id="ps-project" class="v2-po-title">{{ __('Project') }}</h3>
            <x-el.v2.project-look :name="$client->name" model="settingsColour" :value="$this->settingsColour" :avatar="$client->avatar"
                icon-model="settingsIcon" :icon-value="$this->settingsIcon" />
            <div class="v2-ps-field">
                <label class="v2-ps-label" for="ps-name">{{ __('Name') }}</label>
                <input id="ps-name" type="text" class="el-field-input" wire:model="settingsName" maxlength="120" dir="auto" autocomplete="off"
                    @error('settingsName') aria-invalid="true" aria-describedby="ps-name-error" @enderror data-settings-name>
                @error('settingsName')
                    <span id="ps-name-error" class="v2-ps-error" role="alert">{{ $message }}</span>
                @enderror
            </div>
            <div class="v2-ps-field">
                <label class="v2-ps-label" for="ps-description">{{ __('What is this project?') }}</label>
                <input id="ps-description" type="text" class="el-field-input" wire:model="settingsDescription" maxlength="{{ \App\Services\Projects\ProjectLooks::DESCRIPTION_MAX }}"
                    dir="auto" autocomplete="off" aria-describedby="ps-description-help" data-settings-description>
                @error('settingsDescription')
                    <span class="v2-ps-error" role="alert">{{ $message }}</span>
                @else
                    <span id="ps-description-help" class="v2-po-muted">{{ __('One line, if you like.') }}</span>
                @enderror
            </div>
            <div class="v2-ps-actions">
                <button type="submit" class="v2-ps-btn v2-ps-btn--primary" wire:loading.attr="aria-busy" wire:target="saveSettings" data-settings-save>{{ __('Save') }}</button>
            </div>
        </form>
    @endif

    <div class="v2-po-card">
        <div class="v2-ps-row">
            <div class="v2-ps-text">
                <span class="v2-ps-label" id="ps-forever">{{ __("Keep this project's recordings forever") }}</span>
                <span class="v2-po-muted">{{ __('They are never deleted automatically, whatever Keep recordings for says.') }}</span>
            </div>
            <button type="button" class="el-switch" role="switch" aria-checked="{{ $client->keep_forever ? 'true' : 'false' }}" aria-labelledby="ps-forever"
                wire:click="toggleKeepForever" @disabled($readOnly) data-settings-forever></button>
        </div>
        @if ($editUrl !== null)
            <div class="v2-ps-row">
                <div class="v2-ps-text">
                    <span class="v2-ps-label">{{ __('More settings') }}</span>
                    <span class="v2-po-muted">{{ __('Language, how long its recordings are kept, screen moments, notes and corrections.') }}</span>
                </div>
                <a class="v2-ps-btn" href="{{ $editUrl }}" data-settings-more>{{ __('Open') }}</a>
            </div>
        @endif
    </div>

    <section class="v2-ps-rules" aria-labelledby="ps-rules" data-settings-rules>
        <h3 id="ps-rules" class="v2-po-title">{{ __('Filing rules') }}</h3>
        <p class="v2-po-muted">{{ __('Calls that match a rule go into this project by themselves.') }}</p>
        @include('filament.clients.tab-rules-v2')
    </section>

    @unless ($readOnly)
        <section class="v2-po-card" aria-labelledby="ps-end">
            <h3 id="ps-end" class="v2-po-title">{{ $archived ? __('Unarchive') : __('Archive') }}</h3>
            <div class="v2-ps-row">
                <span class="v2-po-muted">{{ $archived ? __('It goes back to Projects with its folders.') : __('It leaves Projects with its folders, and nothing in it changes. Its recordings stay in the Library.') }}</span>
                <button type="button" class="v2-ps-btn" wire:click="mountAction('archiveProject')" data-settings-archive>{{ $archived ? __('Unarchive') : __('Archive') }}</button>
            </div>
            <div class="v2-ps-row">
                <span class="v2-po-muted">{{ __('Its files, brief, notes, memory and filing rules are deleted with it.').\App\Filament\Support\SharingActions::sentStays($client) }}</span>
                <button type="button" class="v2-ps-btn v2-ps-btn--danger" wire:click="mountAction('deleteProject')" data-settings-delete>{{ __('Delete project…') }}</button>
            </div>
        </section>
    @endunless
</div>
