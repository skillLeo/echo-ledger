{{--
    The changes they collect, then their name and Send, then the page with the changes in it. Every button but Send only shows the
    next step. Two forms, so that Enter in the name field sends and never takes a change back. Pictures 45, 46 and 55 of the design.
--}}
@php
    $has = $list->changes !== [];
    $count = count($list->changes);
    $form = match (true) {
        $count === 1 => '1',
        $count === 2 => '2',
        $count <= 10 => 'few',
        default => 'many',
    };
    $counted = fn (string $key): string => str_replace(':count', (string) $count, $say($key.'_'.$form));
@endphp
<main @class(['changes', 'two' => $has || $list->picks !== []])>
    @if ($has || $list->picks !== [])
        <section class="asks">
            @if ($note !== null)
                <p class="note" role="alert" id="note">{{ $say($note) }}</p>
            @endif
            <h1>{{ $say('your_changes') }}</h1>
            @if ($has)
                <p class="t2">{{ $say($isSent ? 'are_sent' : 'not_sent') }}</p>
            @endif
            @include('agreement.after.marks', ['canEdit' => true])
            @if ($has)
                @include('agreement.after.files', ['canEdit' => true])
            @endif
            @if ($has && ! $isSent)
                <form id="page" class="send" method="post" action="{{ $here(['lang' => $language]) }}">
                    @include('agreement.after.kept')
                    <label class="ask" for="name">{{ $say('name') }}</label>
                    <input class="field" id="name" name="name" type="text" dir="auto" maxlength="120" autocomplete="name" enterkeyhint="send" required value="{{ $named === '' ? $wrote['name'] ?? $signed : $named }}" @if (in_array($note, ['no_name', 'long_name'], true)) aria-invalid="true" aria-describedby="note" @endif>
                    <button class="btn main" name="answer" value="changes">@include('agreement.after.icon', ['icon' => 'send'])<span>{{ $counted('send') }}</span></button>
                    <p class="t2">{{ $toSign ? $say('if_all_sign') : ($isForTwo ? $counted('if_all') : $say('if_all_more')) }}</p>
                </form>
                @unless ($toSign)
                    <p class="t2">{{ $say('asked_again') }}</p>
                @endunless
                <a class="btn" href="{{ $back }}">{{ $say($answered === 'changes' ? 'keep' : 'take_changes') }}</a>
            @elseif ($has)
                <form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
                    @include('agreement.after.kept')
                    <input type="hidden" name="last" value="{{ $last }}">
                    <button class="btn" name="answer" value="back">{{ $say('take_changes') }}</button>
                </form>
                <a class="btn" href="{{ $back }}">{{ $say('keep') }}</a>
            @else
                <form id="page" method="post" action="{{ $here(['lang' => $language]) }}">@include('agreement.after.kept')</form>
                @if ($mayYes)
                    <a class="btn main" href="{{ $here(['lang' => $language, 'step' => 'yes'] + $now) }}">@include('agreement.after.icon', ['icon' => 'checks'])<span>{{ $say('yes') }}</span></a>
                @endif
                <a class="btn" href="{{ $back }}">{{ $say('keep') }}</a>
            @endif
        </section>
    @endif
    <section class="whole">
        @if ($has || $list->picks !== [])
            <h2 class="h1">{{ $say('whole_page') }}</h2>
        @else
            <form id="page" method="post" action="{{ $here(['lang' => $language]) }}">@include('agreement.after.kept')</form>
            @if ($note !== null)
                <p class="note" role="alert">{{ $say($note) }}</p>
            @endif
            <h1>{{ $say('different') }}</h1>
        @endif
        <p class="t2">{{ $say('tap_line') }}</p>
        @include('agreement.after.say-it', ['which' => ''])
        @foreach (App\Services\Madad\Signing\Between::first($marks->groups()) as $group)
            @php($areNames = $group['group'] === App\Services\Madad\Signing\Between::GROUP)
            <section class="group {{ $group['group'] }}">
                @if ($group['title'] !== '')<div class="head"><h3 class="h2">{{ $group['title'] }}</h3></div>@endif
                <ul>
                    @foreach ($group['lines'] as $row)
                        @php($line = $row['line'])
                        <li @class(['has-pen' => ! $areNames])>
                            @if ($group['group'] === 'tasks' && $line['who'] !== '')
                                <span class="face" aria-hidden="true">{{ mb_strtoupper(mb_substr($line['who'], 0, 1)) }}</span>
                            @endif
                            @if (in_array($row['kind'], ['same', 'counted'], true))
                                @if ($group['group'] === 'price_dates')
                                    @if ($row['about'] !== '')
                                        <span class="k">{{ $row['about'] }}</span>
                                    @endif
                                    <span class="v">{{ $row['kind'] === 'counted' ? $row['old'] : $line['says'] }}</span>
                                @else
                                    <span class="says">@if ($line['who'] !== '' && $row['about'] !== '')<b>{{ $line['who'] }}</b> · @endif{{ $row['kind'] === 'counted' ? $row['old'] : $line['says'] }}</span>
                                @endif
                                @if ($row['kind'] === 'counted')
                                    <span class="s counted">{{ str_replace(':what', $row['new'], $say('with_changes')) }}</span>
                                @else
                                    @foreach (array_filter([$line['more'], $line['note'], $line['added'] ? $say('added') : '']) as $small)
                                        <span class="s">{{ $small }}</span>
                                    @endforeach
                                @endif
                            @else
                                @if ($row['about'] !== '')
                                    <span class="k">{{ $row['about'] }}</span>
                                @endif
                                @include('agreement.after.both', ['old' => $row['old'], 'new' => $row['new']])
                            @endif
                            @if ($areNames)
                                {{-- The signatures are of these two people, so nobody writes into this line. --}}
                                <span class="s">{{ $say('names_stay') }}</span>
                            @else
                                <button class="pen" form="edit" name="do" value="line:{{ $row['which'] }}" aria-label="{{ str_replace(':what', $row['about'] !== '' ? $row['about'] : $line['says'], $say('edit_line')) }}">@include('agreement.after.icon', ['icon' => 'pen'])</button>
                            @endif
                        </li>
                    @endforeach
                </ul>
            </section>
        @endforeach
        <div class="more">
            <button class="btn" form="edit" name="do" value="new">@include('agreement.after.icon', ['icon' => 'plus'])<span>{{ $say('add_line') }}</span></button>
            <button class="btn" form="edit" name="do" value="question">{{ $say('only_question') }}</button>
            @unless ($has || $list->picks !== [])
                <a class="btn" href="{{ $back }}">{{ $say('keep') }}</a>
            @endunless
        </div>
    </section>
</main>
