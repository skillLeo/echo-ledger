{{-- The owner changes the page before it goes out again: their list, and every line with a pen. Nothing is saved before Send. --}}
<form class="two" id="edit" method="post" action="{{ $here() }}">@csrf
    <input type="hidden" name="seen" value="{{ $seen }}">
    <input type="hidden" name="version" value="{{ $page->version() }}">
    <input type="hidden" name="list" value="{{ $list->json() }}">
    <main class="main">
        <h1>{{ $say('change') }}</h1>
        <p class="t2">{{ $say('change_text') }}</p>
        @foreach ($broken as $rule)
            <p class="rule care gap">@include('madad.answer.icon', ['icon' => 'warn'])<span><b>{{ $say('rule_breaks') }}</b> <bdi>“{{ $rule }}”</bdi> {{ $say('rule_hidden') }}</span></p>
        @endforeach
        @if ($list->changes !== [])
            <h2 class="gap">{{ $say('your_changes') }}</h2>
            @foreach ($marks->all() as $mark)
                <div class="one">
                    <b>{{ $mark['kind'] === 'add' ? $say('new_line') : '' }} {{ $mark['about'] }}</b>
                    <div class="both small">@if ($mark['old'] !== '')<del><i aria-hidden="true">&minus;</i> {{ $mark['old'] }}</del>@endif @if ($mark['new'] !== '')<ins><i aria-hidden="true">+</i> {{ $mark['new'] }}</ins>@else<span>{{ $say('goes') }}</span>@endif</div>
                    <button class="btn small" name="do" value="drop:{{ $mark['id'] }}">{{ $say('undo') }}<span class="hear"> {{ $mark['about'] }}</span></button>
                </div>
            @endforeach
        @endif
        <div class="lines">
            @foreach (App\Services\Madad\Signing\Between::first($marks->groups()) as $group)
                @if ($group['title'] !== '')<h3>{{ $group['title'] }}</h3>@endif
                @foreach ($group['lines'] as $row)
                    @php($says = implode(' · ', array_filter([$row['about'], $row['new'] !== '' ? $row['new'] : $row['old']])))
                    @if ($group['group'] === App\Services\Madad\Signing\Between::GROUP)
                        <p class="row"><bdi>{{ $says }}</bdi></p>
                        <p class="t2">{{ $say('names_stay') }}</p>
                        @continue
                    @endif
                    <button @class(['row', 'on' => $row['kind'] !== 'same']) name="do" value="line:{{ $row['which'] }}" aria-label="{{ $say('edit', ['what' => $says]) }}"><bdi>{{ $says }}</bdi>@include('madad.answer.icon', ['icon' => 'pen'])</button>
                @endforeach
            @endforeach
        </div>
        <button class="btn gap" name="do" value="new">@include('madad.answer.icon', ['icon' => 'plus'])<span>{{ $say('add_line') }}</span></button>
    </main>
    <div class="bar">
        <a class="btn" href="{{ $here() }}">{{ $say('go_back') }}</a>
        <p class="says">{{ $say($list->changes === [] ? 'nothing_new' : 'yes_again') }}</p>
        {{-- Not "required": the other buttons of this form work without it, and the server asks again. --}}
        @if ($broken !== [])<label class="sure"><input type="checkbox" name="sure" value="{{ $known }}"><span>{{ $say('sure') }}</span></label>@endif
        <button class="btn main" name="do" value="send_new" @disabled($list->changes === [])>@include('madad.answer.icon', ['icon' => 'send'])<span>{{ $say('send', ['version' => (string) ($page->version() + 1)]) }}</span></button>
    </div>
</form>
