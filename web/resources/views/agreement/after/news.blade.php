{{-- A new version for somebody who saw an earlier one: only what reads differently now. The whole page is one press away. --}}
<p class="t2 call">{{ str_replace(':version', (string) $version, $say($news->lines === [] ? 'news_none' : 'news_text')) }}</p>
@if ($news->lines !== [])
    <ul class="marks">
        @foreach ($news->lines as $line)
            <li>
                <span class="k">{{ $line['old'] === '' ? implode(' · ', array_filter([$say($line['isAnswered'] ? 'news_pick' : 'new_line'), $line['about']])) : $line['about'] }}</span>
                @include('agreement.after.both', ['old' => $line['old'], 'new' => $line['new']])
                @if ($line['new'] === '')
                    <span class="s">{{ $say('news_gone') }}</span>
                @endif
            </li>
        @endforeach
    </ul>
    <p class="t2 call">{{ $say('news_same') }}</p>
@endif
