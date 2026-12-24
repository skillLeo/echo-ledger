{{--
    A project's mark in the redesigned Projects (projects_v2): a rounded square in its colour with its initials, as the
    apps draw it (App\Filament\Support\ProjectLooks). Decorative: the project's name is always beside it. Of the eight
    project colours the console draws six; the other two come as their nearest (ProjectLooks::drawn), as in the apps.
--}}
@props(['project' => null, 'looks' => null, 'size' => 'sm'])
{{-- The project itself, or its looks worked out already (App\Filament\Support\ProjectsPanelV2's rows). --}}
@php($looks ??= \App\Filament\Support\ProjectLooks::of($project))
<span {{ $attributes->class(['v2-project-icon', 'v2-project-icon--'.$size, 'v2-project-icon--'.$looks['drawn']]) }} aria-hidden="true" data-project-color="{{ $looks['color'] }}"><span class="v2-project-icon-letters" dir="auto">{{ $looks['initials'] }}</span></span>
