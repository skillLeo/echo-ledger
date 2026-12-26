{{-- After an answer: everybody said yes, or what stands there now and how to change it. --}}
<main class="done">
    <div class="ring{{ $answered === 'yes' || $isAgreed ? ' good' : '' }}" aria-hidden="true">@include('agreement.after.icon', ['icon' => $answered === 'yes' || $isAgreed ? 'checks' : 'check'])</div>
    <h1 @class(['good' => $isAgreed])>{{ $say($isAgreed ? 'agreed' : ($answered === 'yes' ? 'has_yes' : 'has_answer')) }}</h1>
    @unless ($isAgreed)
        <p class="lead">{{ $say($answered === 'yes' ? 'waits' : 'nothing_agreed') }}</p>
    @endunless
    @foreach ($standing as $sentence)
        <p class="{{ $isAgreed && $loop->first ? 'lead' : 't2' }}">{{ $sentence }}</p>
    @endforeach
    @if (($steps = $look->steps()) !== [])
        <section class="group next">
            <h2 class="h2">{{ $say('next_steps') }}</h2>
            <ul>
                @foreach ($steps as $one)
                    <li><i class="dot" aria-hidden="true"></i><span class="says">{{ $one['says'] }}</span>@if ($one['day'] !== '')<span class="s">{{ $one['day'] }}</span>@endif</li>
                @endforeach
            </ul>
        </section>
    @endif
    <div class="more">
        @if ($look->days() !== [])
            <a class="btn main" href="{{ $address.'/copy?'.http_build_query(['as' => 'calendar', 'lang' => $language]) }}">@include('agreement.after.icon', ['icon' => 'day'])<span>{{ $say('calendar') }}</span></a>
        @endif
        <a class="btn" href="{{ $address.'/copy' }}" download>@include('agreement.after.icon', ['icon' => 'save'])<span>{{ $say('copy') }}</span></a>
        <a class="btn" href="{{ $here(['lang' => $language]) }}">{{ $say('open') }}</a>
        @if ($answers && in_array($answered, ['no', 'changes'], true))
            <form method="post" action="{{ $here(['lang' => $language]) }}">
                <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
                <input type="hidden" name="code" value="{{ $code }}">
                <input type="hidden" name="last" value="{{ $last }}">
                <button class="btn" name="answer" value="back">{{ $say('take_back') }}</button>
            </form>
        @endif
    </div>
    <p class="t2 grow">{{ $say('grow') }} <a href="{{ App\Support\ServerNames::onMain(fn (): string => url('/')) }}">{{ $say('grow_link') }}</a></p>
</main>
