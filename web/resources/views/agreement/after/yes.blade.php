{{-- One last look: the big points once more, the name, and only then the yes. --}}
<h1>{{ $say('look') }}</h1>
<p class="t2">{{ $say('look_text') }}</p>
<ul class="big">
    @foreach ($look->big() as $row)
        <li>
            @include('agreement.after.icon', ['icon' => 'check'])
            <span class="in">
                @if ($row['who'].$row['about'] !== '')
                    <span class="k">{{ implode(' · ', array_filter([$row['who'], $row['about']])) }}</span>
                @endif
                <span class="v">{{ $row['says'] }}</span>
                @foreach (array_filter([$row['more'], $row['note']]) as $small)
                    <span class="s">{{ $small }}</span>
                @endforeach
            </span>
        </li>
    @endforeach
</ul>
@if ($look->hasMore())
    <p class="t2 rest">{{ $say('look_rest') }}</p>
@endif
<form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
    <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
    <input type="hidden" name="code" value="{{ $code }}">
    <input type="hidden" name="picks" value="{{ $picks }}">
    @if ($note !== null)
        <p class="note" role="alert" id="note">{{ $say($note) }}</p>
    @endif
    <label class="ask" for="name">{{ $say('name') }}</label>
    <input class="field" id="name" name="name" type="text" dir="auto" maxlength="120" autocomplete="name" enterkeyhint="done" required value="{{ $wrote['name'] ?? '' }}" @if (in_array($note, ['no_name', 'long_name'], true)) aria-invalid="true" aria-describedby="note" @endif>
    <div class="act"><button class="btn main" name="answer" value="yes">@include('agreement.after.icon', ['icon' => 'checks'])<span>{{ $say('confirm') }}</span></button></div>
</form>
<a class="btn" href="{{ $back }}">{{ $say('keep') }}</a>
<p class="t2 end">{{ $say('proof') }}</p>
