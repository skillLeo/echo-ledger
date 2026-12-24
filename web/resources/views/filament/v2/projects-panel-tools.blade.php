{{-- projects_v2: the Projects panel's head tools, Find a project and New project (the latter only for someone who can
     add one). Included with @includeWhen at the start of its line, so with the flag off the frame stays as it was, byte for byte. --}}
<button type="button" class="v2-icon-btn v2-panel-tool" x-on:click="$dispatch('el-projects-find')" aria-label="{{ __('Find a project') }}" title="{{ __('Find a project') }}" data-projects-find>
    <x-el.v2.icon name="search" />
</button>
@if ($newProject !== null)
    <a href="{{ $newProject }}" class="v2-icon-btn v2-panel-tool" aria-label="{{ __('New project') }}" title="{{ __('New project') }}" data-new-project>
        <x-el.v2.icon name="plus" />
    </a>
@endif
