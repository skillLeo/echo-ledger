{{--
    "Sign here" for the other person (App\Http\Controllers\AgreementSignController), a sheet over the agreement they have read: the
    big points once more, the field, the name, the code from the email, the tick, and only then the press. Whole without a script.
    Picture 59 of the design. All words of the page are printed escaped.
--}}
@php
    $here = $address.'/sign?'.http_build_query(['lang' => $language]);
    $words = fn (string $key): string => in_array($key, ['own_here'], true) ? $say($key) : $sign($key);
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.after.head')
<body>
@include('madad.sign.field-style')
<style>
    .six { max-width: 15rem; font-size: 1.5rem; font-weight: 600; letter-spacing: .35em; font-variant-numeric: tabular-nums; }
    .part { margin-top: 14px; }
    .there { display: block; margin-top: 4px; }
    .act .btn:disabled { opacity: .45; cursor: default; }
    .got { margin-top: 10px; padding: 11px 14px; border: 1px solid var(--okl); border-radius: 14px; background: var(--okb); color: var(--ok); font-weight: 600; }
    @media (min-width: 900px) { .over .sheet { margin: auto; border-radius: 24px; } .over { justify-content: center; padding: 32px 16px; } }
</style>
<div class="behind" aria-hidden="true"><div class="page"><main></main></div></div>
<div class="over"><main class="sheet"><i class="grab" aria-hidden="true"></i>
    <h1>{{ $sign('here') }}</h1>
    <ul class="big">
        @foreach ($look->big() as $row)
            <li>
                @include('agreement.after.icon', ['icon' => 'check'])
                <span class="in">
                    @if ($row['who'].$row['about'] !== '')<span class="k">{{ implode(' · ', array_filter([$row['who'], $row['about']])) }}</span>@endif
                    <span class="v">{{ $row['says'] }}</span>
                </span>
            </li>
        @endforeach
    </ul>
    <p class="t2 rest"><a href="{{ $address.'?'.http_build_query(['lang' => $language]) }}">{{ $sign('to_read') }}</a></p>
    <form method="post" action="{{ $here }}">
        <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
        <input type="hidden" name="code" value="{{ $code }}">
        <input type="hidden" name="sent" value="{{ $isSent ? '1' : '0' }}">
        @if ($note !== null)
            <p class="note" role="alert" id="note">{{ $words($note) }}</p>
        @endif
        @include('madad.sign.field', ['t' => $sign, 'bad' => $field])
        <div class="part">
            <label class="ask" for="name">{{ $sign('name') }}</label>
            <input class="field" id="name" name="name" type="text" dir="auto" maxlength="80" autocomplete="name" value="{{ $name }}" @if ($field === 'name') aria-invalid="true" aria-describedby="note" @endif>
            <small class="t2 there">{{ $sign('name_there', ['name' => $nameThere]) }}</small>
        </div>
        <div class="part">
            @if ($isSent)
                <p class="got" role="status">{{ $sign('code_sent', ['address' => $signs->address()]) }}</p>
                <label class="ask part" for="digits">{{ $sign('code') }}</label>
                <input class="field six" id="digits" name="digits" type="text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="12" @if ($field === 'digits') aria-invalid="true" aria-describedby="note" @endif>
                <button class="btn part" name="do" value="code" formnovalidate>{{ $sign('code_again') }}</button>
            @else
                <p>{{ $sign('code_ask', ['address' => $signs->address()]) }}</p>
                <button class="btn part" name="do" value="code" formnovalidate>{{ $sign('code_send') }}</button>
            @endif
            <small class="t2 there">{{ $sign('code_other') }}</small>
        </div>
        <label class="tick"><input type="checkbox" name="tick" value="1" @checked($isTicked) @if ($field === 'tick') aria-invalid="true" aria-describedby="note" @endif><span>{{ $sign('tick') }}</span></label>
        <div class="act"><button class="btn main" name="do" value="sign" @disabled(! $isSent)>@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $sign('sign') }}</span></button></div>
    </form>
    <a class="btn" href="{{ $address.'?'.http_build_query(['lang' => $language]) }}">{{ $sign('back') }}</a>
</main></div>
@include('madad.sign.field-script')
</body>
</html>
