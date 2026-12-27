{{-- Both signed. Only the state of the agreement itself brings anybody here. Picture 61. --}}
<div class="two">
    <main class="main">
        <p class="ring" aria-hidden="true">@include('madad.sign.icon', ['icon' => 'checks'])</p>
        <h1 class="good">{{ $say('signed_both') }}</h1>
        <p class="t2">{{ $say('signed_text', ['version' => (string) $page->version(), 'when' => $when($lastAt)]) }}</p>
        @if ($otherName !== null)
            <p class="note">{{ $say('other_name', $otherName) }}</p>
        @endif
        @include('madad.sign.paper')
    </main>
    <aside class="aside"><div class="stay">
        <h2>{{ $say('both_copy') }}</h2>
        <div class="acts">
            @foreach (['pdf' => 'PDF', 'word' => 'Word'] as $type => $name)
                @if ($paper($type) !== null)<a class="btn" href="{{ $paper($type) }}" download>@include('madad.sign.icon', ['icon' => 'file'])<span>{{ $name }}</span></a>@endif
            @endforeach
            <a class="btn main" href="{{ $back }}">{{ $say('done') }}</a>
        </div>
        @include('madad.sign.happened')
    </div></aside>
</div>
