{{-- From whom it is, and its languages. --}}
    <header>
        <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15.5 9.2a3.4 3.4 0 1 0-3.2 4.9c2.2 0 3.5-1.7 3.5-4M12.3 14.1H8.7c-1.5 0-2.2 1-2.2 2.6V19"/></svg></span>
        <span class="who">{{ $say('from') }}</span>
        @if (count($languages) > 1)
            <nav class="langs" aria-label="{{ $say('choose') }}">
                @foreach ($languages as $one => $name)
                    <a href="{{ $here(['lang' => $one] + ($step === 'ask' ? [] : ['step' => $step])) }}" lang="{{ $one }}" hreflang="{{ $one }}" @if ($one === $language) aria-current="true" @endif>{{ $name }}</a>
                @endforeach
            </nav>
        @endif
    </header>
