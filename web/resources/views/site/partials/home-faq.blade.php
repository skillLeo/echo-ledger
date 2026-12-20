{{--
    Home's questions (since v2.1, QA-H06), on the classic site and the new design alike: what it is, Urdu, the price,
    privacy, money back, recording other people and the devices. The pricing page's question style (pr-faq).
--}}
@php
    $name = \App\Support\Brand::name();
    $link = fn (string $route, string $words): string => '<a href="'.e(route($route)).'">'.e($words).'</a>';
    $pricingOn = \App\Support\SitePricing::on(request());
@endphp
<section class="pr-section home-faq" aria-labelledby="home-faq-title">
    <h2 id="home-faq-title" class="pr-h2">{{ __('Questions') }}</h2>
    <div class="pr-faq">
        <details class="pr-faq-item">
            <summary>{{ __('What does :name do?', ['name' => $name]) }}</summary>
            <p>{{ __('It records your calls and meetings on your phone and computer and writes them down as transcripts you can search, share and come back to.') }}</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Does it understand Urdu?') }}</summary>
            <p>{{ __('Yes. It writes down English, Urdu and calls that mix both. On a paid plan you can also read any call in Urdu script, Roman Urdu or English.') }}</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Is it free?') }}</summary>
            <p>{{ __('The Free plan costs nothing and needs no card. Paid plans add more minutes, more Call Assistant time and team features.') }}@if ($pricingOn) {!! $link('site.pricing', __('See the prices')) !!}@endif</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Can I use it in a job interview?') }}</summary>
            <p>{{ __("You decide where you use it. Follow each company's rules. Many people use Practice first, then use the Assistant in their client calls and meetings.") }}</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Who can see my recordings?') }}</summary>
            <p>{{ __('Only you, until you share one. Team owners and our staff don\'t see them.') }} {!! $link('site.security', __('How we keep them safe')) !!}</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Can I get my money back?') }}</summary>
            <p>{{ __('Yes. If you ask within :days days of your first payment, we refund it in full.', ['days' => \App\Support\Company::refundDays()]) }} {!! $link('site.refund', __('Read the refund policy')) !!}</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Can I record other people?') }}</summary>
            <p>{{ __('The law differs by country: in some places everyone on a call must agree. Tell the other people before you record, for example: "I\'m recording this call to take notes."') }}</p>
        </details>
        <details class="pr-faq-item">
            <summary>{{ __('Which devices does it work on?') }}</summary>
            <p>{{ __('Android phones, Windows and Mac computers, and any browser for your library.') }}@if ($hasBuilds ?? true) {!! $link('downloads', __('Get the apps')) !!}@endif</p>
        </details>
    </div>
    <p class="pr-more">{!! __('Something else? :contact.', ['contact' => $link('site.contact', __('Contact us'))]) !!}</p>
</section>
