{{--
    A project's mark in the redesigned Projects (projects_v2): a rounded square in its colour with its icon (one of the 30
    of the shared list, App\Support\IconDrawings) or, with none, its initials, as the apps draw it
    (App\Filament\Support\ProjectLooks). Decorative: the project's name is always beside it. The colours the console has
    no look of its own for come as their nearest (ProjectLooks::DRAWN_AS), as in the apps.
--}}
@props(['project' => null, 'looks' => null, 'size' => 'sm'])
{{-- The project itself, or its looks worked out already (App\Filament\Support\ProjectsPanelV2's rows). --}}
@php($looks ??= \App\Filament\Support\ProjectLooks::of($project))
<span {{ $attributes->class(['v2-project-icon', 'v2-project-icon--'.$size, 'v2-project-icon--'.$looks['drawn']]) }} aria-hidden="true" data-project-color="{{ $looks['color'] }}">{!! (($looks['icon'] ?? null) !== null ? \App\Support\IconDrawings::svg($looks['icon']) : null) ?? '<span class="v2-project-icon-letters" dir="auto">'.e($looks['initials']).'</span>' !!}</span>
