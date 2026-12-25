{{--
    A project's Settings in the redesigned Projects (projects_v2, PROJECTS_REDESIGN.md 3; the apps' ProjectSettings.tsx):
    its name, keeping its recordings forever and its filing rules (moved here from Recordings and Rules), the rest of its
    settings (language, keeping, corrections) on its settings page, then Archive and Delete. Its icon, colour and
    description come with the server's project looks.
--}}
@php
    $archived = $client->archived_at !== null;
@endphp
<div class="v2-ps" data-project-settings>
    <section class="v2-po-card" aria-labelledby="ps-project">
        <h3 id="ps-project" class="v2-po-title">{{ __('Project') }}</h3>
        <div class="v2-ps-row">
            <div class="v2-ps-text">
                <span class="v2-ps-label">{{ __('Name') }}</span>
                <span class="v2-ps-value" dir="auto"><bdi>{{ $client->name }}</bdi></span>
            </div>
            @unless ($readOnly)
                <button type="button" class="v2-ps-btn" wire:click="mountAction('renameProject')" data-settings-rename>{{ __('Rename') }}</button>
            @endunless
        </div>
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
    </section>

    <section class="v2-ps-rules" aria-labelledby="ps-rules" data-settings-rules>
        <h3 id="ps-rules" class="v2-po-title">{{ __('Filing rules') }}</h3>
        <p class="v2-po-muted">{{ __('Calls that match a rule go into this project by themselves.') }}</p>
        @include('filament.clients.tab-rules')
    </section>

    @unless ($readOnly)
        <section class="v2-po-card" aria-labelledby="ps-end">
            <h3 id="ps-end" class="v2-po-title">{{ $archived ? __('Unarchive') : __('Archive') }}</h3>
            <div class="v2-ps-row">
                <span class="v2-po-muted">{{ $archived ? __('It goes back to Projects with its folders.') : __('It leaves Projects with its folders, and nothing in it changes. Its recordings stay in the Library.') }}</span>
                <button type="button" class="v2-ps-btn" wire:click="mountAction('archiveProject')" data-settings-archive>{{ $archived ? __('Unarchive') : __('Archive') }}</button>
            </div>
            <div class="v2-ps-row">
                <span class="v2-po-muted">{{ __('Its files, brief, notes, memory and filing rules are deleted with it.') }}</span>
                <button type="button" class="v2-ps-btn v2-ps-btn--danger" wire:click="mountAction('deleteProject')" data-settings-delete>{{ __('Delete project…') }}</button>
            </div>
        </section>
    @endunless
</div>
