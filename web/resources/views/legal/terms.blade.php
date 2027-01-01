@extends('site.frame')

@section('title', 'Terms of Service · '.\App\Support\Brand::name())
@section('description', 'The terms for using '.\App\Support\Brand::name().': your account, recording other people, your recordings, plans and payment, refunds and fair use.')

@php
    $company = \App\Support\Company::legalName();
    $email = \App\Support\Company::supportEmail();
    $freeDays = \App\Models\Plan::free()->limit('retention_days');
    $businessMonthlyOnly = ! is_numeric(config('echoledger.site.prices.business.pkr.year')) && ! is_numeric(config('echoledger.site.prices.business.usd.year'));
    // The assistant's name: the new one once the ca_names flag is on for everyone (AssistName::onSite), the old one until then.
    $assist = \App\Support\AssistName::onSite() ? 'Call Assistant' : 'Live Assist';
@endphp

@section('content')
    <div class="legal">
        @include('legal.draft')
        <h1>Terms of Service</h1>
        <p class="muted">Last changed {{ \Illuminate\Support\Carbon::parse('2027-01-02')->format('F j, Y') }}</p>

        <h2>What @brand is</h2>
        <p>@brand keeps a complete record of the conversations that matter in your work: meetings with clients, with your manager or your team, interviews, consultations and voice notes. It records them on your phone or computer, with both sides of the conversation, and turns each one into a written record you can search, share and rely on: a transcript of who said what, readable versions in Roman Urdu, Urdu and English, notes and summaries, next to the recording itself.</p>
        <p>@brand is provided by {{ $company }}, a private limited company registered in Pakistan with the Securities and Exchange Commission of Pakistan (CUIN {{ \App\Support\Company::cuin() }}), whose registered office is at {{ \App\Support\Company::addressLine() }} ("we"). These terms apply to the @brand website, its console and the @brand apps for phone and computer. By making an account or signing in, you agree to them.</p>

        <h2>Your account</h2>
        <ul>
            <li>You must be 18 or older to use @brand.</li>
            <li>Keep your password, sign-in codes and two-step codes to yourself. You are responsible for what is done with your account.</li>
            <li>Tell us at once if you think someone else used it; you can sign out every device under Settings → Devices.</li>
            <li>You can delete your account at any time under Settings → Privacy & data, or on the <a href="{{ route('account.delete') }}">Delete your account</a> page. It is erased 7 days later, with everything only it owns.</li>
        </ul>

        <h2>Recording other people</h2>
        <p>{{ \App\Support\RecordingConsent::TEXT }} You are responsible for having the right to record the people in your calls and meetings and for telling them, as the laws where you and they are require. @brand always shows when it is recording; it does not ask for anyone's consent on your behalf.</p>
        <ul>
            <li>In some places everyone on a call must agree to be recorded, for example in several states of the United States (among them California, Florida, Illinois, Pennsylvania and Washington). In the European Union and the United Kingdom, data-protection law requires that people are told.</li>
            <li>Before you record, tell the other people on the call. A short message is enough, for example: "I'm recording this call to take notes. Tell me if you'd rather I didn't." If someone objects, stop recording, or delete the recording.</li>
            <li>You are responsible for following the rules of every call, meeting and interview you use @brand in, and the law where you and the other people are.</li>
        </ul>

        <h2>Your recordings are yours</h2>
        <ul>
            <li>What you record and upload stays yours. We use it only to provide the service to you: to store it, transcribe it, make the readable versions, notes and summaries you ask for, and show it to the people you choose to share it with.</li>
            <li>Your recordings, transcripts and projects are private to you until you share them, also inside a team workspace: its owners and admins see how many minutes you used and what they cost, never what you recorded.</li>
            <li>We never sell your recordings or transcripts, never use them for advertising, and never show them to anyone you did not share them with. How they are protected is set out in the <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.</li>
            <li>Recordings are kept for the period your plan allows, unless you keep them or delete them sooner.</li>
        </ul>

        <h2>Transcripts, translations and notes</h2>
        <p>Transcripts, translations, readable versions, notes and summaries are produced automatically by speech-recognition and language engines. They are usually accurate but can contain mistakes, especially with unclear audio, strong background noise or several people speaking at once. @brand marks words it is unsure of; check what matters, such as names, figures and decisions, against the recording before you rely on it.</p>

        <h2>Plans and payment</h2>
        <ul>
            <li><strong>Free</strong> costs nothing. <strong>Pro</strong> and <strong>Business</strong> are paid for a month or a year at a time, at the prices on the <a href="{{ route('site.pricing') }}">Pricing</a> page and in the app, in Pakistani rupees, or in US dollars where the Pricing page offers them. Business is one plan for a team: its transcription minutes are shared by the team.@if ($businessMonthlyOnly) Business has no yearly price yet: it is paid a month at a time.@endif</li>
            <li>You request a plan in the app and pay as the app explains (in Pakistan by bank transfer or a mobile wallet). The plan starts once we have confirmed your payment and runs until the date shown under Plan &amp; usage. A plan does not renew by itself: when it ends without a new payment, your account returns to Free.</li>
            <li>Each plan has limits (transcription minutes and {{ $assist }} time a month, devices, storage, people, and how long recordings are kept), shown on the Pricing page and under Plan &amp; usage. If you reach one, the app says so and what you can do. Extra storage can be bought as an add-on where your plan allows it, for the period shown when you buy it.</li>
            <li>When your account returns to Free, nothing is deleted at that moment, and Free's limits apply from then on.@if ($freeDays !== null) On Free, recordings older than {{ number_format((int) $freeDays) }} days move to Trash; we tell you by email 3 days before, and recordings and projects you keep forever are never moved. Recordings in Trash can be restored until Trash is emptied.@endif</li>
            <li>For anything about a payment, write to <a href="mailto:{{ $email }}">{{ $email }}</a>.</li>
        </ul>

        <h2>Refunds</h2>
        <p>If you ask within {{ \App\Support\Company::refundDays() }} days of your first payment for a plan, we refund that payment in full. Later payments are not refunded. How to ask and how long it takes are set out in the <a href="{{ route('site.refund') }}">Refund policy</a>. Where the law where you live gives you more rights, you keep them.</p>

        <h2>Fair use</h2>
        <ul>
            <li>Do not record people where the law does not allow it, and do not use @brand to harass, deceive or spy on anyone.</li>
            <li>Do not upload anything you have no right to, or anything unlawful.</li>
            <li>Do not try to reach other people's data, break the service's security, or overload it.</li>
        </ul>

        <h2>The service</h2>
        <p>We work to keep @brand available, secure and accurate, but it is provided as it is, without a promise that it is always available or free of mistakes. We may improve, change or stop parts of it; when a change affects your data, we tell you first and give you time to export it. To the extent the law allows, we are not liable for indirect losses arising from the use of transcripts or from the service being unavailable.</p>

        <h2>Ending</h2>
        <p>You can stop using @brand and delete your account at any time. We may suspend or close an account that breaks these terms, after telling its owner where we can.</p>

        <h2>Changes and contact</h2>
        <p>When these terms change, the date above changes and signed-in people are told in the app. These terms are governed by the laws of Pakistan. Questions: <a href="mailto:{{ $email }}">{{ $email }}</a>, or write to {{ $company }}, {{ \App\Support\Company::addressLine() }}. Every way to reach us is on the <a href="{{ route('site.contact') }}">Contact</a> page.</p>

        <p class="muted">See also the <a href="{{ route('legal.privacy') }}">Privacy Policy</a>.</p>
    </div>
@endsection
