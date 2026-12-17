{{--
    Interview coach (since PR-H01): Live Assist, the interview and meeting coach, in three steps (prepare, practise,
    get help live), the honest-use note right under the opening, what each plan gives (Admin › Plans) and the
    questions people ask first. English and Urdu.
--}}
@extends('site.layout')

@section('title', __('Interview coach').' · '.\App\Support\Brand::name())
@section('languages', 'en ur')

@php
    $signUp = route('sign-up');
@endphp

@section('content')
    @include('site.partials.page-style')
    @push('head')
        <style>
            .coach .eyebrow { margin: 24px 0 0; color: var(--accent); font-size: 15px; font-weight: 600; }
            .coach h1 { margin-top: 6px; }
            .coach .lead { max-width: 640px; }
            .coach .actions { display: flex; flex-wrap: wrap; gap: 12px; margin: 0 0 28px; }
            .coach .rules { display: flex; gap: 12px; align-items: flex-start; margin: 0 0 8px; padding: 16px 18px; border: 1px solid var(--line); border-inline-start: 4px solid #F5A623; border-radius: 14px; background: var(--card); }
            .coach .rules strong { display: block; color: var(--text); }
            .coach .rules span { color: var(--muted); font-size: 15px; }
            .coach .rules svg { flex: none; width: 20px; height: 20px; margin-top: 3px; color: #B7791F; }
            .coach .three { display: grid; gap: 12px; grid-template-columns: 1fr; margin: 0; padding: 0; list-style: none; counter-reset: step; }
            @media (min-width: 760px) { .coach .three { grid-template-columns: repeat(3, 1fr); } }
            .coach .three li { position: relative; margin: 0; padding: 18px 18px 18px 18px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
            .coach .three li::before { counter-increment: step; content: counter(step); display: inline-block; width: 26px; height: 26px; margin-bottom: 10px; border-radius: 999px; background: var(--accent-soft); color: var(--accent); font-size: 14px; font-weight: 600; line-height: 26px; text-align: center; }
            .coach .three h3 { margin: 0 0 6px; font-size: 17px; }
            .coach .three p { margin: 0; color: var(--muted); font-size: 15px; }
            .coach .plans { width: 100%; border-collapse: collapse; border: 1px solid var(--line); border-radius: 14px; background: var(--card); overflow: hidden; font-size: 15px; }
            .coach .plans th, .coach .plans td { padding: 11px 14px; border-bottom: 1px solid var(--line); text-align: start; vertical-align: top; }
            .coach .plans tbody tr:last-child th, .coach .plans tbody tr:last-child td { border-bottom: 0; }
            .coach .plans thead th { color: var(--muted); font-weight: 500; font-size: 14px; }
            .coach .plans td { font-variant-numeric: tabular-nums; }
            .coach .table-wrap { overflow-x: auto; border-radius: 14px; }
            .coach details { border-bottom: 1px solid var(--line); }
            .coach details:first-of-type { border-top: 1px solid var(--line); }
            .coach summary { padding: 14px 0; cursor: pointer; font-weight: 600; }
            .coach details p { margin: 0 0 14px; color: var(--muted); }
            @media (max-width: 560px) { .coach .plans th, .coach .plans td { padding: 10px 8px; } }
        </style>
    @endpush
    <div class="page coach">
        <p class="eyebrow">{{ __('Live Assist') }}</p>
        <h1>{{ __('Your interview and meeting coach') }}</h1>
        <p class="lead">{{ __('Prepare for an interview or an important call, practise out loud, and get short suggestions on your screen while you talk.') }}</p>
        <p class="actions">
            <a class="button" href="{{ $signUp }}">{{ __('Practise an interview free') }}</a>
            @if ($pricing)<a class="button secondary" href="{{ route('site.pricing') }}">{{ __('See prices') }}</a>@endif
        </p>

        <p class="rules" role="note" data-honest-use>
            <svg viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M8.485 2.495c.673-1.167 2.357-1.167 3.03 0l6.28 10.875c.673 1.167-.17 2.625-1.516 2.625H3.72c-1.347 0-2.189-1.458-1.515-2.625L8.485 2.495ZM10 6a.75.75 0 0 1 .75.75v3.5a.75.75 0 0 1-1.5 0v-3.5A.75.75 0 0 1 10 6Zm0 9a1 1 0 1 0 0-2 1 1 0 0 0 0 2Z" clip-rule="evenodd"/></svg>
            <span><strong>{{ __("Some interviews don't allow AI help. Check the rules.") }}</strong>{{ __('Where it is not allowed, use Practice to get ready, and go in on your own.') }}</span>
        </p>

        <h2>{{ __('How it works') }}</h2>
        <ol class="three">
            <li>
                <h3>{{ __('Prepare') }}</h3>
                <p>{{ __('Add the job description, your CV or your notes for the call. Live Assist reads them first, so its suggestions fit you.') }}</p>
            </li>
            <li>
                <h3>{{ __('Practise') }}</h3>
                <p>{{ __('It asks you interview questions and listens to your answers out loud. Afterwards you get a short report on what to say better.') }}</p>
            </li>
            <li>
                <h3>{{ __('Get help live') }}</h3>
                <p>{{ __('During the call it follows what the other side asks and shows a short answer you can put in your own words. The card is private: it is hidden from your screen share.') }}</p>
            </li>
        </ol>

        <h2>{{ __('Where it helps') }}</h2>
        <ul>
            <li>{{ __('Job interviews, where the company allows it, and practice for every other one.') }}</li>
            <li>{{ __('Customer and sales calls: the facts from your notes when you need them.') }}</li>
            <li>{{ __('Your first weeks in a new job: meetings where you want to sound sure.') }}</li>
        </ul>
        <p class="note">{{ __('In the Mac and Windows apps and on Android. Answers in English, with a line in Urdu or Roman Urdu when you want one.') }}</p>

        @if ($plans !== [])
            <h2 id="coach-plans">{{ __('In every plan') }}</h2>
            <div class="table-wrap" role="region" aria-labelledby="coach-plans" tabindex="0">
                <table class="plans">
                    <thead>
                        <tr>
                            <th scope="col">{{ __('Plan') }}</th>
                            <th scope="col">{{ __('Practice') }}</th>
                            <th scope="col">{{ __('Live during calls') }}</th>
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
            <p class="note" style="margin-top: 12px;">{{ __('Interview copilots on their own often cost US$50 or more a month. Here Live Assist is part of the plan, with your calls recorded and written down too.') }}</p>
        @endif

        <h2>{{ __('Questions') }}</h2>
        <details>
            <summary>{{ __('Is it allowed in my interview?') }}</summary>
            <p>{{ __("It depends on the company. Some interviews don't allow AI help, so check the rules first. If it is not allowed, use Practice before the day and go in on your own.") }}</p>
        </details>
        <details>
            <summary>{{ __('Does the other side see it?') }}</summary>
            <p>{{ __('The card is on your own screen and is hidden from your screen share. Live Assist does not join the call and never speaks.') }}</p>
        </details>
        <details>
            <summary>{{ __('Can I try it for free?') }}</summary>
            <p>
                {{ __('Yes. Every account can practise each month at no cost.') }}
                @if ($trial){{ __('New accounts also get Pro free for :days days, with no payment details.', ['days' => \App\Services\Entitlements\Trials::days()]) }}@endif
            </p>
        </details>
        <details>
            <summary>{{ __('Do you use my calls to train AI?') }}</summary>
            <p>{{ __('No. We use your recordings only to give you the service. We never sell them and never use them to train AI.') }} <a href="{{ route('legal.privacy') }}">{{ __('Read the Privacy Policy') }}</a></p>
        </details>

        <p class="actions" style="margin-top: 28px;">
            <a class="button" href="{{ $signUp }}">{{ __('Practise an interview free') }}</a>
        </p>
    </div>
@endsection
