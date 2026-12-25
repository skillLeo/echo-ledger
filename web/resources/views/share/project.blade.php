@extends('share.layout')

@section('title', $project->name)

@section('content')
    @php($zone = app(\App\Services\SettingsRepository::class)->displayTimezone())
    <div class="card">
        <h1 dir="auto">{{ $project->name }}</h1>
        <p class="facts">
            {{ trans_choice(':count recording|:count recordings', $sessions->count(), ['count' => $sessions->count()]) }}
            @if ($expiresAt) · {{ __('link expires :date', ['date' => \App\Filament\Support\ConsoleDates::format($expiresAt->copy()->setTimezone($zone), 'j M Y, H:i T', 'j F Y، H:i T')]) }} @endif
        </p>
        @if ($sessions->isEmpty())
            <p class="muted">{{ __('There are no recordings in this project yet.') }}</p>
        @else
            <ul class="list">
                @foreach ($sessions as $session)
                    <li>
                        <a href="{{ url('/p/'.$token.'/'.$session->id) }}" dir="auto">{{ $session->outsideTitle() }}</a>
                        <span class="muted">
                            {{ \App\Filament\Support\ConsoleDates::format($session->started_at->copy()->setTimezone($zone), 'j M Y, H:i', 'j F Y، H:i') }}
                            @if ($session->duration_ms) · {{ \App\Services\TranscriptExporter::clock($session->duration_ms) }} @endif
                            @if ($session->client_id !== $project->id && isset($folders[$session->client_id])) · {{ $folders[$session->client_id] }} @endif
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>
@endsection
