{{--
    Files and instructions the brief and Ask read: PDF, Word, Excel, text or Markdown documents and photos of a paper
    (kept encrypted, their text read on the queue) and pasted instructions.
--}}
@php
    // By extension and by type: a phone's file picker knows only types, and some computers know no type for .md.
    $accept = '.markdown,.jpeg,'.implode(',', array_map(fn (string $extension): string => '.'.$extension, \App\Services\ClientAi\ClientWorkspace::FILE_TYPES)).','.implode(',', array_keys(\App\Services\ClientAi\ClientWorkspace::FILE_TYPES));
    $status = fn (\App\Models\ClientFile $f): ?array => match ($f->status) {
        'extracting' => ['label' => __('Reading'), 'tone' => 'brand', 'icon' => 'heroicon-o-arrow-path', 'spin' => true],
        'failed' => ['label' => __('Failed'), 'tone' => 'danger', 'icon' => 'heroicon-o-exclamation-circle', 'spin' => false],
        default => null,
    };
    // What a file is, in the words of the computer app (desktop/src/v2/workspace/FilesTab.tsx).
    $type = fn (\App\Models\ClientFile $f): string => $f->path === null ? __('Instructions') : match (\App\Services\ClientAi\ClientWorkspace::FILE_TYPES[$f->mime] ?? null) {
        'pdf' => 'PDF',
        'docx' => 'Word',
        'xlsx' => 'Excel',
        'md' => 'Markdown',
        'txt' => __('client_context.kind_text'),
        default => str_starts_with($f->mime, 'image/') ? __('Photo') : __('File'),
    };
    // A document's size is one isolate in Urdu, so the right-to-left line reads "1.2 MB" as written, never "MB 1.2".
    $size = fn (int $bytes): string => \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale())
        ? \App\Support\Translation\IsolatingTranslator::isolate(\App\Support\Formats::size($bytes)) : \App\Support\Formats::size($bytes);
@endphp
<div style="display: flex; flex-direction: column; gap: var(--space-5); max-width: 880px">
    <div class="el-uploader" x-data="{ dragging: false }">
        <label class="el-drop" x-bind:data-dragging="dragging ? '' : null"
            x-on:dragover.prevent="dragging = true" x-on:dragleave="dragging = false" x-on:drop="dragging = false">
            @svg('heroicon-o-document-arrow-up', 'el-drop-icon', ['aria-hidden' => 'true'])
            <span class="el-drop-title">{!! __('Drop a document here, or :choose', ['choose' => '<span class="el-drop-link">'.e(__('choose a file')).'</span>']) !!}</span>
            <span class="el-drop-hint">{{ __('PDF, Word (.docx), Excel (.xlsx), text, Markdown or a photo, up to :size · kept encrypted', ['size' => (\App\Services\ClientAi\ClientWorkspace::MAX_FILE_BYTES / 1048576).' MB']) }}</span>
            <input type="file" wire:model="upload" accept="{{ $accept }}"
                class="el-sr" aria-label="{{ __('Add a document') }}">
        </label>
        <p class="el-caption" wire:loading wire:target="upload" role="status">{{ __('Uploading…') }}</p>
        @error('upload')<p class="el-caption" role="alert" style="color: var(--danger)">{{ $message }}</p>@enderror
    </div>

    <form class="el-card" wire:submit="addInstructions" style="display: flex; flex-direction: column; gap: var(--space-3)">
        <h3 class="el-card-title">{{ __('Paste instructions') }}</h3>
        <label class="el-sr" for="instructions-name">{{ __('Name') }}</label>
        <input id="instructions-name" type="text" class="el-field-input" wire:model="instructionsName" maxlength="200" placeholder="{{ __('Name (optional), like “Scope from the email”') }}">
        <label class="el-sr" for="instructions-text">{{ __('Instructions') }}</label>
        <textarea id="instructions-text" class="el-field-input" rows="5" wire:model="instructions" placeholder="{{ __('Paste the brief, an email or your own notes') }}"></textarea>
        @error('instructions')<p class="el-caption" role="alert" style="color: var(--danger)">{{ $message }}</p>@enderror
        <div><button type="submit" class="el-pill el-pill-primary" wire:loading.attr="disabled" wire:target="addInstructions">{{ __('Add instructions') }}</button></div>
    </form>

    @if (\App\Livewire\Madad\OldCalls::shownFor($client))
        {{-- The long and older files that wait for a yes to their price. Made anew when a file comes, goes or can be read. --}}
        @livewire(\App\Livewire\Madad\OldPapers::class, ['clientId' => (string) $client->id], key('old-papers-'.$client->id.'-'.md5($files->map(fn (\App\Models\ClientFile $f): string => $f->id.$f->status)->implode('|'))))
    @endif

    <section aria-labelledby="files-heading">
        <h3 id="files-heading" class="el-section-header">{{ __('Files') }}</h3>
        @if ($files->isEmpty())
            <p class="el-muted" style="font-size: 14px">{{ __('Nothing yet. The brief is written from the call notes until there is a document.') }}</p>
        @else
            <ul class="el-rows" role="list">
                @foreach ($files as $file)
                    @php($state = $status($file))
                    <li @class(['el-row-item', 'el-row-new' => in_array((string) $file->id, $fresh, true)]) id="file-{{ $file->id }}" wire:key="client-file-{{ $file->id }}"
                        @if (in_array((string) $file->id, $fresh, true)) data-new @endif>
                        <div class="el-row el-row-btn" style="cursor: default">
                            <span class="el-tile {{ $file->path === null ? 'el-tile-amber' : 'el-tile-indigo' }}" aria-hidden="true">
                                @svg($file->path === null ? 'heroicon-s-pencil-square' : 'heroicon-s-document-text')
                            </span>
                            <span class="el-row-main">
                                <span class="el-row-top">
                                    <span class="el-row-title" dir="auto">{{ $file->name }}</span>
                                    <time class="el-row-time">{{ \App\Filament\Support\ConsoleDates::day($file->created_at->copy()->setTimezone($zone)) }}</time>
                                </span>
                                <span class="el-row-sub">
                                    <span class="el-row-meta">{{ $type($file) }} · {{ $size($file->size_bytes) }}@if ($file->pages) · {{ $file->pages === 1 ? __(':n page', ['n' => 1]) : __(':n pages', ['n' => $file->pages]) }}@endif</span>
                                    @if ($state !== null)
                                        @include('filament.library.status', ['status' => $state])
                                    @endif
                                </span>
                                @if ($file->status === 'failed' && $file->error)
                                    <span class="el-caption" style="color: var(--danger)">{{ \App\Support\ProviderText::said($file->error) }}</span>
                                @endif
                            </span>
                            <button type="button" class="el-icon-btn" wire:click="mountAction('removeFile', { file: '{{ $file->id }}' })" aria-label="{{ __('Remove :name', ['name' => $file->name]) }}" title="{{ __('Remove') }}">
                                @svg('heroicon-o-trash', ['aria-hidden' => 'true'])
                            </button>
                        </div>
                    </li>
                @endforeach
            </ul>
        @endif
    </section>
</div>
