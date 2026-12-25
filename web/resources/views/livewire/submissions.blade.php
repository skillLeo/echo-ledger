{{--
    What people sent through request links (App\Livewire\Submissions): one card per submission, newest first. The
    sender, the link's title, file and project names are a stranger's or the person's words and are printed escaped;
    the message is its stored HTML cleaned again (RequestMessage::shown), so only the allow-list reaches the page, or
    its plain-text copy, escaped, should it be too large to clean again.
--}}
@php
    $tiles = ['message' => ['heroicon-s-document-text', 'el-tile-slate'], 'voice_note' => ['heroicon-s-microphone', 'el-tile-teal'],
        'recording' => ['heroicon-s-musical-note', 'el-tile-teal'], 'screenshot' => ['heroicon-s-photo', 'el-tile-green'], 'file' => ['heroicon-s-paper-clip', 'el-tile-indigo']];
    $kinds = ['message' => __('Message'), 'voice_note' => __('Voice note'), 'recording' => __('Recording'), 'screenshot' => __('Screenshot'), 'file' => __('File')];
    // A size is one isolate in Urdu, so the right-to-left line reads "1.2 MB" as written, never "MB 1.2".
    $size = fn (int $bytes): string => \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale())
        ? \App\Support\Translation\IsolatingTranslator::isolate(\App\Support\Formats::size($bytes)) : \App\Support\Formats::size($bytes);
    // Move, Remove, Restore and Delete: the whole console only (the small one reads); Copy message everywhere.
    $changes = \App\Livewire\Submissions::changesShown();
@endphp
{{-- Copy message asks the server for the words on the click, so a long message is not carried twice in the page; the
     result is told as the desktop tells it, in a toast. --}}
<div class="el-submissions" x-data="{
    async copyMessage(id) {
        const text = $wire.messageText(id);
        try {
            if (window.ClipboardItem && navigator.clipboard.write) {
                await navigator.clipboard.write([new ClipboardItem({ 'text/plain': text.then((t) => new Blob([t], { type: 'text/plain' })) })]);
            } else {
                await navigator.clipboard.writeText(await text);
            }
            new FilamentNotification().title(@js(__('Copied'))).success().send();
        } catch (e) {
            new FilamentNotification().title(@js(__('Copy failed'))).danger().send();
        }
    },
}">
    @if ($submissions === [])
        <div class="el-card el-submissions-empty">
            <p class="el-card-title">{{ __('No submissions yet') }}</p>
            <p class="el-muted">{{ $clientId === null
                ? __('What people send through a request link with no project comes here: their message, voice notes, screenshots and files.')
                : __('What people send through this project\'s request links comes here: their message, voice notes, screenshots and files.') }}</p>
        </div>
    @else
        {{-- The card a notice opened (#submission-…) is marked and brought into view: the bell and Activity open the page
             in place (wire:navigate), where the browser's own :target does not follow. --}}
        <ul class="el-submission-list" role="list"
            x-data x-init="$nextTick(() => { const on = location.hash.startsWith('#submission-') ? document.getElementById(location.hash.slice(1)) : null; if (on && $el.contains(on)) { on.classList.add('is-opened'); on.scrollIntoView({ block: 'start' }); } })">
            @foreach ($submissions as $submission)
                @php
                    $sender = $submission['sender'];
                    $name = trim((string) $sender['name']) !== '' ? trim((string) $sender['name']) : (trim((string) $sender['email']) !== '' ? trim((string) $sender['email']) : __('Someone'));
                    $at = \Illuminate\Support\Carbon::parse($submission['created_at'])->setTimezone($zone);
                    $inTrash = collect($submission['parts'])->contains(fn (array $part): bool => $part['kind'] === 'message' && $part['removed_at'] !== null);
                @endphp
                <li class="el-card el-submission" id="submission-{{ $submission['id'] }}" wire:key="submission-{{ $submission['id'] }}">
                    <header class="el-submission-head has-menu">
                        <div class="el-submission-head-main">
                            <h3 class="el-card-title">{{ __('Submission from :name', ['name' => $name]) }}</h3>
                            <p class="el-row-meta">
                                <time datetime="{{ $at->toIso8601String() }}">{{ \App\Filament\Support\ConsoleDates::dateTime($at, $time) }}</time>
                                @if (trim((string) $sender['name']) !== '' && trim((string) $sender['email']) !== '')<span> · {{ $sender['email'] }}</span>@endif
                                @if ($submission['request_link_title'] !== null)<span> · {{ __('Through :link', ['link' => $submission['request_link_title']]) }}</span>@endif
                            </p>
                        </div>
                        {{-- The card's ⋮, as the desktop's: Move to project…, Copy message, Download all and Delete… (marked danger). --}}
                        <x-filament::dropdown placement="bottom-end" class="el-submission-menu">
                            <x-slot name="trigger">
                                <button type="button" class="el-icon-btn" data-submission-menu aria-label="{{ __('More for :name', ['name' => $name]) }}" title="{{ __('More') }}">@svg('heroicon-m-ellipsis-vertical', ['aria-hidden' => 'true'])</button>
                            </x-slot>
                            <x-filament::dropdown.list>
                                @if ($changes)
                                    <x-filament::dropdown.list.item tag="button" icon="heroicon-o-arrow-right-circle" x-on:click="close()" wire:click="mountAction('move', { submission: '{{ $submission['id'] }}' })">{{ __('Move to project…') }}</x-filament::dropdown.list.item>
                                @endif
                                @if ($submission['message_text'] !== null && ! $inTrash)
                                    <x-filament::dropdown.list.item tag="button" icon="heroicon-o-document-duplicate" x-on:click="close(); copyMessage('{{ $submission['id'] }}')" data-copy-message>{{ __('Copy message') }}</x-filament::dropdown.list.item>
                                @endif
                                {{-- A download, not a page: a refusal (one being made, too large) comes back here with a notice. --}}
                                <x-filament::dropdown.list.item tag="a" :href="route('admin.submissions.zip', $submission['id'])" icon="heroicon-o-arrow-down-tray" x-on:click="close()" data-submission-zip>{{ __('Download all') }}</x-filament::dropdown.list.item>
                                @if ($changes)
                                    <x-filament::dropdown.list.item tag="button" icon="heroicon-o-trash" color="danger" x-on:click="close()" wire:click="mountAction('deleteSubmission', { submission: '{{ $submission['id'] }}' })">{{ __('Delete…') }}</x-filament::dropdown.list.item>
                                @endif
                            </x-filament::dropdown.list>
                        </x-filament::dropdown>
                    </header>
                    @if ($inTrash)
                        <p class="el-muted">{{ __('The message is in Trash.') }}</p>
                    @elseif ($submission['message_html'] !== null)
                        <div class="el-message" dir="auto">{!! $message($submission['message_html'], $submission['message_text']) !!}</div>
                    @elseif ($submission['message_cut'])
                        {{-- Longer than a list carries (MessageBudget): its first words, and the whole of it on a click. --}}
                        <div class="el-message" dir="auto">{!! nl2br(e((string) $submission['message_text']), false) !!}</div>
                        <div><button type="button" class="el-pill" wire:click="openMessage('{{ $submission['id'] }}')" wire:loading.attr="disabled" wire:target="openMessage('{{ $submission['id'] }}')">{{ __('Show more') }}</button></div>
                    @else
                        <p class="el-muted">{{ __('No message, only files.') }}</p>
                    @endif
                    <ul class="el-rows" role="list" aria-label="{{ __('Parts of the submission from :name', ['name' => $name]) }}">
                        @foreach ($submission['parts'] as $part)
                            @php
                                [$icon, $tile] = $tiles[$part['kind']] ?? $tiles['file'];
                                $where = match (true) {
                                    $part['removed_at'] !== null => __('In Trash'),
                                    $part['client_id'] !== null => __('In :project', ['project' => $projects[$part['client_id']] ?? __('A project')]),
                                    $part['session_id'] !== null => __('Inbox'),
                                    // On its way into the project or the Inbox (a job files it).
                                    isset($waiting[$submission['id'].'/'.$part['id']]) => __('Being filed'),
                                    default => __('No project'),
                                };
                                $open = $part['session_id'] !== null && $part['removed_at'] === null
                                    ? \App\Filament\Resources\CaptureSessions\CaptureSessionResource::getUrl('view', ['record' => $part['session_id']]) : null;
                            @endphp
                            <li @class(['el-row-item', 'has-menu' => $changes, 'is-removed' => $part['removed_at'] !== null]) wire:key="submission-{{ $submission['id'] }}-part-{{ $part['id'] }}">
                                @if ($open !== null)<a href="{{ $open }}" wire:navigate class="el-row el-row-btn">@else<div class="el-row el-row-btn el-row-static">@endif
                                    <span class="el-tile {{ $tile }}" aria-hidden="true">@svg($icon)</span>
                                    <span class="el-row-main">
                                        <span class="el-row-top"><span class="el-row-title" dir="auto">{{ $part['name'] }}</span></span>
                                        <span class="el-row-sub"><span class="el-row-meta">{{ $kinds[$part['kind']] ?? $kinds['file'] }}@if ($part['kind'] !== 'message') · {{ $size((int) $part['size_bytes']) }}@endif · {{ $where }}</span></span>
                                    </span>
                                @if ($open !== null)</a>@else</div>@endif
                                {{-- The part's ⋮, as the desktop's: Move to project… and Remove (marked danger), or Restore. --}}
                                @if ($changes)
                                    <x-filament::dropdown placement="bottom-end" class="el-submission-menu">
                                        <x-slot name="trigger">
                                            <button type="button" class="el-icon-btn" data-part-menu aria-label="{{ __('More for :name', ['name' => $part['name']]) }}" title="{{ __('More') }}">@svg('heroicon-m-ellipsis-vertical', ['aria-hidden' => 'true'])</button>
                                        </x-slot>
                                        <x-filament::dropdown.list>
                                            @if ($part['removed_at'] !== null)
                                                <x-filament::dropdown.list.item tag="button" icon="heroicon-o-arrow-uturn-left" x-on:click="close()" wire:click="restorePart('{{ $submission['id'] }}', '{{ $part['id'] }}')">{{ __('Restore') }}</x-filament::dropdown.list.item>
                                            @else
                                                <x-filament::dropdown.list.item tag="button" icon="heroicon-o-arrow-right-circle" x-on:click="close()" wire:click="mountAction('move', { submission: '{{ $submission['id'] }}', part: '{{ $part['id'] }}' })">{{ __('Move to project…') }}</x-filament::dropdown.list.item>
                                                <x-filament::dropdown.list.item tag="button" icon="heroicon-o-trash" color="danger" x-on:click="close()" wire:click="removePart('{{ $submission['id'] }}', '{{ $part['id'] }}')">{{ __('Remove') }}</x-filament::dropdown.list.item>
                                            @endif
                                        </x-filament::dropdown.list>
                                    </x-filament::dropdown>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </li>
            @endforeach
        </ul>
        @if ($more || $start > 0)
            <div class="el-submission-pages">
                @if ($start > 0)
                    <button type="button" class="el-pill" wire:click="previous" wire:loading.attr="disabled" x-on:click="$root.scrollIntoView()">{{ __('Previous') }}</button>
                @endif
                @if ($more && $shown < \App\Livewire\Submissions::MOST)
                    <button type="button" class="el-pill" wire:click="showMore" wire:loading.attr="disabled" wire:target="showMore">{{ __('Show more') }}</button>
                @elseif ($more)
                    <button type="button" class="el-pill" wire:click="next" wire:loading.attr="disabled" x-on:click="$root.scrollIntoView()">{{ __('Next') }}</button>
                @endif
            </div>
        @endif
    @endif
    <x-filament-actions::modals />
</div>
