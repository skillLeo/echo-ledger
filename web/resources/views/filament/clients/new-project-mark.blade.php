{{-- New project (projects_v2): the new project's mark as Projects will draw it, following the name as it is typed. --}}
<div class="v2-np-mark" aria-hidden="true" data-new-project-mark>
    <x-el.v2.project-icon :looks="\App\Filament\Support\ProjectLooks::of(new \App\Models\Client(['name' => $name]))" size="lg" />
    <span class="v2-np-mark-name" dir="auto"><bdi>{{ $name }}</bdi></span>
</div>
