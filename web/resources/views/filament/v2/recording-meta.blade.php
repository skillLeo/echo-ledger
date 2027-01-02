{{-- Under the recording's title (v2.0): the source, who it was with, when and how long, one status, and the star when it is important. --}}
@php
    $zone = app(\App\Services\SettingsRepository::class)->displayTimezone();
    $at = $session->started_at->copy()->setTimezone($zone)->locale(app()->getLocale());
    // A day of another year with that year, as the list and Details say it.
    $when = (\App\Filament\Support\ConsoleDates::isOtherYear($at) ? 'j M Y, ' : 'j M, ').\App\Filament\Support\Shell::timeFormat();
    $final = $session->finalTranscript;
    $ready = $final?->status === \App\Enums\TranscriptStatus::Completed;
@endphp
<span class="v2-rec-meta">
    <x-el.v2.icon :name="$row['icon']" />
    <span><bdi>{{ $row['line'] }}</bdi></span>
    {{-- Each separator stays with the item after it, so a line never ends in "·". --}}
    <span class="v2-meta-item"><span aria-hidden="true">·</span> <span>{{ \App\Filament\Support\ConsoleDates::format($at, $when, $when) }}</span></span>
    @if ($row['length'] !== '')
        <span class="v2-meta-item"><span aria-hidden="true">·</span> <span class="v2-mono">{{ $row['length'] }}</span></span>
    @endif
    @if ($row['important'])
        <span class="v2-status is-warning" data-important-flag><x-el.v2.icon name="star" :filled="true" />{{ __('Important') }}</span>
    @endif
    {{-- On its way its steps say how far it is (filament.v2.recording-steps), and nothing says it twice. --}}
    @if (($row['way'] ?? null) !== null || $session->status === \App\Enums\SessionStatus::Uploading)
    @elseif ($row['status'] !== null)
        <span @class(['v2-status', 'is-'.$row['status']['tone']])><x-el.v2.icon :name="$row['status']['icon']" />{{ $row['status']['label'] }}</span>
    @elseif ($ready)
        <span class="v2-status is-success"><x-el.v2.icon name="check" />{{ __('Transcribed') }}</span>
    @endif
</span>
