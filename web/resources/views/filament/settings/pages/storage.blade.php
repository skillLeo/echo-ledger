{{--
    Settings › Storage (STO-C), in WhatsApp's order: (1) how much is used, with the bar, and what uses the space; (2) the
    plan and Change plan; (3) extra storage: the add-ons running and coming, and Get more storage; (4) Free up space, a
    preview first and then exactly what it counted; (5) Keep recordings for and What to delete (RET-01), then Trash; (6) what
    the apps do with new recordings while storage is full. Each part is `data-storage-section`.
--}}
@php
    use App\Support\Formats;
    use Illuminate\Support\HtmlString;

    $bdi = fn (string $text): HtmlString => new HtmlString('<bdi>'.e($text).'</bdi>');
    $chosen = $choices['old'] || $choices['large'] || $choices['trash'];
@endphp
<x-el.section data-storage-section="usage">
    <div @class(['el-meter', 'el-set-group', 'is-warning' => $tone === 'is-warning', 'is-danger' => $tone === 'is-danger']) id="setting-storage.used" tabindex="-1" data-setting="storage.used" role="group"
        aria-label="{{ __('Your storage') }}: {{ $value }}">
        <div class="el-meter-top"><span class="el-set-title">{{ __('Your storage') }}</span><span class="el-set-value" style="max-width:60%;white-space:normal;text-align:end">{{ $valueHtml }}</span></div>
        @if ($percent !== null)
            <div class="el-meter-bar" aria-hidden="true"><div class="el-meter-fill" style="width: {{ $percent }}%"></div></div>
        @endif
    </div>
    @foreach ($breakdown as $part)
        <x-el.row :title="$part['label']" :value="$bdi(Formats::size($part['bytes']))" />
    @endforeach
</x-el.section>

<x-el.section data-storage-section="plan">
    <x-el.row setting="storage.plan" :title="__('Plan')" :value="$plan" />
    @if ($changePlan !== null)
        <x-el.row :title="__('Change plan')" :href="$changePlan" chevron />
    @endif
</x-el.section>

<x-el.section :title="__('Extra storage')" setting="storage.extra" data-storage-section="extra">
    @foreach ([...$running, ...$upcoming] as $addon)
        {{-- The dates as the row's second line: "From 8 Jan 2027 until 7 Feb 2027" stays whole on a phone. --}}
        <x-el.row :title="$bdi($addon['size'])" :sub="$addon['until']" />
    @endforeach
    <x-el.row :title="__('Get more storage')" :value="$more['value']" :href="$more['url']" chevron />
</x-el.section>

{{-- Only for someone who may change their own recordings (the API's ownContent): a viewer never sees it. --}}
@if ($canFreeUp)
<x-el.section :title="__('Free up space')" setting="storage.free_up" data-storage-section="free-up" :footer="__('Audio goes to the Trash. Transcripts, notes and screens stay.')">
    <button type="button" class="el-set-row" role="switch" aria-checked="{{ $choices['old'] ? 'true' : 'false' }}" wire:click="$toggle('freeUpOld')" data-free-up="old_audio">
        <span class="el-set-text"><span class="el-set-title">{{ __('Delete old audio of transcribed recordings') }}</span></span>
        <span class="el-toggle" aria-hidden="true"></span>
    </button>
    @if ($choices['old'])
        <label class="el-set-row el-free-up-days">
            <span class="el-set-text"><span class="el-set-title">{{ __('Older than') }}</span></span>
            <select class="el-select" wire:model.live="freeUpDays" data-free-up="days">
                @foreach ($freeUpDays as $days)
                    <option value="{{ $days }}">{{ \App\Filament\Support\StorageSettings::days($days) }}</option>
                @endforeach
            </select>
        </label>
    @endif
    <button type="button" class="el-set-row" role="switch" aria-checked="{{ $choices['large'] ? 'true' : 'false' }}" wire:click="$toggle('freeUpLarge')" data-free-up="large_imports">
        <span class="el-set-text"><span class="el-set-title">{!! htmlspecialchars(__("Delete audio of large imported files you've already transcribed"), ENT_NOQUOTES) !!}</span></span>
        <span class="el-toggle" aria-hidden="true"></span>
    </button>
    <button type="button" class="el-set-row" role="switch" aria-checked="{{ $choices['trash'] ? 'true' : 'false' }}" wire:click="$toggle('freeUpTrash')" data-free-up="empty_trash">
        <span class="el-set-text"><span class="el-set-title">{{ __('Empty Trash') }}</span><span class="el-set-sub">{!! htmlspecialchars(__("Can't be undone"), ENT_NOQUOTES) !!}</span></span>
        <span class="el-toggle" aria-hidden="true"></span>
    </button>
    @if ($freeUp !== null)
        @foreach ($freeUp['items'] as $item)
            <div class="el-set-row el-free-up-line" data-free-up-item="{{ $item['key'] }}">
                <span class="el-set-text"><span class="el-set-sub">{{ $item['label'] }}</span></span>
                <span class="el-set-value"><bdi>{{ $item['line'] }}</bdi></span>
            </div>
        @endforeach
    @endif
    <x-slot:after>
        <div class="el-btn-row el-free-up-actions" aria-live="polite">
            @if ($freeUp === null)
                <button type="button" class="el-btn el-btn-outline" wire:click="previewFreeUp" wire:loading.attr="disabled" @disabled(! $chosen)>{{ __('Check what can be freed') }}</button>
            @elseif ($freeUp['button'] !== null)
                {{-- Emptying the Trash asks first, in its own window (freeUpAction); audio that only moves to the Trash goes at once. --}}
                <button type="button" class="el-btn el-btn-primary" @if ($choices['trash']) wire:click="mountAction('freeUp')" @else wire:click="applyFreeUp" @endif
                    wire:loading.attr="disabled">{{ $freeUp['button'] }}</button>
            @else
                <p class="el-set-foot" style="margin:0">{{ __('Nothing to free') }}</p>
            @endif
            @if ($freeUpDone !== null)
                <p class="el-set-foot" style="margin:0" role="status">{{ $freeUpDone }}</p>
            @endif
        </div>
    </x-slot:after>
</x-el.section>
@endif

{{-- (5) Keep recordings for and What to delete (RET-01, as they behave there), then Trash with the server's own time. --}}
<x-el.section data-storage-section="kept" :footer="$keptFoot">
    <x-el.row setting="storage.retention" :title="__('Keep recordings for')" :value="$retention" click="mountAction('keepRecordings')" />
    <x-el.row setting="storage.retention_scope" :title="__('What to delete')" :value="$scope" click="mountAction('retentionScope')" />
</x-el.section>

<x-el.section data-storage-section="trash" :footer="__('Trash keeps them for :trash, so you can still bring them back. After that they are erased for good.', ['trash' => $bin])">
    <x-el.row setting="storage.bin" :title="__('Trash')" :value="$bin" :href="$binUrl" :chevron="$binUrl !== null" />
</x-el.section>

<section class="el-set-section" data-storage-section="when-full" id="setting-storage.when_full" tabindex="-1" data-setting="storage.when_full">
    <p class="el-set-foot">{{ $whenFull }}</p>
</section>
