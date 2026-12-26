{{-- From whom it is, and its languages. On a computer also what it is about. Drawn behind a sheet it has nothing to press. --}}
<header class="top">
    <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15.5 9.2a3.4 3.4 0 1 0-3.2 4.9c2.2 0 3.5-1.7 3.5-4M12.3 14.1H8.7c-1.5 0-2.2 1-2.2 2.6V19"/></svg></span>
    <span class="who">
        @isset($look)
            @if ($look->title() !== '')
                <b class="wide">{{ $look->title() }}</b>
            @endif
        @endisset
        <span class="from">{{ $say('from') }}@isset($look)<span class="wide"> · {{ $say($toSign ? 'to_sign' : 'summary') }} · {{ str_replace(':version', (string) $version, $say('version')) }}</span>@endisset</span>
    </span>
    @if (count($languages) > 1)
        @if ($isDrawn)
            <span class="langs">@foreach ($languages as $one => $name)<span class="lang{{ $one === $language ? ' on' : '' }}">{{ $name }}</span>@endforeach</span>
        @elseif (($step ?? '') === 'change')
            {{-- Their list goes with them into the other language. It stands in the page and not in an address, so this is a press. --}}
            <span class="langs" role="group" aria-label="{{ $say('choose') }}">
                @foreach ($languages as $one => $name)
                    <button class="lang{{ $one === $language ? ' on' : '' }}" form="edit" formaction="{{ $here(['lang' => $one]) }}" name="do" value="list" lang="{{ $one }}" @if ($one === $language) aria-current="true" @endif>{{ $name }}</button>
                @endforeach
            </span>
        @else
            <nav class="langs" aria-label="{{ $say('choose') }}">
                @foreach ($languages as $one => $name)
                    <a class="lang{{ $one === $language ? ' on' : '' }}" href="{{ $turn($one) }}" lang="{{ $one }}" hreflang="{{ $one }}" @if ($one === $language) aria-current="true" @endif>{{ $name }}</a>
                @endforeach
            </nav>
        @endif
    @endif
</header>
