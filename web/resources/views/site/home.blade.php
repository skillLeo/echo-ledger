@extends('site.layout')

@section('title', \App\Support\Brand::name().' · calls and meetings, written down')

@section('content')
    <section>
        <h1>Your calls and meetings, written down word for word.</h1>
        <p class="muted" style="max-width: 640px; font-size: 18px;">
            @brand records calls and meetings on your phone and computer, both sides of the conversation, and turns
            them into accurate transcripts, in English, Urdu and Roman Urdu. Everything is kept in projects you can
            search, share with your team, and open in Claude or ChatGPT.
        </p>
        <p style="display: flex; gap: 12px; flex-wrap: wrap;">
            <a class="button" href="{{ url('/app') }}">Sign in</a>
            @if ($hasBuilds)
                <a class="button secondary" href="{{ route('downloads') }}">Get the apps</a>
            @endif
        </p>
    </section>

    {{-- Since PR-H01: the interview and meeting coach, right under the opening. --}}
    @push('head')
        <style>
            .home-coach { display: grid; gap: 20px; margin-top: 32px; padding: 24px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
            @media (min-width: 760px) { .home-coach { grid-template-columns: 1.1fr 1fr; align-items: center; } }
            .home-coach .eyebrow { margin: 0 0 4px; color: var(--accent); font-size: 15px; font-weight: 600; }
            .home-coach h2 { margin: 0 0 8px; font-size: 24px; line-height: 1.25; }
            .home-coach p { margin: 0 0 12px; }
            .home-coach .rules { margin: 0 0 16px; padding-inline-start: 12px; border-inline-start: 3px solid #F5A623; color: var(--muted); font-size: 15px; }
            .home-coach ol { display: flex; flex-direction: column; gap: 10px; margin: 0; padding: 0; list-style: none; counter-reset: coach; }
            .home-coach li { display: flex; gap: 12px; align-items: baseline; padding: 12px 14px; border-radius: 12px; background: var(--accent-soft); }
            .home-coach li::before { counter-increment: coach; content: counter(coach); flex: none; width: 24px; height: 24px; border-radius: 999px; background: var(--card); color: var(--accent); font-size: 13px; font-weight: 600; line-height: 24px; text-align: center; }
            .home-coach li strong { display: block; }
            .home-coach li span { color: var(--muted); font-size: 15px; }
        </style>
    @endpush
    <section class="home-coach" aria-labelledby="home-coach-title" data-home-coach>
        <div>
            <p class="eyebrow">{{ __('Live Assist') }}</p>
            <h2 id="home-coach-title">{{ __('Your interview and meeting coach') }}</h2>
            <p class="muted">{{ __('Prepare for an interview or an important call, practise out loud, and get short suggestions on your screen while you talk.') }}</p>
            <p class="rules">{{ __("Some interviews don't allow AI help. Check the rules.") }}</p>
            <a class="button" href="{{ route('site.interview-coach') }}">{{ __('See how it works') }}</a>
        </div>
        <ol aria-label="{{ __('How it works') }}">
            <li><div><strong>{{ __('Prepare') }}</strong><span>{{ __('The job description, your CV, your notes.') }}</span></div></li>
            <li><div><strong>{{ __('Practise') }}</strong><span>{{ __('Real questions, out loud, with a report after.') }}</span></div></li>
            <li><div><strong>{{ __('Get help live') }}</strong><span>{{ __('A short answer on your screen, hidden from your screen share.') }}</span></div></li>
        </ol>
    </section>

    <section class="grid" style="margin-top: 32px;" aria-label="What it does">
        <div class="card">
            <h2>Calls that don't disturb you</h2>
            <p class="muted">Recording starts when the call is answered. Unanswered and very short calls are skipped by themselves, with nothing to tap afterwards.</p>
        </div>
        <div class="card">
            <h2>Urdu, accurately</h2>
            <p class="muted">Urdu and mixed calls wait for the most accurate engine, and the Roman Urdu view keeps every word.</p>
        </div>
        <div class="card">
            <h2>Projects and sharing</h2>
            <p class="muted">Recordings file themselves into projects by contact, meeting title or app. Share a recording or a whole project with a link, a password, or only the people you name.</p>
        </div>
        <div class="card">
            <h2>What was on the screen</h2>
            <p class="muted">During a meeting the computer app keeps what was on the shared screen, linked to the moment it was talked about.</p>
        </div>
    </section>

    <section class="card" style="margin-top: 32px;">
        <h2>Ask about a recording, in your own AI</h2>
        <p class="muted" style="margin: 0;">Connect @brand to Claude or ChatGPT and ask about any call or project, with the transcript and the screens it had.</p>
    </section>
@endsection
