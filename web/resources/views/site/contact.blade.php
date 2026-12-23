{{-- Contact (since v2.1): the support address, WhatsApp and the company's registered address. --}}
@extends('site.layout')

@section('title', __('Contact us').' · '.\App\Support\Brand::name())
@section('description', __('Questions about the app, a plan, a payment or your data: write or message us, and a person from our team answers.'))
@section('languages', 'en ur')

@php
    $email = \App\Support\Company::supportEmail();
@endphp

@section('content')
    @include('site.partials.page-style')
    <div class="page">
        <h1>{{ __('Contact us') }}</h1>
        <p class="lead">{{ __('Questions about the app, a plan, a payment or your data: write or message us, and a person from our team answers.') }}</p>

        <div class="ways">
            <section class="way" aria-labelledby="way-email">
                <h2 id="way-email">{{ __('Email') }}</h2>
                <p class="value"><a href="mailto:{{ $email }}">{{ $email }}</a></p>
                <p>{{ __('For help, payments, refunds and privacy questions.') }}</p>
            </section>
            <section class="way" aria-labelledby="way-whatsapp">
                <h2 id="way-whatsapp">{{ __('WhatsApp') }}</h2>
                <p class="value"><a href="{{ \App\Support\Company::whatsappLink() }}" dir="ltr">{{ \App\Support\Company::whatsapp() }}</a></p>
                <p>{{ __('Message us; we answer on working days.') }}</p>
            </section>
        </div>

        <h2>{{ __('Our address') }}</h2>
        <address class="way address-card">
            <strong>{{ \App\Support\Company::legalName() }}</strong>
            @foreach (\App\Support\Company::address() as $line)
                <span>{{ $line }}</span>
            @endforeach
        </address>

        <h2>{{ __('Already using :name?', ['name' => \App\Support\Brand::name()]) }}</h2>
        <p>{{ __('In the app, open Help and choose Contact support. You can add a report from your phone or computer to the message, which helps us find a problem faster.') }}</p>

        <p class="note">{!! __('About the company: :about. Money back: :refund.', [
            'about' => '<a href="'.e(route('site.about')).'">'.e(__('About')).'</a>',
            'refund' => '<a href="'.e(route('site.refund')).'">'.e(__('Refund policy')).'</a>',
        ]) !!}</p>
    </div>
@endsection
