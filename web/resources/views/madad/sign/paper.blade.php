{{-- The agreement, white as it is in the file, each line with where it comes from: only its owner sees that. Under it who signed. --}}
<article class="paper">
    @if ($look->title() !== '')<p class="h2">{{ $look->title() }}</p>@endif
    <p class="t2">{{ $look->call() }}</p>
    @foreach (App\Services\Madad\Signing\Between::first($look->groups()) as $group)
        @if ($group['title'] !== '')<h3>{{ $group['title'] }}</h3>@endif
        <ul>
            @foreach ($group['lines'] as $row)
                <li>
                    <span class="in">
                        @if ($group['group'] === 'price_dates')
                            @if ($row['who'].$row['about'] !== '')<small><bdi>{{ implode(' · ', array_filter([$row['who'], $row['about']])) }}</bdi></small>@endif
                            <b><bdi>{{ $row['says'] }}</bdi></b>
                        @else
                            @if ($row['who'] !== '')<b><bdi>{{ $row['who'] }}</bdi></b> · @endif<bdi>{{ $row['says'] }}</bdi>
                        @endif
                        @foreach (array_filter([$row['more'], $row['note']]) as $small)<small><bdi>{{ $small }}</bdi></small>@endforeach
                    </span>
                    <span class="tags">@foreach ($tags[$row['id']] ?? [] as [$tag, $with])<span class="tag {{ $tag }}">{{ $say($tag, $with) }}</span>@endforeach</span>
                </li>
            @endforeach
        </ul>
    @endforeach
    @if (($signatures ?? []) !== [])
        <h3>{{ $say('signatures') }}</h3>
        <ul class="hands">
            @foreach ($signatures as $person => $one)
                <li>
                    <div class="pic">@if ($one->hand->isDrawn()){!! $one->hand->svg() !!}@else<em dir="auto">{{ $one->hand->letters }}</em>@endif</div>
                    <b><bdi>{{ $one->name }}</bdi></b> · <span class="t2">{{ $when($one->at) }}</span>
                    <small>{{ $one->how === 'code' ? $say('how_code', ['address' => (string) $one->to]) : $say('how_in') }}</small>
                </li>
            @endforeach
        </ul>
    @endif
</article>
