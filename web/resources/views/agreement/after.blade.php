{{--
    A page after a call as the other person sees it (App\Http\Controllers\AgreementPageController, Agreed\PageLook): the page to
    read, one last look before a yes, a no with its reason, a field for what is different, and what comes after. Every step is a
    page of its own from the server, whole without a script; the few lines of script only say that it was really on a screen, and
    keep a button above an iPhone's keyboard. Opening any of them saves nothing. Pictures 44, 47, 49, 50, 54 and 57 of the design.
    All words of the page are printed escaped.
--}}
@php
    $here = fn (array $query): string => $address.'?'.http_build_query($query);
    $now = ['seen' => $seen] + ($pick === [] ? [] : ['pick' => $pick]);
    $turn = fn (string $to): string => $here(['lang' => $to] + $now + ($step === 'ask' ? [] : ['step' => $step]));
    $back = $here(['lang' => $language] + $now);
    $isSheet = in_array($step, ['yes', 'no', 'change'], true);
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
        @include('agreement.after.top', ['isDrawn' => false])
        @if ($step === 'done')
            @include('agreement.after.done')
        @else
            <main>
                @include('agreement.after.lines', ['isDrawn' => false])
            </main>
            @if ($answers)
                <form class="bar" id="go" method="get" action="{{ $address }}">
                    @if ($mayYes)
                        <button class="btn main" name="step" value="yes">@include('agreement.after.icon', ['icon' => 'checks'])<span>{{ $say('yes') }}</span></button>
                    @endif
                    <button class="btn" name="step" value="change">@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $say('change') }}</span></button>
                    <button class="btn no" name="step" value="no">{{ $say('no_plain') }}</button>
                </form>
            @endif
        @endif
    </div>
@endif
@includeWhen($step !== 'done', 'agreement.after.script')
</body>
</html>
