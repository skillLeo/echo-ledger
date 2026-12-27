{{-- The page as it stands, white as the other side has it on paper. $since: which of its lines are new or changed since version 1. --}}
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
                        @foreach (array_filter([$row['more'], $row['note'], $row['added'] ? $say('was_new') : '']) as $small)<small><bdi>{{ $small }}</bdi></small>@endforeach
                    </span>
                    @if (isset($since[$row['id']]))<span class="tag">{{ $say('was_'.$since[$row['id']]) }}</span>@endif
                </li>
            @endforeach
        </ul>
    @endforeach
</article>
