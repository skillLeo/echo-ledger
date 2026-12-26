{{-- A new version for somebody who saw an earlier one: only what reads differently now, and what became of each of their own wishes. The whole page is one press away. --}}
<p class="t2 call">{{ str_replace(':version', (string) $version, $say($news->hasNew ? 'news_text' : 'news_none')) }}</p>
@if ($news->note !== '')
    <blockquote class="said" dir="auto">“{{ $news->note }}”</blockquote>
@endif
@if ($news->lines !== [])
    <ul class="marks">
        @foreach ($news->lines as $line)
            @php($isTheirs = in_array($line['tag'], ['as_asked', 'your_pick', 'not_as_asked'], true))
            <li @class(['as' => $isTheirs && $line['tag'] !== 'not_as_asked', 'not' => $line['tag'] === 'not_as_asked'])>
                @if ($isTheirs)
                    <span class="tag">@include('agreement.after.icon', ['icon' => $line['tag'] === 'not_as_asked' ? 'warn' : 'check'])<span>{{ $say($line['tag']) }}</span></span>
                @endif
                <span class="k">{{ implode(' · ', array_filter([$isTheirs || $line['tag'] === '' ? '' : $say($line['tag']), $line['about']])) }}</span>
                @if ($line['stays'] !== '')
                    <b class="stays">{{ $line['stays'] }}</b>
                @else
                    @include('agreement.after.both', ['old' => $line['old'], 'new' => $line['new']])
                @endif
                @if ($line['stays'] === '' && $line['new'] === '')
                    <span class="s">{{ $say($line['old'] === '' ? 'news_not_added' : 'news_gone') }}</span>
                @endif
            </li>
        @endforeach
    </ul>
    @if ($news->hasNew)
        <p class="t2 call">{{ $say('news_same') }}</p>
    @endif
@endif
