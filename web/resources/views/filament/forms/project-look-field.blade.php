{{-- App\Filament\Support\ProjectLookField: the project's mark and its colour (x-el.v2.project-look) in a form. --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <x-el.v2.project-look :name="$getProjectName()" :model="$getStatePath()" :value="$getState()" />
</x-dynamic-component>
