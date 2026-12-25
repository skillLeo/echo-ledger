{{-- The refund policy (since v2.1): 14 days on the first payment, how to ask, how long it takes. --}}
@extends('site.frame')

@section('title', __('Refund policy').' · '.\App\Support\Brand::name())
@section('description', __('If a paid plan is not right for you, ask within :days days of your first payment and we refund it in full.', ['days' => \App\Support\Company::refundDays()]))
@section('languages', 'en ur')

@php
    $days = \App\Support\Company::refundDays();
    $email = \App\Support\Company::supportEmail();
@endphp

@section('content')
    @include('site.partials.page-style')
    <div class="page">
        <h1>{{ __('Refund policy') }}</h1>
        {{-- The day the policy's own text last changed: set it with every change of the text, as on the Terms. --}}
        <p class="muted">{{ __('Last changed :date', ['date' => \Illuminate\Support\Carbon::parse('2026-12-18')->locale(app()->getLocale())->isoFormat('LL')]) }}</p>
        <p class="lead">{{ __('If a paid plan is not right for you, ask within :days days of your first payment and we refund it in full.', ['days' => $days]) }}</p>

        <p class="callout"><strong>{{ __(':days days on your first payment.', ['days' => $days]) }}</strong> {{ __('A short message is enough.') }}</p>

        <h2>{{ __('What is refunded') }}</h2>
        <ul>
            <li>{{ __('The first payment for a plan on your account, monthly or yearly, in full, when you ask within :days days of paying.', ['days' => $days]) }}</li>
            <li>{{ __('Later payments are not refunded. A plan never renews by itself, so you can stop at any time by not paying for the next month or year.') }}</li>
            <li>{{ __('Where the law where you live gives you more rights, you keep them.') }}</li>
        </ul>

        <h2>{{ __('How to ask') }}</h2>
        <ol class="steps">
            <li>{!! __('Write to :email from the email address of your account, or message us on WhatsApp at :whatsapp.', [
                'email' => '<a href="mailto:'.e($email).'">'.e($email).'</a>',
                'whatsapp' => '<a href="'.e(\App\Support\Company::whatsappLink()).'" dir="ltr">'.e(\App\Support\Company::whatsapp()).'</a>',
            ]) !!}</li>
            <li>{{ __('Give the payment\'s reference code (in the app, under Settings › :page) and the account the money should go back to.', ['page' => \App\Filament\Support\ConsoleV2::any() ? __('Plan & billing') : __('Plan & usage')]) }}</li>
            <li>{{ __('We confirm by email when the refund is on its way.') }}</li>
        </ol>

        <h2>{{ __('How long it takes') }}</h2>
        <ul>
            <li>{{ __('We answer within 2 working days.') }}</li>
            <li>{{ __('We send the money within 7 working days of confirming the refund, back to the bank account or wallet it came from (bank transfer, JazzCash, Easypaisa, NayaPay or SadaPay). Your bank may take a few more days to show it.') }}</li>
        </ul>

        <h2>{{ __('Your account after a refund') }}</h2>
        <p>{{ __('The plan ends on the day we refund it and your account goes back to Free. Your recordings stay; Free\'s limits apply from then on.') }}</p>

        <p class="note">{!! __('See also the :terms and the :pricing page.', [
            'terms' => '<a href="'.e(route('legal.terms')).'">'.e(__('Terms of Service')).'</a>',
            'pricing' => '<a href="'.e(route('site.pricing')).'">'.e(__('Pricing')).'</a>',
        ]) !!}</p>
    </div>
@endsection
