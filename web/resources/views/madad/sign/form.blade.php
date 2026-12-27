{{-- Who signs, where the code goes, and the sentences. Every name is asked: the page knows only how somebody was called. --}}
@php($wrong = fn (string $field): bool => $no?->field === $field)
<form class="two" method="post" action="{{ $here }}">
    @csrf
    <main class="main">
        <h1>{{ $say('make') }}</h1>
        <p class="t2">{{ $say('make_text') }}</p>
        @foreach ($people as $id => $one)
            <fieldset class="who2">
                <legend>@if ($one['is_owner']){{ $say('you') }}@else<bdi>{{ $one['called'] }}</bdi>@endif</legend>
                <label class="ask"><span>{{ $say('full_name') }}</span><input class="field" name="p[{{ $id }}][name]" type="text" dir="auto" maxlength="80" autocomplete="{{ $one['is_owner'] ? 'name' : 'off' }}" required value="{{ $one['name'] }}" @if ($wrong("p[{$id}][name]")) aria-invalid="true" aria-describedby="note" @endif></label>
                <div class="pair">
                    <label class="ask"><span>{{ $say('company') }}</span><input class="field" name="p[{{ $id }}][company]" type="text" dir="auto" maxlength="120" autocomplete="{{ $one['is_owner'] ? 'organization' : 'off' }}" value="{{ $one['company'] }}" @if ($wrong("p[{$id}][company]")) aria-invalid="true" aria-describedby="note" @endif><small>{{ $say('company_hint') }}</small></label>
                    <label class="ask"><span>{{ $say('city') }}</span><input class="field" name="p[{{ $id }}][city]" type="text" dir="auto" maxlength="60" autocomplete="off" required value="{{ $one['city'] }}" @if ($wrong("p[{$id}][city]")) aria-invalid="true" aria-describedby="note" @endif></label>
                </div>
                @unless ($one['is_owner'])
                    <label class="ask"><span>{{ $say('mail_of', ['person' => $one['called']]) }}</span><input class="field" name="mail" type="email" dir="ltr" maxlength="254" autocomplete="off" required value="{{ $typed[0] }}" @if ($wrong('mail')) aria-invalid="true" aria-describedby="note" @endif><small>{{ $say('mail_hint', ['person' => $one['called']]) }}</small></label>
                @endunless
            </fieldset>
        @endforeach
    </main>
    <aside class="aside"><div class="stay">
        @if ($leftOpen !== [])
            <div class="left"><b>{{ $say('left_open') }}</b><ul>@foreach ($leftOpen as $line)<li><bdi>{{ $line }}</bdi></li>@endforeach</ul></div>
        @endif
        <h2>{{ $say('std') }}</h2>
        <p class="t2">{{ $say('std_text') }}</p>
        <div>
            @foreach ($sentences as $id => $sentence)
                <label class="sw"><span>{{ $sentence }}</span><input type="checkbox" role="switch" name="std[]" value="{{ $id }}" @checked(in_array($id, $on, true))></label>
            @endforeach
        </div>
        @if ($needsLawyer)
            <p class="law">@include('madad.sign.icon', ['icon' => 'warn'])<span>{{ $say('lawyer') }}</span></p>
        @endif
        <label class="ask"><span>{{ $say('own') }}</span><textarea class="field" name="own" rows="2" dir="auto" maxlength="300" @if ($wrong('own')) aria-invalid="true" aria-describedby="note" @endif>{{ $typed[1] }}</textarea><small>{{ $say('own_hint') }}</small></label>
    </div></aside>
    <div class="bar">
        <span class="says">{{ $say('first', ['person' => $other]) }}</span>
        <a class="btn" href="{{ $back }}">{{ $say('back') }}</a>
        <button class="btn main" name="do" value="read">{{ $say('next') }}</button>
    </div>
</form>
