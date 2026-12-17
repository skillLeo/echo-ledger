{{-- Home (classic site): what it does, Get started, Pricing and the apps, the four points, Ask, and questions. English or Urdu. --}}
@extends('site.layout')

@section('title', \App\Support\Brand::name().' · '.__('calls and meetings, written down'))
@section('languages', 'en ur')

@push('head')
    <style>
        .pr-section { margin-top: 48px; }
        .pr-h2 { margin: 0 0 16px; font-size: 24px; }
        .pr-faq { border-top: 1px solid var(--line); }
        .pr-faq-item { border-bottom: 1px solid var(--line); }
        .pr-faq-item summary { display: flex; justify-content: space-between; gap: 16px; padding: 16px 0; cursor: pointer; font-weight: 600; list-style: none; }
        .pr-faq-item summary::-webkit-details-marker { display: none; }
        .pr-faq-item summary::after { content: '+'; color: var(--muted); font-weight: 400; }
        .pr-faq-item[open] summary::after { content: '−'; }
        .pr-faq-item p { max-width: 680px; margin: 0 0 18px; color: var(--muted); }
        .pr-more { margin: 20px 0 0; color: var(--muted); }
    </style>
@endpush

@section('content')
    <section>
        <h1>{{ __('Your calls and meetings, written down word for word.') }}</h1>
        <p class="muted" style="max-width: 640px; font-size: 18px;">
            {{ __(':name records calls and meetings on your phone and computer, both sides of the conversation, and turns them into accurate transcripts, in English, Urdu and Roman Urdu. Everything is kept in projects you can search, share with your team, and open in Claude or ChatGPT.', ['name' => \App\Support\Brand::name()]) }}
        </p>
        <p style="display: flex; gap: 12px; flex-wrap: wrap;">
            <a class="button" href="{{ route('sign-up') }}">{{ __('Get started free') }}</a>
            @if (\App\Support\SitePricing::on(request()))
                <a class="button secondary" href="{{ route('site.pricing') }}">{{ __('See pricing') }}</a>
            @endif
            @if ($hasBuilds)
                <a class="button secondary" href="{{ route('downloads') }}">{{ __('Get the apps') }}</a>
            @endif
        </p>
    </section>

    <section class="grid" style="margin-top: 32px;" aria-label="{{ __('What it does') }}">
        <div class="card">
            <h2>{{ __('Calls that don\'t disturb you') }}</h2>
            <p class="muted">{{ __('Recording starts when the call is answered. Unanswered and very short calls are skipped by themselves, with nothing to tap afterwards.') }}</p>
        </div>
        <div class="card">
            <h2>{{ __('Urdu, accurately') }}</h2>
            <p class="muted">{{ __('Urdu and mixed calls wait for the most accurate engine, and the Roman Urdu view keeps every word.') }}</p>
        </div>
        <div class="card">
            <h2>{{ __('Projects and sharing') }}</h2>
            <p class="muted">{{ __('Recordings file themselves into projects by contact, meeting title or app. Share a recording or a whole project with a link, a password, or only the people you name.') }}</p>
        </div>
        <div class="card">
            <h2>{{ __('What was on the screen') }}</h2>
            <p class="muted">{{ __('During a meeting the computer app keeps what was on the shared screen, linked to the moment it was talked about.') }}</p>
        </div>
    </section>

    <section class="card" style="margin-top: 32px;">
        <h2>{{ __('Ask about a recording, in your own AI') }}</h2>
        <p class="muted" style="margin: 0;">{{ __('Connect :name to Claude or ChatGPT and ask about any call or project, with the transcript and the screens it had.', ['name' => \App\Support\Brand::name()]) }}</p>
    </section>

    @include('site.partials.home-faq')
@endsection
