{{-- About (since v2.1): the company behind the product, its registrations and its city. --}}
@extends('site.layout')

@section('title', __('About').' · '.\App\Support\Brand::name())
@section('description', __(':name is made by :company, a software company in :city, Pakistan.', ['name' => \App\Support\Brand::name(), 'company' => \App\Support\Company::legalName(), 'city' => \App\Support\Company::city()]))
@section('languages', 'en ur')

@section('content')
    @include('site.partials.page-style')
    <div class="page">
        <h1>{{ __('About :name', ['name' => \App\Support\Brand::name()]) }}</h1>
        <p class="lead">{{ __(':name is made by :company, a software company in :city, Pakistan.', [
            'name' => \App\Support\Brand::name(),
            'company' => \App\Support\Company::legalName(),
            'city' => \App\Support\Company::city(),
        ]) }}</p>

        <p>{{ __('We build :name for people whose work happens in conversations: calls with customers, meetings with a team, interviews and classes. It writes down what was said, in English, Urdu or Roman Urdu, so you can search it, share it and come back to it.', ['name' => \App\Support\Brand::name()]) }}</p>
        <p>{{ __('Your recordings are yours. They are private until you share them, we never sell them, and you can export or delete everything at any time.') }}</p>

        <h2>{{ __('The company') }}</h2>
        <dl class="facts">
            <dt>{{ __('Legal name') }}</dt>
            <dd>{{ \App\Support\Company::legalName() }}</dd>
            <dt>{{ __('Company type') }}</dt>
            <dd>{{ __('Private limited company, single member') }}</dd>
            <dt>{{ __('Registration') }}</dt>
            <dd>{{ __('Securities and Exchange Commission of Pakistan (SECP), CUIN :cuin, incorporated :date', ['cuin' => \App\Support\Company::cuin(), 'date' => \App\Support\Company::incorporated()]) }}</dd>
            <dt>{{ __('National Tax Number (NTN)') }}</dt>
            <dd>{{ \App\Support\Company::ntn() }}</dd>
            <dt>{{ __('Pakistan Software Export Board (PSEB)') }}</dt>
            <dd>{{ \App\Support\Company::pseb() }}</dd>
            <dt>{{ __('City') }}</dt>
            <dd>{{ __(':city, Punjab, Pakistan', ['city' => \App\Support\Company::city()]) }}</dd>
            <dt>{{ __('Registered address') }}</dt>
            <dd>{{ \App\Support\Company::addressLine() }}</dd>
        </dl>

        <h2>{{ __('Talk to us') }}</h2>
        <p>{!! __('Write to :email or see every way to reach us on :contact.', [
            'email' => '<a href="mailto:'.e(\App\Support\Company::supportEmail()).'">'.e(\App\Support\Company::supportEmail()).'</a>',
            'contact' => '<a href="'.e(route('site.contact')).'">'.e(__('Contact us')).'</a>',
        ]) !!}</p>
    </div>
@endsection
