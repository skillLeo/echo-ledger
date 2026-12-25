{{--
    What people sent through request links (App\Livewire\Submissions): one card per submission, newest first. The
    sender, the link's title, file and project names are a stranger's or the person's words and are printed escaped;
    the message is its stored HTML cleaned again (RequestMessage::clean), so only the allow-list reaches the page.
--}}
@php
    $tiles = ['message' => ['heroicon-s-document-text', 'el-tile-slate'], 'voice_note' => ['heroicon-s-microphone', 'el-tile-teal'],
        'recording' => ['heroicon-s-musical-note', 'el-tile-teal'], 'screenshot' => ['heroicon-s-photo', 'el-tile-green'], 'file' => ['heroicon-s-paper-clip', 'el-tile-indigo']];
    $kinds = ['message' => __('Message'), 'voice_note' => __('Voice note'), 'recording' => __('Recording'), 'screenshot' => __('Screenshot'), 'file' => __('File')];
    // A size is one isolate in Urdu, so the right-to-left line reads "1.2 MB" as written, never "MB 1.2".
    $size = fn (int $bytes): string => \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale())
        ? \App\Support\Translation\IsolatingTranslator::isolate(\App\Support\Formats::size($bytes)) : \App\Support\Formats::size($bytes);
@endphp
<div class="el-submissions">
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
                @endphp
                <li class="el-card el-submission" id="submission-{{ $submission['id'] }}" wire:key="submission-{{ $submission['id'] }}">
                    <header class="el-submission-head">
                        <h3 class="el-card-title">{{ __('Submission from :name', ['name' => $name]) }}</h3>
                        <p class="el-row-meta">
                            <time datetime="{{ $at->toIso8601String() }}">{{ \App\Filament\Support\ConsoleDates::dateTime($at, $time) }}</time>
                            @if (trim((string) $sender['name']) !== '' && trim((string) $sender['email']) !== '')<span> · {{ $sender['email'] }}</span>@endif
                            @if ($submission['request_link_title'] !== null)<span> · {{ __('Through :link', ['link' => $submission['request_link_title']]) }}</span>@endif
                        </p>
                    </header>
                    @if ($submission['message_html'] !== null)
                        <div class="el-message" dir="auto">{!! $message($submission['message_html']) !!}</div>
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
                                    // A part of a project's submission is on its way into the project (a job files it).
                                    $submission['client_id'] !== null => __('Being filed'),
                                    default => __('No project'),
                                };
                                $open = $part['session_id'] !== null && $part['removed_at'] === null
                                    ? \App\Filament\Resources\CaptureSessions\CaptureSessionResource::getUrl('view', ['record' => $part['session_id']]) : null;
                            @endphp
                            <li class="el-row-item" wire:key="submission-{{ $submission['id'] }}-part-{{ $part['id'] }}">
                                @if ($open !== null)<a href="{{ $open }}" wire:navigate class="el-row el-row-btn">@else<div class="el-row el-row-btn el-row-static">@endif
                                    <span class="el-tile {{ $tile }}" aria-hidden="true">@svg($icon)</span>
                                    <span class="el-row-main">
                                        <span class="el-row-top"><span class="el-row-title" dir="auto">{{ $part['name'] }}</span></span>
                                        <span class="el-row-sub"><span class="el-row-meta">{{ $kinds[$part['kind']] ?? $kinds['file'] }}@if ($part['kind'] !== 'message') · {{ $size((int) $part['size_bytes']) }}@endif · {{ $where }}</span></span>
                                    </span>
                                @if ($open !== null)</a>@else</div>@endif
                            </li>
                        @endforeach
                    </ul>
                </li>
            @endforeach
        </ul>
        @if ($more)
            <div><button type="button" class="el-pill" wire:click="showMore" wire:loading.attr="disabled" wire:target="showMore">{{ __('Show more') }}</button></div>
        @endif
    @endif
</div>
