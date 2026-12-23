{{--
    Call Assistant (since PR-H01; the page keeps its /interview-coach address): help in interviews and client calls, in
    three steps (prepare, practise, get help live), what each plan gives (Admin › Plans) and the questions people ask
    first, with whether it may be used in a job interview. English and Urdu.
    Since launch (2.3) in the new site's frame and values (site.v2.layout, resources/css/v2/site.css) for every visitor:
    the card on a call at the top, in the visitor's language and light or dark as their system is, and the three steps
    as rows rather than numbered cards.
--}}
@extends('site.v2.layout')

@section('title', \App\Support\AssistName::site('Call Assistant: help in interviews and client calls').' · '.\App\Support\Brand::name())
@section('description', __('Prepare for an interview or a client call, practise out loud, and get short suggestions on your screen while you talk.'))
@section('languages', 'en ur')

@php
    $signUp = route('sign-up');
    $keep = \App\Support\WebsiteV2::keep(request());
    // The card as it looks on a client call (docs/design/screens/desktop/assist, card-<language>-<theme>-answer), the
    // visitor's language, as tall as its answer (the window follows the card); its height at the width it shows, so
    // nothing moves as it loads.
    $cardLanguage = app()->isLocale('ur') ? 'ur' : 'en';
    $card = fn (string $theme): string => asset('images/site/call-card-'.$cardLanguage.'-'.$theme.'.webp');
    $cardHeight = $cardLanguage === 'ur' ? 284 : 255;
@endphp

@section('content')
    <section class="s-coach-hero" aria-labelledby="s-coach-title">
        <div>
            <h1 id="s-coach-title" class="s-display">{{ \App\Support\AssistName::site('Call Assistant: help in interviews and client calls') }}</h1>
            <p class="s-lead">{{ __('Prepare for an interview or a client call, practise out loud, and get short suggestions on your screen while you talk.') }}</p>
            <p class="s-actions">
                <a class="s-btn s-btn-primary" href="{{ $signUp }}">{{ __('Practise an interview free') }}</a>
                @if ($pricing)<a class="s-btn s-btn-secondary" href="{{ route('site.pricing', $keep) }}">{{ __('See prices') }}</a>@endif
            </p>
        </div>
        <picture class="s-coach-shot" data-coach-card>
            <source media="(prefers-color-scheme: dark)" srcset="{{ $card('dark') }}">
            <img src="{{ $card('light') }}" width="544" height="{{ $cardHeight }}" fetchpriority="high"
                alt="{{ \App\Support\AssistName::site('The Call Assistant card on a client call: the question just asked, and a short answer to put in your own words.') }}">
        </picture>
    </section>

    <section class="pr-section" aria-labelledby="s-coach-how">
        <h2 id="s-coach-how" class="pr-h2">{{ __('How it works') }}</h2>
        <div class="s-points">
            @foreach ([
                ['file', __('Prepare'), \App\Support\AssistName::site('Add the job description, your CV or your notes for the call. Call Assistant reads them first, so its suggestions fit you.')],
                ['mic', __('Practise'), __('It asks you interview questions and listens to your answers out loud. Afterwards you get a short report on what to say better.')],
                ['headset', __('Get help live'), __('During the call it follows what the other side asks and shows a short answer you can put in your own words.')],
            ] as [$icon, $title, $text])
                <div class="s-point">
                    <x-el.v2.icon :name="$icon" class="s-point-icon" />
                    <h3 class="s-point-title">{{ $title }}</h3>
                    <p class="s-point-text">{{ $text }}</p>
                </div>
            @endforeach
        </div>
    </section>

    <section class="pr-section" aria-labelledby="s-coach-where">
        <h2 id="s-coach-where" class="pr-h2">{{ __('Where it helps') }}</h2>
        <ul class="s-list s-coach-where">
            @foreach ([
                'Job interviews, where the company allows it, and practice for every other one.',
                'Customer and sales calls: the facts from your notes when you need them.',
                'Your first weeks in a new job: meetings where you want to sound sure.',
            ] as $line)
                <li><x-el.v2.icon name="check" />{{ __($line) }}</li>
            @endforeach
        </ul>
        <p class="s-note">{{ __('In the Mac and Windows apps and on Android. Answers in English, with a line in Urdu or Roman Urdu when you want one.') }}</p>
    </section>

    @if ($plans !== [])
        <section class="pr-section" aria-labelledby="coach-plans">
            <h2 id="coach-plans" class="pr-h2">{{ __('In every plan') }}</h2>
            <div class="pr-table" role="region" aria-labelledby="coach-plans" tabindex="0">
                <table class="pr-compare s-coach-plans">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Plan') }}</th>
                            <th scope="col">{{ __('Practice') }}</th>
                            <th scope="col">{{ \App\Support\AssistName::site('Call Assistant during calls') }}</th>
                            <th scope="col">{{ __('Price') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($plans as $plan)
                            <tr data-coach-plan="{{ $plan['key'] }}">
                                <th scope="row">{{ $plan['name'] }}</th>
                                <td>{{ $plan['practice'] ?? '—' }}</td>
                                <td>{{ $plan['live'] ?? '—' }}</td>
                                <td>@if ($plan['free']){{ __('Free') }}@else<bdi>{{ $plan['pkr'] }}</bdi> · <bdi>{{ $plan['usd'] }}</bdi>@endif</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="s-note">{{ \App\Support\AssistName::site('Meeting assistants on their own often cost US$50 or more a month. Here Call Assistant is part of the plan, with your calls recorded and written down too.') }}</p>
        </section>
    @endif

    <section class="pr-section" aria-labelledby="s-coach-questions">
        <h2 id="s-coach-questions" class="pr-h2">{{ __('Questions') }}</h2>
        <div class="pr-faq">
            <details class="pr-faq-item">
                <summary>{{ __('Can I use it in a job interview?') }}</summary>
                <p>{{ __("Use it only where it's allowed: follow each company's rules. Many people use Practice to get ready, then use the Assistant in their client calls and meetings.") }}</p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('Can I try it for free?') }}</summary>
                <p>
                    {{ __('Yes. Every account can practise each month at no cost.') }}
                    @if ($trial){{ __('New accounts also get Pro free for :days days, with no payment details.', ['days' => \App\Services\Entitlements\Trials::days()]) }}@endif
                </p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('Do you use my calls to train AI?') }}</summary>
                <p>{{ __('No. We use your recordings only to give you the service. We never sell them and never use them to train AI.') }} <a class="s-link" href="{{ route('legal.privacy') }}">{{ __('Read the Privacy Policy') }}</a></p>
            </details>
        </div>
    </section>

    <p class="s-actions s-coach-end">
        <a class="s-btn s-btn-primary" href="{{ $signUp }}">{{ __('Practise an interview free') }}</a>
    </p>
@endsection
