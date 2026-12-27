{{--
    A page after a call as the other person sees it (App\Http\Controllers\AgreementPageController, Agreed\PageLook): the page to
    read, one last look before a yes, a no with its reason, the changes they collect, and what comes after. Every step is a
    page of its own from the server, whole without a script; the few lines of script only say that it was really on a screen, and
    keep a button above an iPhone's keyboard. Opening any of them saves nothing. Pictures 44 to 47, 49, 50, 54, 55 and 57 of the design.
    All words of the page are printed escaped.
--}}
@php
    $here = fn (array $query): string => $address.'?'.http_build_query($query);
    $now = ['seen' => $seen] + ($pick === [] ? [] : ['pick' => $pick]);
    $turn = fn (string $to): string => $here(['lang' => $to] + $now + ($step === 'ask' ? [] : ['step' => $step]));
    $back = $here(['lang' => $language] + $now);
    // An agreement is signed on a sheet of its own (Signing\OtherSigns), and never with a yes.
    $maySign = $toSign && $answers && $step === 'ask' && App\Services\Madad\Signing\OtherSigns::behind(basename($address))?->may() === true;
    $isSheet = in_array($step, ['yes', 'no', 'line', 'question'], true);
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.after.head')
<body>
@if ($isSheet)
    <div class="behind" aria-hidden="true"><div class="page">@include('agreement.after.top', ['isDrawn' => true])<main>@include('agreement.after.lines', ['isDrawn' => true])</main></div></div><!-- /behind -->
    <div class="over"><main class="sheet"><i class="grab" aria-hidden="true"></i>@include('agreement.after.'.$step)</main></div>
@else
    <div class="page">
        @if ($step === 'change')
            <form id="edit" method="post" action="{{ $here(['lang' => $language]) }}">@include('agreement.after.kept')</form>
        @endif
        @include('agreement.after.top', ['isDrawn' => false])
        @if ($step === 'done')
            @include('agreement.after.done')
        @elseif ($step === 'change')
            @include('agreement.after.change')
        @else
            <main>
                @include('agreement.after.lines', ['isDrawn' => false])
            </main>
            @if ($answers)
                <form class="bar" id="go" method="get" action="{{ $address }}">
                    @if ($maySign)
                        <a class="btn main" href="{{ $address.'/sign?'.http_build_query(['lang' => $language, 'seen' => $seen]) }}">@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ App\Services\Madad\Signing\SignWords::say($language, 'sign') }}</span></a>
                    @endif
                    @if ($mayYes)
                        <button class="btn main" name="step" value="yes">@include('agreement.after.icon', ['icon' => 'checks'])<span>{{ $say('yes') }}</span></button>
                    @endif
                    <button class="btn" name="step" value="change">@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $say('change') }}</span></button>
                    <button class="btn no" name="step" value="no">{{ $say('no_plain') }}</button>
                </form>
            @elseif ($isAgreed && $toSign)
                <div class="bar">@include('agreement.after.signed-copy')</div>
            @endif
        @endif
    </div>
@endif
@includeWhen($step !== 'done', 'agreement.after.script')
@includeWhen($step === 'change' && $list->changes !== [], 'agreement.after.file-script')
</body>
</html>
