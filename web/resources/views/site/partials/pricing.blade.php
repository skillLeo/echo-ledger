{{--
    Pricing's content (since v2.1), in the classic site and the new design alike (each styles the pr-* classes): the
    period and currency switches, a card a plan (every currency and period is on the page, the visitor's own shown;
    the switches swap them without a reload, and work as plain links without scripts), the offers, the comparison and
    the questions people ask before they pay.
--}}
@php
    $variant = $currency.'-'.$period;
    $student = (array) config('echoledger.site.student_offer');
    $trial = (array) config('echoledger.site.trial');
    // The trial is on as Admin › Sign-up says (since PR-H06), else as the config says.
    $trialOn = app(\App\Services\Entitlements\Trials::class)->on() && \App\Services\Entitlements\Trials::plan() !== null;
    $trialPlan = \App\Services\Entitlements\Trials::plan()?->key;
    $studentOn = \App\Services\Entitlements\StudentOffer::on();
    $contact = route('site.contact');
    $signUp = route('sign-up');
    $email = \App\Support\Company::supportEmail();
    // US dollar payments by card (Paddle) once they exist; until then a paid plan in dollars starts with a message.
    $cardPayments = (bool) config('echoledger.site.card_payments', false);
    // The settings page's one name, as the console shows it (Plan & billing in the new design).
    $planPage = \App\Filament\Support\ConsoleV2::any() ? __('Plan & billing') : __('Plan & usage');
@endphp
<div class="pr" data-pricing data-currency="{{ $currency }}" data-period="{{ $period }}" @if ($guessed) data-guess="1" @endif>
    <header class="pr-head">
        <h1 class="pr-title">{{ __('Pricing') }}</h1>
        <p class="pr-lead">{{ \App\Support\AssistName::site('Start free. Move up when your calls need more minutes, Call Assistant or a team.') }}</p>
        <div class="pr-switches">
            <div class="pr-seg" role="group" aria-label="{{ __('Billing period') }}">
                <a class="pr-seg-opt" href="{{ request()->fullUrlWithQuery(['period' => 'month']) }}" data-set-period="month" @if ($period === 'month') aria-current="true" @endif>{{ __('Monthly') }}</a>
                <a class="pr-seg-opt" href="{{ request()->fullUrlWithQuery(['period' => 'year']) }}" data-set-period="year" @if ($period === 'year') aria-current="true" @endif>{{ __('Yearly') }}@if ($saving > 0) <span class="pr-save">{{ __('Save up to :saving%', ['saving' => $saving]) }}</span>@endif</a>
            </div>
            <div class="pr-seg" role="group" aria-label="{{ __('Currency') }}">
                <a class="pr-seg-opt" href="{{ request()->fullUrlWithQuery(['currency' => 'pkr']) }}" data-set-currency="pkr" @if ($currency === 'pkr') aria-current="true" @endif>{{ __('Rupees') }}</a>
                <a class="pr-seg-opt" href="{{ request()->fullUrlWithQuery(['currency' => 'usd']) }}" data-set-currency="usd" @if ($currency === 'usd') aria-current="true" @endif>{{ __('US dollars') }}</a>
            </div>
        </div>
    </header>

    @if ($cards === [])
        <p class="pr-lead">{{ __('The plans are not published yet.') }} <a href="{{ $signUp }}">{{ __('Get started') }}</a></p>
    @else
        <div class="pr-cards">
            @foreach ($cards as $card)
                <section class="pr-card{{ $loop->index === 1 ? ' pr-card-main' : '' }}" data-plan="{{ $card['key'] }}" aria-labelledby="plan-{{ $card['key'] }}">
                    <h2 id="plan-{{ $card['key'] }}" class="pr-name">{{ $card['name'] }}</h2>
                    @foreach ($card['prices'] as $key => $price)
                        <div class="pr-price" data-show="{{ $key }}"{{ $key !== $variant ? ' hidden' : '' }}>
                            <p class="pr-amount">{{ $price['amount'] }}</p>
                            @if ($price['per'] !== null)<p class="pr-per">{{ $price['per'] }}</p>@endif
                            @if ($price['note'] !== null)<p class="pr-note">{{ $price['note'] }}</p>@endif
                            {{-- Since PR-H06: the student price under the price. --}}
                            @if (isset($card['student'][$key]))<p class="pr-note pr-student" data-student-price>{{ $card['student'][$key] }}</p>@endif
                        </div>
                    @endforeach
                    @if ($card['description'] !== null)
                        <p class="pr-desc" dir="auto">{{ $card['description'] }}</p>
                    @endif
                    {{-- Each currency's action: a paid plan in US dollars goes to Contact until card payments exist. --}}
                    @foreach (['pkr', 'usd'] as $c)
                        <div class="pr-cta" data-show-currency="{{ $c }}"{{ $c !== $currency ? ' hidden' : '' }}>
                            @if ($card['prices'][$c.'-month']['contact'])
                                <a class="pr-btn pr-btn-quiet" href="{{ $contact }}">{{ __('Contact us') }}</a>
                            @elseif (! $card['free'] && $c === 'usd' && ! $cardPayments)
                                <a class="pr-btn {{ $loop->parent->index === 1 ? 'pr-btn-main' : 'pr-btn-quiet' }}" href="{{ $contact }}">{{ __('Get :plan', ['plan' => $card['name']]) }}</a>
                                <p class="pr-cta-note">{{ __('Write to us and we’ll help you pay.') }}</p>
                            @else
                                <a class="pr-btn {{ $loop->parent->index === 1 ? 'pr-btn-main' : 'pr-btn-quiet' }}" href="{{ $signUp }}">{{ $card['free'] ? __('Start free') : __('Get :plan', ['plan' => $card['name']]) }}</a>
                            @endif
                        </div>
                    @endforeach
                    {{-- Since PR-H06: the free trial, on the trial's plan. --}}
                    @if ($trialOn && $card['key'] === $trialPlan)
                        <p class="pr-trial" data-trial-link><a href="{{ $signUp }}">{{ __('Try it free for :days days', ['days' => (int) ($trial['days'] ?? 7)]) }}</a> <span>{{ __('No card needed') }}</span></p>
                    @endif
                    @if ($card['everything'] !== null)
                        <p class="pr-everything">{{ __('Everything in :plan, plus:', ['plan' => $card['everything']]) }}</p>
                    @endif
                    <ul class="pr-lines">
                        @foreach ($card['lines'] as $line)
                            <li><x-el.v2.icon name="check" />{{ $line }}</li>
                        @endforeach
                    </ul>
                    <ul class="pr-limits" aria-label="{{ __('Limits') }}">
                        @foreach ($card['limits'] as $limit)
                            <li>{{ $limit }}</li>
                        @endforeach
                    </ul>
                </section>
            @endforeach
        </div>

        {{-- Only the offers that are on: one that is off is left out, never "Coming soon". --}}
        @if ($studentOn || $trialOn)
            <section class="pr-offers" aria-label="{{ __('Offers') }}">
                @if ($studentOn)
                    <p class="pr-offer" data-offer="student">
                        <strong>{{ __('Students') }}</strong>
                        <span>{{ __(':percent% off Pro with a university email, if you are 18 or older.', ['percent' => (int) ($student['percent'] ?? 30)]) }}</span>
                        <span class="pr-offer-how">{{ __('Sign up, then add it in Settings › :page.', ['page' => $planPage]) }}</span>
                    </p>
                @endif
                @if ($trialOn)
                    <p class="pr-offer" data-offer="trial">
                        <strong>{{ __('Free trial') }}</strong>
                        <span>{{ __('Try Pro free for :days days. No payment needed.', ['days' => (int) ($trial['days'] ?? 7)]) }}</span>
                        <span class="pr-offer-how">{{ __('It starts when you sign up and ends by itself.') }}</span>
                    </p>
                @endif
            </section>
        @endif

        <section class="pr-section" aria-labelledby="pr-compare-title">
            <h2 id="pr-compare-title" class="pr-h2">{{ __('Compare the plans') }}</h2>
            {{-- --pr-plans: the phone's grid has a column a plan on offer (site.css). --}}
            <div class="pr-table" role="region" aria-labelledby="pr-compare-title" tabindex="0" style="--pr-plans: {{ count($cards) }}">
                {{-- On a phone the new frame shows each row as a grid (site.css), and some browsers then drop a table's roles:
                     they are written out. Each value carries its plan's name, which a phone shows above it, small, as the
                     plans' names are off the screen 28 rows down. --}}
                <table class="pr-compare pr-compare-plans" role="table">
                    <thead role="rowgroup">
                        <tr role="row">
                            <td role="cell"></td>
                            @foreach ($cards as $card)
                                <th scope="col" role="columnheader">{{ $card['name'] }}</th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($comparison as $row)
                            <tr role="row">
                                <th scope="row" role="rowheader">{{ $row['label'] }}</th>
                                @foreach (array_values($row['values']) as $i => $value)
                                    <td role="cell" data-plan-name="{{ array_values($cards)[$i]['name'] ?? '' }}">
                                        @if ($value === true)
                                            <x-el.v2.icon name="check" class="pr-yes" /><span class="sr-only">{{ __('Included') }}</span>
                                        @elseif ($value === false)
                                            <span class="pr-no" aria-hidden="true">—</span><span class="sr-only">{{ __('Not included') }}</span>
                                        @else
                                            <bdi>{{ $value }}</bdi>
                                        @endif
                                    </td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endif

    <section class="pr-section" aria-labelledby="pr-faq-title">
        <h2 id="pr-faq-title" class="pr-h2">{{ __('Questions') }}</h2>
        <div class="pr-faq">
            <details class="pr-faq-item">
                <summary>{{ __('How do I pay?') }}</summary>
                <p>{{ __('Choose a plan in the app, under Settings › :page. In Pakistan, pay from any bank app, JazzCash, Easypaisa, NayaPay or SadaPay; your plan starts once we have confirmed the payment. Card payments in US dollars are on their way: until then, write to us and we will help.', ['page' => $planPage]) }}</p>
            </details>
            @if ($trialOn)
                <details class="pr-faq-item" data-faq="trial">
                    <summary>{{ __('How does the free trial work?') }}</summary>
                    <p>{{ __('Every new account gets Pro free for :days days, once per person, with no payment details. When it ends you are on Free and keep all your recordings. To stay on Pro, choose it in Settings › :page.', ['days' => (int) ($trial['days'] ?? 7), 'page' => $planPage]) }}</p>
                </details>
            @endif
            @if ($studentOn)
                <details class="pr-faq-item" data-faq="student">
                    <summary>{{ __('Who gets the student price?') }}</summary>
                    <p>{{ __('Anyone 18 or older with a university email, like name@university.edu, .edu.pk or .ac.uk. Add it in Settings › :page and open the link we send there. The student price then shows wherever you choose a plan, for :months months.', ['months' => \App\Services\Entitlements\StudentOffer::months(), 'page' => $planPage]) }}</p>
                </details>
            @endif
            <details class="pr-faq-item">
                <summary>{{ __('Does a plan renew by itself?') }}</summary>
                <p>{{ __('No. A plan runs for the month or the year you paid for. When it ends without a new payment, your account goes back to Free.') }}</p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('Can I get my money back?') }}</summary>
                <p>{{ __('Yes. If you ask within :days days of your first payment, we refund it in full.', ['days' => \App\Support\Company::refundDays()]) }} <a href="{{ route('site.refund') }}">{{ __('Read the refund policy') }}</a></p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('What happens to my recordings if I go back to Free?') }}</summary>
                <p>
                    {{ __('Nothing is deleted when a plan ends. From then on Free\'s limits apply.') }}
                    @if ($freeDays !== null)
                        {{ __('On Free, recordings older than :days days move to Trash; we email you 3 days before, and anything you keep forever stays.', ['days' => number_format((int) $freeDays)]) }}
                    @endif
                </p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ \App\Support\AssistName::site('What is Call Assistant?') }}</summary>
                <p>{{ __('Help in interviews and client calls. It follows the call with you and suggests what to say, live during a call or in a practice interview.') }}</p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('How does a team share Business?') }}</summary>
                <p>{{ \App\Support\AssistName::site('One Business plan is for a team. Its transcription minutes are shared by everyone in it; Call Assistant time is each person\'s own. Every recording stays private to the person who made it until they share it.') }}</p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('Which currency do I pay in?') }}</summary>
                <p>{{ __('Prices show in rupees in Pakistan and in US dollars elsewhere. Switch at the top of this page.') }}</p>
            </details>
            <details class="pr-faq-item">
                <summary>{{ __('Do you use my recordings to train AI?') }}</summary>
                <p>{{ __('No. We use your recordings only to give you the service. We never sell them and never use them to train AI.') }} <a href="{{ route('legal.privacy') }}">{{ __('Read the Privacy Policy') }}</a></p>
            </details>
        </div>
        <p class="pr-more">{{ __('Another question?') }} <a href="{{ $contact }}">{{ __('Contact us') }}</a> · <a href="mailto:{{ $email }}">{{ $email }}</a></p>
    </section>
</div>
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
    (() => {
        const root = document.querySelector('[data-pricing]');
        if (!root) return;
        const apply = (remember) => {
            const variant = root.dataset.currency + '-' + root.dataset.period;
            root.querySelectorAll('[data-show]').forEach((el) => { el.hidden = el.dataset.show !== variant; });
            root.querySelectorAll('[data-show-currency]').forEach((el) => { el.hidden = el.dataset.showCurrency !== root.dataset.currency; });
            root.querySelectorAll('[data-set-period]').forEach((a) => a.dataset.setPeriod === root.dataset.period ? a.setAttribute('aria-current', 'true') : a.removeAttribute('aria-current'));
            root.querySelectorAll('[data-set-currency]').forEach((a) => a.dataset.setCurrency === root.dataset.currency ? a.setAttribute('aria-current', 'true') : a.removeAttribute('aria-current'));
            if (remember) {
                const url = new URL(window.location.href);
                url.searchParams.set('period', root.dataset.period);
                url.searchParams.set('currency', root.dataset.currency);
                window.history.replaceState(null, '', url);
            }
        };
        root.addEventListener('click', (event) => {
            const option = event.target.closest('[data-set-period], [data-set-currency]');
            if (!option) return;
            event.preventDefault();
            if (option.dataset.setPeriod) root.dataset.period = option.dataset.setPeriod;
            if (option.dataset.setCurrency) {
                root.dataset.currency = option.dataset.setCurrency;
                document.cookie = '{{ \App\Support\SitePricing::COOKIE }}=' + root.dataset.currency + '; path=/; max-age=31536000; SameSite=Lax';
            }
            apply(true);
        });
        // Nothing told the server where the visitor is: Pakistan's time zone is enough to show rupees.
        if (root.dataset.guess === '1') {
            try {
                if (Intl.DateTimeFormat().resolvedOptions().timeZone === 'Asia/Karachi') {
                    root.dataset.currency = 'pkr';
                    apply(false);
                }
            } catch (e) {}
        }
    })();
</script>
