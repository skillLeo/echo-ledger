{{--
    "Send" of a page after a call, for the person whose page it is (App\Http\Controllers\Madad\SendPageController). Pictures 37 and
    38 of the design. Two states: the form (who answers, how, the message, the lock), and after it went out what is known about each
    person. Each button sends to one person. The script only shows the fields of the chosen way and keeps the picture beside the
    form up to date; the server decides everything.
--}}
@php
    $at = ['send' => 2, 'waiting' => 3, 'over' => 4][$step] ?? 2;
    $isForm = $step === 'send';
    $one = count($people) === 1 ? $people[0] : null;
    $hasUrdu = in_array('ur', $languages, true);
    $picked = fn (array $person): bool => $isSent || (isset($typed['answers']) ? in_array($person['id'], (array) $typed['answers'], true) : $person['answers']);
    $was = fn (string $name, string $id, string $else = ''): string => is_string($typed[$name][$id] ?? null) ? $typed[$name][$id] : $else;
    $locks = isset($typed['has_lock']) ? ! empty($typed['locks']) : ($one === null || ($one['link']?->locks ?? true));
    $bad = fn (string $field, ?string $id = null): bool => $no?->field === $field && ($id === null || $for === $id);
    $nativeName = ['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'];
    $first = fn (string $text): string => mb_substr($text, 0, 1);
    $wrote = is_string($typed['message'] ?? null) ? mb_substr($typed['message'], 0, 2000) : null;
@endphp
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, interactive-widget=resizes-content">
    <meta name="robots" content="noindex, nofollow">
    <meta name="color-scheme" content="light dark">
    <title>{{ $isForm ? $say('title_all') : $say('title_wait_all') }} · @brand</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    @include('madad.send.look')
</head>
<body>
@if ($isForm)
<form class="all two" method="post" action="{{ $to('send.press') }}" id="send" data-how="{{ $how->value }}" data-lang="{{ $chosen }}">
    @csrf
    <input type="hidden" name="seen" value="{{ $seen }}">
    <input type="hidden" name="press" value="{{ $press }}">
    <input type="hidden" name="has_lock" value="1">
    @include('madad.send.frame')
    <div class="body">
        <main class="form">
            <div>
                <h1>{{ $one === null ? $say('title_all') : $say('title', ['person' => $one['first']]) }}</h1>
                @if ($no !== null)
                    <p class="note" role="alert" id="note">{{ $say($no->word, ['person' => collect($people)->firstWhere('id', $for)['first'] ?? '']) }}</p>
                @endif

                <fieldset class="part">
                    <legend>{{ $say('who') }}</legend>
                    @foreach ($people as $person)
                        @if ($isSent)
                            <div class="person on"><span class="face" aria-hidden="true">{{ $first($person['first']) }}</span><b><bdi>{{ $person['name'] }}</bdi></b><em>@include('madad.send.icon', ['icon' => 'check']){{ $say('must') }}</em></div>
                        @else
                            <label @class(['person pick', 'on' => $picked($person)])>
                                <input type="checkbox" name="answers[]" value="{{ $person['id'] }}" @checked($picked($person))>
                                <span class="face" aria-hidden="true">{{ $first($person['first']) }}</span><b><bdi>{{ $person['name'] }}</bdi></b>
                                <em>@include('madad.send.icon', ['icon' => 'check'])<span class="yes">{{ $say('must') }}</span><span class="no">{{ $say('must_not') }}</span></em>
                            </label>
                        @endif
                    @endforeach
                    @if ($one === null)<p class="hint" data-of="whatsapp email link">{{ $say('one_each') }}</p>@endif
                </fieldset>

                <fieldset class="part">
                    <legend>{{ $say('how') }}</legend>
                    <div class="tabs">
                        @foreach (['whatsapp', 'email', 'link', 'pdf', 'word'] as $way)
                            <label @class(['tab', 'on' => $how->value === $way])><input type="radio" name="how" value="{{ $way }}" @checked($how->value === $way)>@include('madad.send.icon', ['icon' => $way]){{ $say($way) }}</label>
                        @endforeach
                    </div>
                </fieldset>

                @foreach ($people as $person)
                    <div class="part" data-of="whatsapp" data-person="{{ $person['id'] }}" @if (! $picked($person)) hidden @endif>
                        <label class="label" for="phone-{{ $person['id'] }}">{{ $say('phone_of', ['person' => $person['first']]) }}</label>
                        <input class="field" id="phone-{{ $person['id'] }}" name="phone[{{ $person['id'] }}]" type="tel" dir="ltr" autocomplete="off" maxlength="40" value="{{ $was('phone', $person['id'], $person['phone']) }}" aria-describedby="phone-hint-{{ $person['id'] }}" @if ($bad('phone', $person['id'])) aria-invalid="true" autofocus @endif>
                        <p class="hint" id="phone-hint-{{ $person['id'] }}">{{ $say('phone_hint') }}</p>
                    </div>
                    <div class="part" data-of="email" data-person="{{ $person['id'] }}" @if (! $picked($person)) hidden @endif>
                        <label class="label" for="email-{{ $person['id'] }}">{{ $say('email_of', ['person' => $person['first']]) }}</label>
                        <input class="field" id="email-{{ $person['id'] }}" name="email[{{ $person['id'] }}]" type="text" inputmode="email" dir="ltr" autocomplete="off" autocapitalize="none" spellcheck="false" maxlength="254" value="{{ $was('email', $person['id'], $person['email']) }}" @if ($bad('email', $person['id'])) aria-invalid="true" autofocus @endif>
                    </div>
                @endforeach
                @if (array_filter(array_column($people, 'link')) !== [])<p class="hint" data-of="whatsapp email link">{{ $say('first_ends') }}</p>@endif
                @if (! $mails)<p class="note" data-of="email">{{ $say('no_mail') }}</p>@endif

                @if (count($languages) > 1)
                    <fieldset class="part" data-of="whatsapp email link">
                        <legend>{{ $one === null ? $say('language_all') : $say('language', ['person' => $one['first']]) }}</legend>
                        <div class="tabs">
                            @foreach ($languages as $each)
                                <label @class(['tab', 'on' => $each === $chosen]) lang="{{ $each }}"><input type="radio" name="language" value="{{ $each }}" @checked($each === $chosen)>{{ $nativeName[$each] }}</label>
                            @endforeach
                        </div>
                    </fieldset>
                @else
                    <input type="hidden" name="language" value="{{ $languages[0] }}">
                @endif

                <div class="part" data-of="whatsapp email link">
                    <label class="label" for="message">{{ $say('message') }}</label>
                    <textarea class="field" id="message" name="message" rows="3" maxlength="{{ \App\Services\Madad\Sending\SendPage::LETTERS }}" lang="{{ $chosen }}" dir="auto" @if ($bad('message')) aria-invalid="true" autofocus @endif>{{ $wrote ?? $in($chosen, 'to_message', ['name' => $owner[$chosen]]) }}</textarea>
                    @foreach ($languages as $each)
                        <span hidden data-ready="{{ $each }}">{{ $in($each, 'to_message', ['name' => $owner[$each]]) }}</span>
                    @endforeach
                    <p class="hint" id="means" @if ($wrote !== null || $chosen === $language) hidden @endif>{{ $say('means') }} {{ $in($language, 'to_message', ['name' => $owner[$language] ?? $owner[$languages[0]]]) }}</p>
                    <p class="hint">{{ $say('message_hint') }}</p>
                </div>

                <div class="part" data-of="whatsapp email link">
                    <label class="lock">@include('madad.send.icon', ['icon' => 'lock'])
                        <span class="says"><b>{{ $say('lock') }}</b> {{ $one === null ? $say('lock_text_all') : $say('lock_text', ['person' => $one['first']]) }}</span>
                        <span class="switch"><input type="checkbox" role="switch" name="locks" value="1" @checked($locks)><i></i></span>
                    </label>
                    @foreach ($people as $person)
                        <div data-digits="{{ $person['id'] }}" @if (! $locks || ! $picked($person)) hidden @endif>
                            <label class="label" for="last4-{{ $person['id'] }}">{{ $say('last4_of', ['person' => $person['first']]) }}</label>
                            <input class="field short" id="last4-{{ $person['id'] }}" name="last4[{{ $person['id'] }}]" type="text" inputmode="numeric" dir="ltr" autocomplete="off" maxlength="4" value="{{ $was('last4', $person['id']) }}" @if ($bad('last4', $person['id'])) aria-invalid="true" autofocus @endif>
                            @if ($person['link']?->last4 !== null)<p class="hint">{{ $say('last4_kept', ['digits' => $person['link']->last4]) }}</p>@endif
                        </div>
                    @endforeach
                </div>
            </div>
        </main>
        <aside class="aside" aria-label="{{ $one === null ? $say('they_will_see') : $say('will_see', ['person' => $one['first']]) }}" data-of="whatsapp email link">
            <h2>{{ $one === null ? $say('they_will_see') : $say('will_see', ['person' => $one['first']]) }}</h2>
            @foreach ($languages as $each)
                @php($message = $wrote !== null && $each === $chosen ? $wrote : $in($each, 'to_message', ['name' => $owner[$each]]))
                <div data-see="{{ $each }}" lang="{{ $each }}" dir="{{ $each === 'en' ? 'ltr' : 'rtl' }}">
                    <div class="shows chat" data-of="whatsapp link">
                        <div class="from"><span class="face" aria-hidden="true">{{ $first($owner[$each]) }}</span><span><b>{{ $owner[$each] }}</b><small>{{ $in($each, 'whatsapp') }}</small></span></div>
                        <div class="paper"><div class="bubble">
                            <div class="card">
                                <img src="{{ $preview[$each]['image'] }}" width="1200" height="630" alt="{{ $in($each, 'preview_kind') }}. {{ $in($each, 'preview_ask') }}">
                                <div><b>{{ $preview[$each]['title'] }}</b><small>{{ $preview[$each]['text'] }}</small><small dir="ltr">{{ $site }}</small></div>
                            </div>
                            <p class="said" data-said>{{ $message }}</p>
                            <span class="url">https://{{ $site }}/m/a/…</span>
                        </div></div>
                    </div>
                    <div class="shows mail" data-of="email">
                        <div class="subject"><b>{{ $in($each, 'mail_subject') }}</b><small>{{ $in($each, 'mail_to', ['from' => $owner[$each], 'to' => $one === null ? '…' : $called($one['id'], $each)]) }}</small></div>
                        <div class="in">
                            <p class="said" data-said>{{ $message }}</p>
                            <div class="box"><small>{{ $in($each, 'mail_box', ['name' => $owner[$each]]) }}</small><b>{{ $in($each, 'mail_ask') }}</b></div>
                            <span class="open">{{ $in($each, 'mail_open') }}</span>
                            <small>{{ $in($each, 'mail_foot') }}</small>
                        </div>
                    </div>
                </div>
            @endforeach
        </aside>
    </div>
    <footer class="bar">
        <p class="says" data-of="whatsapp">{{ $say('note_whatsapp') }}</p>
        <p class="says" data-of="email">{{ $say('note_email', ['address' => $ownerEmail]) }}</p>
        <p class="says" data-of="link">{{ $say('note_link') }}</p>
        <p class="says" data-of="pdf">{{ $say('note_pdf') }}</p>
        <p class="says" data-of="word">{{ $say('note_word') }}</p>
        <a class="btn turns" href="{{ $isSent ? $here() : $back }}">@include('madad.send.icon', ['icon' => 'back']){{ $say('back') }}</a>
        <div class="go">
            @foreach ($people as $person)
                <button class="btn main" name="to" value="{{ $person['id'] }}" formtarget="_blank" data-of="whatsapp" data-person="{{ $person['id'] }}" @if (! $picked($person)) hidden @endif>@include('madad.send.icon', ['icon' => 'whatsapp']){{ $one === null ? $say('open_whatsapp_for', ['person' => $person['first']]) : $say('open_whatsapp') }}</button>
                <button class="btn main" name="to" value="{{ $person['id'] }}" data-of="email" data-person="{{ $person['id'] }}" @if (! $picked($person)) hidden @endif @disabled(! $mails)>@include('madad.send.icon', ['icon' => 'email']){{ $say('send_email') }}@if ($one === null): <bdi>{{ $person['first'] }}</bdi>@endif</button>
                <button class="btn main" name="to" value="{{ $person['id'] }}" data-of="link" data-person="{{ $person['id'] }}" @if (! $picked($person)) hidden @endif>@include('madad.send.icon', ['icon' => 'link']){{ $say('get_link') }}@if ($one === null): <bdi>{{ $person['first'] }}</bdi>@endif</button>
            @endforeach
            <a class="btn main" href="{{ $to('file', ['type' => 'pdf']) }}" data-of="pdf" download>@include('madad.send.icon', ['icon' => 'pdf']){{ $say('save_pdf') }}</a>
            <a class="btn main" href="{{ $to('file', ['type' => 'word']) }}" data-of="word" download>@include('madad.send.icon', ['icon' => 'word']){{ $say('save_word') }}</a>
        </div>
    </footer>
</form>
@else
<div class="all">
    @include('madad.send.frame')
    <main class="body"><div class="form">
        @if ($step === 'waiting')
            <h1>{{ count($waiting) === 1 ? $say('title_wait', ['person' => $waiting[0]['first']]) : $say('title_wait_all') }}</h1>
            <p class="t2">{{ $say('nothing_yet') }}</p>
        @else
            <h1>{{ $say($step) }}</h1>
        @endif
        @if ($no !== null)
            <p class="note" role="alert">{{ $say($no->word, ['person' => collect($people)->firstWhere('id', $for)['first'] ?? '']) }}</p>
        @endif
        @foreach ($step === 'waiting' ? $waiting : [] as $person)
            @include('madad.send.waits')
        @endforeach
        <div class="acts">
            <a class="btn" href="{{ $to('file', ['type' => 'pdf']) }}" download>@include('madad.send.icon', ['icon' => 'pdf']){{ $say('save_pdf') }}</a>
            @if (! $inWindow)
                <a class="btn" href="{{ $back }}">{{ $say('to_project') }}</a>
            @endif
        </div>
    </div></main>
</div>
@endif
@include('madad.send.script')
</body>
</html>
