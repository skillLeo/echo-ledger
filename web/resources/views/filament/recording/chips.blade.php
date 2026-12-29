{{--
    The recording's header chips, as the phone's Organise: the project it is filed under, its language (choose another
    to transcribe it again), its labels, Pin and Keep forever. Below them a banner only when something needs the person.
--}}
@php
    $session = $getRecord();
    $final = $session->finalTranscript;
    $language = \App\Stt\LanguageChoice::label($final->language ?? $session->language);
    $labels = $session->labelList();
    // Since v1.5: an Urdu or Auto recording written by a lower engine of its list (the first one stayed busy or refused it).
    // Since v1.8.1 (D-129) in plain words: which engine or provider it was is never said here.
    $backup = $final?->status === \App\Enums\TranscriptStatus::Completed ? \App\Services\EngineWait::fields($final) : null;
    // Since v1.5 members and viewers read the console only: the chips say what is set, and change nothing.
    $readOnly = \App\Services\Workspaces\ConsoleAccess::readOnly();
    // "Your audio is safe: try again" only while it is there: the player below says so when it isn't.
    $failedBecause = $final?->failureText();
    if (str_contains((string) $failedBecause, 'Your audio is safe') && $session->primaryRecording?->isReady() !== true) {
        $failedBecause = \App\Enums\TranscriptErrorCode::plainWords(\App\Enums\TranscriptErrorCode::RecordingMissing);
    }
    // PIN-01: on the new console Pin and Keep forever say and draw what a press does, as the apps: Unpin with the pin
    // slashed while pinned, Delete with plan with the infinity slashed while kept. Classic keeps its pressed chips, Pin
    // drawn as the pin (never the star, which is important's) and lit while pinned.
    $v2 = \App\Filament\Support\ConsoleV2::library();
    // The language chip transcribes it again: on the new page in Improve's sheet (RTX-01, as the apps' chip), on classic
    // in Re-transcribe as….
    $changeLanguage = $v2 ? 'improve' : 'retranscribe_as';
    $canRetranscribe = $v2 ? $this->improveOffered() : $session->primaryRecording?->isReady() === true && ! $session->hasNoAudio();
    $glyph = fn (string $name) => \App\Filament\Support\V2Glyph::html($name);
    $pin = $v2
        ? ['pressed' => '', 'glyph' => $glyph($session->pinned ? 'pin-off' : 'pin'), 'words' => $session->pinned ? __('Unpin') : __('Pin')]
        : ['pressed' => ' aria-pressed="'.($session->pinned ? 'true' : 'false').'"', 'glyph' => $glyph('pin'), 'words' => $session->pinned ? __('Pinned') : __('Pin')];
    $keep = $v2
        ? ['pressed' => '', 'glyph' => $glyph($session->keep_forever ? 'infinity-off' : 'infinity'), 'words' => $session->keep_forever ? __('Delete with plan') : __('Keep forever'),
            'tip' => $session->keep_forever ? __('Lets your plan delete it after the usual time') : __('Kept recordings are never deleted automatically')]
        : ['pressed' => ' aria-pressed="'.($session->keep_forever ? 'true' : 'false').'"',
            'glyph' => svg($session->keep_forever ? 'heroicon-s-lock-closed' : 'heroicon-o-lock-open', ['aria-hidden' => 'true']), 'words' => __('Keep forever'),
            'tip' => __('Kept recordings are never deleted automatically')];
@endphp
<div class="el-recording-chips" style="display: flex; flex-direction: column; gap: var(--space-3)">
    @if ($readOnly)
        <div class="el-chips" role="group" aria-label="{{ __('Organise') }}">
            <span class="el-chip el-chip-static">@svg('heroicon-o-folder', ['aria-hidden' => 'true'])<span>{{ $session->client?->name ?? __('No project') }}</span></span>
            <span class="el-chip el-chip-static">@svg('heroicon-o-language', ['aria-hidden' => 'true'])<span>{{ __($language) }}</span></span>
            @foreach ($labels as $label)
                <span class="el-chip el-chip-static el-on">@svg('heroicon-s-tag', ['aria-hidden' => 'true'])<span>{{ $label }}</span></span>
            @endforeach
        </div>
    @else
        <div class="el-chips" role="group" aria-label="{{ __('Organise') }}">
            <button type="button" @class(['el-chip', 'el-on' => $session->client !== null]) wire:click="mountAction('fileUnder')"
                aria-label="{{ \App\Filament\Support\ConsoleV2::any() ? __(':name. Change project', ['name' => $session->client?->name ?? __('No project')]) : ($session->client !== null ? __('Project: :name. Change', ['name' => $session->client->name]) : __('Project: none. Change')) }}">
                @svg($session->client !== null ? 'heroicon-s-folder' : 'heroicon-o-folder', ['aria-hidden' => 'true'])<span>{{ $session->client?->name ?? __('No project') }}</span>@svg('heroicon-m-chevron-down', ['aria-hidden' => 'true', 'style' => 'width: 14px; height: 14px'])
            </button>
            @if ($canRetranscribe)
                <button type="button" class="el-chip" wire:click="mountAction('{{ $changeLanguage }}')" aria-label="{{ __('Language: :language. Transcribe again in another language', ['language' => __($language)]) }}">
                    @svg('heroicon-o-language', ['aria-hidden' => 'true'])<span>{{ __($language) }}</span>@svg('heroicon-m-chevron-down', ['aria-hidden' => 'true', 'style' => 'width: 14px; height: 14px'])
                </button>
            @else
                <span class="el-chip el-chip-static">@svg('heroicon-o-language', ['aria-hidden' => 'true'])<span>{{ __($language) }}</span></span>
            @endif
            @foreach ($labels as $label)
                <button type="button" class="el-chip el-on" wire:click="mountAction('labels')" aria-label="{{ __('Label :label. Edit labels', ['label' => $label]) }}">
                    @svg('heroicon-s-tag', ['aria-hidden' => 'true'])<span>{{ $label }}</span>
                </button>
            @endforeach
            <button type="button" class="el-chip" wire:click="mountAction('labels')">
                @svg('heroicon-o-plus', ['aria-hidden' => 'true'])<span>{{ $labels === [] ? __('Labels') : __('Label') }}</span>
            </button>
            <button type="button" @class(['el-chip', 'el-on' => ! $v2 && $session->pinned]) wire:click="togglePin"{!! $pin['pressed'] !!}>
                {{ $pin['glyph'] }}<span>{{ $pin['words'] }}</span>
            </button>
            <button type="button" class="el-chip" wire:click="toggleKeep"{!! $keep['pressed'] !!} title="{{ $keep['tip'] }}">
                {{ $keep['glyph'] }}<span>{{ $keep['words'] }}</span>
            </button>
        </div>
    @endif

    {{-- Since v1.6.1 these are notices about the recording itself: ×, swipe, no timer, closed until it changes. --}}
    @if ($session->hasNoAudio())
        <x-notice id="no-audio-{{ $session->id }}" state="no-audio" class="el-banner">
            @svg('heroicon-o-speaker-x-mark', ['aria-hidden' => 'true'])
            <p class="el-banner-body"><strong>{{ __('No audio.') }}</strong> {{ __('Nothing was heard in this recording, so there is nothing to play or transcribe. On the phone run Setup → Call capture → Test call capture; then delete this recording.') }}</p>
        </x-notice>
    @elseif ($final?->status === \App\Enums\TranscriptStatus::Failed)
        <x-notice id="transcript-failed-{{ $session->id }}" :state="$final->id.':'.($final->updated_at?->getTimestamp() ?? '')" class="el-banner el-banner-danger" role="alert">
            @svg('heroicon-o-exclamation-circle', ['aria-hidden' => 'true'])
            <p class="el-banner-body"><strong>{{ __('Transcription failed.') }}</strong> {{ __($failedBecause) }}</p>
            @if ($session->primaryRecording?->isReady() && ! $readOnly)
                <button type="button" class="el-text-btn" wire:click="mountAction('retry')">{{ __('Transcribe again') }}</button>
            @endif
        </x-notice>
    {{-- The new page says it as the apps do, in its Improve line (filament.v2.recording-improve). --}}
    @elseif ($backup !== null && $backup['backup_engine'] && ! $v2)
        <x-notice id="backup-engine-{{ $session->id }}" :state="$final?->id ?? ''" class="el-banner" data-backup-engine>
            @svg('heroicon-o-arrow-path', ['aria-hidden' => 'true'])
            <p class="el-banner-body"><strong>{{ __('Backup engine — Re-transcribe?') }}</strong>
                {{ $backup['backup_reason'] === 'rejected'
                    ? __('The first engine for this language could not take this recording, so a backup engine wrote this transcript.')
                    : __('The first engine for this language stayed busy, so a backup engine wrote this transcript.') }}</p>
            @if ($canRetranscribe && ! $readOnly)
                <button type="button" class="el-text-btn" wire:click="mountAction('retranscribeBackup')">{{ __('Re-transcribe') }}</button>
            @endif
        </x-notice>
    @endif
</div>
