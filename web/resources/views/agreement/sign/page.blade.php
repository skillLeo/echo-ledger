{{--
    "Sign here" for the other person (App\Http\Controllers\AgreementSignController), a sheet over the agreement they have read: the
    big points once more, the field, the name, the code from the email, the tick, and only then the press. Whole without a script.
    Picture 59 of the design. All words of the page are printed escaped.
--}}
@php
    $here = $address.'/sign?'.http_build_query(['lang' => $language]);
    $words = fn (string $key): string => in_array($key, ['own_here'], true) ? $say($key) : $sign($key);
    // What is wrong stands beside its field, and the page opens there again: the addresses of the form end in these places.
    $noteAt = $note === null ? null : ($field ?? ($pressed === 'code' ? 'digits' : 'top'));
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
@include('agreement.after.head')
<body>
@include('madad.sign.field-style')
<style>
    .six { max-width: 15rem; font-size: 1.5rem; font-weight: 600; letter-spacing: .35em; font-variant-numeric: tabular-nums; }
    .six-of { position: relative; max-width: 24rem; direction: ltr; }
    .boxes { display: grid; grid-template-columns: repeat(6, minmax(0, 1fr)); gap: 9px; margin-top: 6px; }
    .boxes[hidden] { display: none; }
    .boxes i { display: flex; align-items: center; justify-content: center; height: 56px; border: 1px solid var(--line2); border-radius: 13px; background: var(--card); color: var(--text); font-style: normal; font-size: 1.5rem; font-weight: 600; }
    .boxes .has { border-color: var(--acc); }
    .boxes .at { outline: 3px solid var(--acc); outline-offset: -1px; }
    .six-of [aria-invalid="true"] + .boxes i { border: 2px solid var(--warn); }
    .drawn .six { position: absolute; inset: 0; z-index: 1; max-width: none; height: 100%; margin: 0; opacity: 0; }
    .part { margin-top: 14px; }
    #note, #by-code { scroll-margin-top: 16px; }
    .sheet .note { margin: 14px 0 0; }
    .sheet .note + p { margin-top: 14px; }
    .there { display: block; margin-top: 4px; }
    .act .btn:disabled { opacity: .45; cursor: default; }
    .got { margin-top: 10px; padding: 11px 14px; border: 1px solid var(--okl); border-radius: 14px; background: var(--okb); color: var(--ok); font-weight: 600; }
    @media (min-width: 900px) { .over .sheet { margin: auto; border-radius: 24px; } .over { justify-content: center; padding: 32px 16px; } }
</style>
<div class="behind" aria-hidden="true"></div>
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
    <form method="post" action="{{ $here }}#note">
        <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
        <input type="hidden" name="code" value="{{ $code }}">
        <input type="hidden" name="sent" value="{{ $isSent ? '1' : '0' }}">
        {{-- The Enter key presses the first button of a form: with a code in hand that is to sign, never to send a new one. --}}
        @if ($isSent)<button class="hear" name="do" value="sign" tabindex="-1" aria-hidden="true"></button>@endif
        @if ($noteAt === 'top')<p class="note" role="alert" id="note">{{ $words($note) }}</p>@endif
        @if ($noteAt === 'letters')<p class="note" role="alert" id="note">{{ $words($note) }}</p>@endif
        @include('madad.sign.field', ['t' => $sign, 'bad' => $field])
        @if ($noteAt === 'name')<p class="note" role="alert" id="note">{{ $words($note) }}</p>@endif
        <div class="part">
            <label class="ask" for="name">{{ $sign('name') }}</label>
            <input class="field" id="name" name="name" type="text" dir="auto" maxlength="80" autocomplete="name" value="{{ $name }}" @if ($field === 'name') aria-invalid="true" aria-describedby="note" @endif>
            <small class="t2 there">{{ $sign('name_there', ['name' => $nameThere]) }}</small>
        </div>
        <div class="part" id="by-code">
            @if ($isSent)
                @unless ($pressed === 'code' && $note !== null)<p class="got" role="status">{{ $sign('code_sent', ['address' => $signs->address()]) }}</p>@endunless
                @if ($noteAt === 'digits')<p class="note" role="alert" id="note">{{ $words($note) }}</p>@endif
                <label class="ask part" for="digits">{{ $sign('code') }}</label>
                {{-- One field, also for a code that is pasted or filled in by the phone. A script only draws it as six boxes. --}}
                <div class="six-of">
                    <input class="field six" id="digits" name="digits" type="text" dir="ltr" inputmode="numeric" autocomplete="one-time-code" maxlength="12" @if ($field === 'digits') aria-invalid="true" aria-describedby="note" @endif>
                    <span class="boxes" aria-hidden="true" hidden>@for ($n = 0; $n < 6; $n++)<i></i>@endfor</span>
                </div>
                <button class="btn part" name="do" value="code" formaction="{{ $here }}#by-code" formnovalidate>{{ $sign('code_again') }}</button>
            @else
                @if ($noteAt === 'digits')<p class="note" role="alert" id="note">{{ $words($note) }}</p>@endif
                <p>{{ $sign('code_ask', ['address' => $signs->address()]) }}</p>
                <button class="btn part" name="do" value="code" formaction="{{ $here }}#by-code" formnovalidate>{{ $sign('code_send') }}</button>
            @endif
            <small class="t2 there">{{ $sign('code_other') }}</small>
        </div>
        @if ($noteAt === 'tick')<p class="note" role="alert" id="note">{{ $words($note) }}</p>@endif
        <label class="tick"><input type="checkbox" name="tick" value="1" @checked($isTicked) @if ($field === 'tick') aria-invalid="true" aria-describedby="note" @endif><span>{{ $sign('tick') }}</span></label>
        <div class="act"><button class="btn main" name="do" value="sign" @disabled(! $isSent)>@include('agreement.after.icon', ['icon' => 'pen'])<span>{{ $sign('sign') }}</span></button></div>
    </form>
    <a class="btn" href="{{ $address.'?'.http_build_query(['lang' => $language]) }}">{{ $sign('back') }}</a>
</main></div>
@include('madad.sign.field-script')
@if ($isSent)
<script nonce="{{ Illuminate\Support\Facades\Vite::cspNonce() }}">
    (function () {
        var field = document.getElementById('digits'), boxes = field.parentNode.querySelector('.boxes');
        function plain(text) {
            return text.replace(/[\u0660-\u0669\u06F0-\u06F9]/g, function (one) { return String(one.charCodeAt(0) & 15); }).replace(/\D+/g, '').slice(0, 6);
        }
        function draw() {
            var is = plain(field.value), on = document.activeElement === field;
            if (field.value !== is) { field.value = is; }
            Array.prototype.forEach.call(boxes.children, function (box, n) {
                box.textContent = is[n] || '';
                box.classList.toggle('has', n < is.length);
                box.classList.toggle('at', on && n === Math.min(is.length, 5));
            });
        }
        // The next digit always comes behind the last one: nobody sees where the cursor of the field stands.
        function toEnd() { field.setSelectionRange(field.value.length, field.value.length); draw(); }
        boxes.hidden = false;
        field.parentNode.classList.add('drawn');
        // Marked as wrong was the last code, not the one that is being typed.
        field.addEventListener('input', function () { field.removeAttribute('aria-invalid'); });
        ['input', 'blur', 'change'].forEach(function (name) { field.addEventListener(name, draw); });
        ['focus', 'click'].forEach(function (name) { field.addEventListener(name, toEnd); });
        addEventListener('pageshow', draw);
        draw();
    })();
</script>
@endif
</body>
</html>
