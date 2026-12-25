@extends('share.layout')

@section('title', $session->outsideTitle())

@section('content')
    @if ($backUrl ?? null)
        <p class="crumbs"><a href="{{ $backUrl }}">← All recordings</a></p>
    @endif
    <div class="card" @if ($languageCode ?? null) lang="{{ $languageCode }}" @endif>{!! array_column($lines, 'check') !== [] ? view('share.check-style')->render() : '' !!}{!! ($languageCode ?? null) === 'ar' ? view('share.arabic-style')->render() : '' !!}
        <h1 dir="auto">{{ $session->outsideTitle() }}</h1>
        <p class="facts">
            {{ $session->started_at->copy()->setTimezone(app(\App\Services\SettingsRepository::class)->displayTimezone())->format('j M Y, H:i T') }}
            @if ($session->duration_ms) · {{ \App\Services\TranscriptExporter::clock($session->duration_ms) }} @endif
            @if ($expiresAt) · link expires {{ $expiresAt->copy()->setTimezone(app(\App\Services\SettingsRepository::class)->displayTimezone())->format('j M Y, H:i T') }} @endif
        </p>
        @if ($audioUrl ?? null)
            <audio controls preload="metadata" src="{{ $audioUrl }}"></audio>
        @endif
        @if ($downloadUrl ?? null)
            <p class="actions"><a class="button" href="{{ $downloadUrl }}" download>Download audio and transcript</a></p>
        @endif
        @if ($transcribing)
            <p class="muted">The transcript is not ready yet. Open this link again later.</p>
        @elseif ($lines === [])
            <p class="muted">No speech was found in this recording.</p>
        @else
            @if ($viewLabel ?? null)
                <p class="muted">{{ $viewLabel }} view, written by AI from the transcript. The transcript itself is unchanged.</p>
            @endif
            @foreach ($lines as $line)
                <p class="line" dir="{{ ($rtlLines ?? false) && \App\Services\TranscriptExporter::isArabicViewLine($line['text']) ? 'rtl' : 'auto' }}"><span class="at">{{ \App\Services\TranscriptExporter::clock($line['start_ms']) }}</span><span class="who spk-{{ $line['channel'] === 2 ? 2 : 1 }}">{{ $line['speaker'] }}</span><span>{!! \App\Services\Views\CheckMarks::html($line, $spokenCode ?? null) !!}</span></p>
            @endforeach
        @endif
    </div>
@endsection
