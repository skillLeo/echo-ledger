{{-- Account & plan's page: the workspace's members and roles are a page of their own, opened from this one row. --}}
<x-el.section>
    <x-el.row setting="workspace" :title="__('Workspace')" :value="$value" :href="$url" chevron />
</x-el.section>
