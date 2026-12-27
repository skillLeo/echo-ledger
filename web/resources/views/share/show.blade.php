@extends('share.layout')

@section('title', $session->outsideTitle())

@section('content')
    {{-- Dates in the page's language: English as always ("24 Oct 2026, 09:00 UTC"), Urdu with its month names. --}}
    @php($zone = app(\App\Services\SettingsRepository::class)->displayTimezone())
    @if ($backUrl ?? null)
        {{-- Back points the way the page reads: left in English, right in Urdu. --}}
        <p class="crumbs"><a href="{{ $backUrl }}">{{ \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale()) ? '→' : '←' }} {{ __('All recordings') }}</a></p>
    @endif
    <div class="card" @if ($languageCode ?? null) lang="{{ $languageCode }}" @endif>{!! array_column($lines, 'check') !== [] ? view('share.check-style')->render() : '' !!}
        <h1 dir="auto">{{ $session->outsideTitle() }}</h1>
        {{-- Each fact on its own (bdi): in Urdu the time zone after a time stays with it, not with the length after it. --}}
        <p class="facts">
            <bdi>{{ \App\Filament\Support\ConsoleDates::format($session->started_at->copy()->setTimezone($zone), 'j M Y, H:i T', 'j F Y، H:i T') }}</bdi>
            @if ($session->duration_ms) · <bdi>{{ \App\Services\TranscriptExporter::clock($session->duration_ms) }}</bdi> @endif
            @if ($expiresAt) · <bdi>{{ __('link expires :date', ['date' => \App\Filament\Support\ConsoleDates::format($expiresAt->copy()->setTimezone($zone), 'j M Y, H:i T', 'j F Y، H:i T')]) }}</bdi> @endif
        </p>
        @if ($audioUrl ?? null)
            <audio controls preload="metadata" src="{{ $audioUrl }}"></audio>
        @endif
        @if ($downloadUrl ?? null)
            <p class="actions"><a class="button" href="{{ $downloadUrl }}" download>{{ __('Download audio and transcript') }}</a></p>
        @endif
        @if ($transcribing)
            <p class="muted">{{ __('The transcript is not ready yet. Open this link again later.') }}</p>
        @elseif ($lines === [])
            <p class="muted">{{ __('No speech was found in this recording.') }}</p>
        @else
            @if ($viewLabel ?? null)
                <p class="muted">{{ __(':view view, written by AI from the transcript. The transcript itself is unchanged.', ['view' => $viewLabel]) }}</p>
            @endif
            @foreach ($lines as $line)
                <p class="line" dir="{{ ($rtlLines ?? false) && \App\Services\TranscriptExporter::isArabicViewLine($line['text']) ? 'rtl' : 'auto' }}"><span class="at">{{ \App\Services\TranscriptExporter::clock($line['start_ms']) }}</span> <span class="who spk-{{ $line['channel'] === 2 ? 2 : 1 }}">{{ $line['speaker'] }}</span> <span>{!! \App\Services\Views\CheckMarks::html($line, $spokenCode ?? null) !!}</span></p>
            @endforeach
        @endif
    </div>
@endsection
