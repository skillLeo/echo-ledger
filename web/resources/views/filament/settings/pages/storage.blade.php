{{-- Settings › Storage: how much of the plan's storage is used, how long recordings are kept and what goes (STO-A), the bin. --}}
<x-el.section :footer="__('Deleted recordings stay in Recently deleted for :time, then they are erased.', ['time' => $bin])">
    <div @class(['el-meter', 'el-set-group', 'is-warning' => ($percent ?? 0) >= 80 && ($percent ?? 0) < 100, 'is-danger' => ($percent ?? 0) >= 100])
        id="setting-storage.used" tabindex="-1" data-setting="storage.used" role="group" aria-label="{{ __('Your storage, :value used', ['value' => $value]) }}">
        <div class="el-meter-top"><span class="el-set-title">{{ __('Your storage') }}</span><span class="el-set-value" style="max-width:60%"><bdi>{{ $value }}</bdi></span></div>
        @if ($percent !== null)
            <div class="el-meter-bar" aria-hidden="true"><div class="el-meter-fill" style="width: {{ $percent }}%"></div></div>
        @endif
    </div>
    @if ($more ?? null)
        <x-el.row :title="__('Get more storage')" :value="$more['value'] !== null ? new \Illuminate\Support\HtmlString('<bdi>'.e($more['value']).'</bdi>') : null" :href="$more['url']" chevron />
    @endif
    <x-el.row setting="storage.bin" :title="__('Bin')" :value="$bin" :href="$binUrl" :chevron="$binUrl !== null" />
</x-el.section>

<x-el.section :footer="__('Recordings you keep forever, projects kept forever, and recordings still uploading or transcribing are never deleted automatically.')">
    <x-el.row setting="storage.retention" :title="__('Keep recordings for')" :value="$retention" click="mountAction('keepRecordings')" />
    <x-el.row setting="storage.retention_scope" :title="__('What to delete')" :value="$scope" click="mountAction('retentionScope')" />
</x-el.section>
