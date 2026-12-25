{{-- App\Filament\Support\ProjectLookField: the project's mark, its colour and, with an icon field, its icon (x-el.v2.project-look) in a form. --}}
<x-dynamic-component :component="$getFieldWrapperView()" :field="$field">
    <x-el.v2.project-look :name="$getProjectName()" :model="$getStatePath()" :value="$getState()" :icon-model="$getIconStatePath()" :icon-value="$getIconState()" />
</x-dynamic-component>
