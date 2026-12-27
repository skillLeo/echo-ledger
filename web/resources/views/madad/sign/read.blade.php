{{-- The whole paper, then the field to sign in. What was typed before goes with it, so nothing is saved until the press. Picture 58. --}}
<form class="two" method="post" action="{{ $here }}">
    @csrf
    @foreach ($kept as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
    <input type="hidden" name="seen" value="{{ $seen }}">
    <input type="hidden" name="form" value="{{ $form }}">
    <main class="main">
        <h1>{{ $isAgain ? $say('again', ['version' => (string) $page->version()]) : $say('read') }}</h1>
        @if ($isAgain)<p class="t2">{{ $say('again_text', ['person' => $other]) }}</p>@endif
        @include('madad.sign.paper')
    </main>
    <aside class="aside"><div class="stay">
        @if ($needsLawyer)
            <p class="law">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say('lawyer') }}</span></p>
        @endif
        {{-- Asked each time and never filled in for them: only they know it. --}}
        <fieldset class="office" @if ($no?->field === 'office') aria-describedby="note" @endif>
            <legend>{{ $say('office') }}</legend>
            <p class="t2">{{ $say('office_why') }}</p>
            @if ($soundsLike !== null)
                <p class="seen">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say('office_line') }} <bdi>“{{ $soundsLike }}”</bdi></span></p>
            @elseif ($wasInCall)
                <p class="seen">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say('office_call') }}</span></p>
            @endif
            <div class="two-ways">
                @foreach (['no', 'yes'] as $answer)
                    <label><input type="radio" name="office" value="{{ $answer }}" @checked($office === $answer) @if ($no?->field === 'office') aria-invalid="true" @endif><span>{{ $say('office_'.$answer) }}</span></label>
                @endforeach
            </div>
        </fieldset>
        <h2>{{ $say('here') }}</h2>
        @include('madad.sign.field', ['t' => $say, 'bad' => $no?->field])
        <label class="tick"><input type="checkbox" name="tick" value="1" @checked($isTicked) @if ($no?->field === 'tick') aria-invalid="true" aria-describedby="note" @endif><span>{{ $say('tick') }}</span></label>
        @include('madad.sign.ways-back')
    </div></aside>
    <div class="bar">
        <span class="says">{{ $say('first', ['person' => $other]) }}</span>
        @if ($kept !== [])<button class="btn" name="do" value="edit" formnovalidate>{{ $say('back') }}</button>@else<a class="btn" href="{{ $back }}">{{ $say('back') }}</a>@endif
        <button class="btn main" name="do" value="sign">{{ $say('sign') }}</button>
    </div>
</form>
