{{-- projects_v2: the Projects panel's head tools, Find a project and New project (the latter only for someone who can
     add one; it opens the New project dialog, App\Filament\Support\NewProjectV2). Included with @includeWhen at the start of its line, so with the flag off the frame stays as it was, byte for byte. --}}
<button type="button" class="v2-icon-btn v2-panel-tool" x-on:click="$dispatch('el-projects-find')" aria-label="{{ __('Find a project') }}" title="{{ __('Find a project') }}" data-projects-find>
    <x-el.v2.icon name="search" />
</button>
@if ($newProject)
    {{-- The top bar's + › New project (el-new-project) opens the same dialog: every panel is drawn on every page. --}}
    <button type="button" class="v2-icon-btn v2-panel-tool" wire:click="mountAction('newProject')" x-on:el-new-project.window="$wire.mountAction('newProject')" aria-label="{{ __('New project') }}" title="{{ __('New project') }}" data-new-project>
        <x-el.v2.icon name="plus" />
    </button>
@endif
