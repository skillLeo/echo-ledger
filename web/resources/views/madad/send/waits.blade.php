{{-- What is known about one person who answers, and what the owner can do now. "Sent" stands only where we sent it ourselves. --}}
@php
    $link = $person['link'];
    $way = $link?->sent_by;
    $isDone = in_array($person['answer'], ['yes', 'signed'], true);
    $to_language = in_array($link?->language, $languages, true) ? $link->language : $languages[0];
    $ready = $in($to_language, 'to_reminder', ['name' => $owner[$to_language]]);
    $share = is_string($shares[$person['id']] ?? null) ? $shares[$person['id']] : $in($to_language, 'to_message', ['name' => $owner[$to_language]]);
@endphp
<section class="wait" aria-label="{{ $person['name'] }}">
    <div class="name"><span class="face" aria-hidden="true">{{ $first($person['first']) }}</span><bdi>{{ $person['name'] }}</bdi></div>
    <ul class="facts">
        @if ($way === null)
            <li>@include('madad.send.icon', ['icon' => 'clock']){{ $say('not_sent') }}</li>
        @elseif ($link->mail_failed_at !== null)
            <li class="bad">@include('madad.send.icon', ['icon' => 'email']){{ $say('mail_refused') }}</li>
        @else
            <li>@include('madad.send.icon', ['icon' => $way->value]){{ $say(['whatsapp' => 'opened_whatsapp', 'email' => 'sent_email', 'link' => 'made_link'][$way->value], ['when' => $when($person['sent_at'])]) }}</li>
        @endif
        @if ($way !== null)
            <li>@include('madad.send.icon', ['icon' => 'eye']){{ $person['opened_at'] === null ? $say('not_opened') : $say('opened', ['when' => $when($person['opened_at'])]) }}</li>
        @endif
        @if ($isDone)
            <li class="good">@include('madad.send.icon', ['icon' => 'check']){{ $say('said_yes') }}</li>
        @elseif ($person['answer'] !== null)
            <li class="good">@include('madad.send.icon', ['icon' => 'check']){{ $say('has_answered') }}</li>
        @endif
    </ul>

    @if ($person['asks'] === 'press')
        <div class="asks">
            <b>{{ $say('press_question') }}</b>
            <p>{{ $say('press_text') }}</p>
            <div class="acts">
                <form method="post" action="{{ $to('pressed') }}">@csrf<button class="btn" name="to" value="{{ $person['id'] }}">{{ $say('press_yes') }}</button></form>
                <form method="post" action="{{ $to('send.press') }}" target="_blank">@csrf
                    @foreach (['seen' => $seen, 'press' => $press, 'how' => 'whatsapp', 'language' => $to_language, 'phone['.$person['id'].']' => $person['phone']] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                    <button class="btn main" name="to" value="{{ $person['id'] }}">@include('madad.send.icon', ['icon' => 'whatsapp']){{ $say('press_no') }}</button>
                </form>
            </div>
        </div>
    @elseif ($person['asks'] === 'reminder' && $person['reminder'] === 'now')
        <div class="asks">
            <b>{{ $say('remind_question') }}</b>
            <p>{{ $say('remind_text') }}</p>
            <form method="post" action="{{ $to('send.press') }}" @if ($way->value === 'whatsapp') target="_blank" @endif>@csrf
                @foreach (['seen' => $seen, 'press' => $press, 'how' => $way->value, 'language' => $to_language, 'reminder' => '1', 'email['.$person['id'].']' => $person['email']] as $name => $value)<input type="hidden" name="{{ $name }}" value="{{ $value }}">@endforeach
                <textarea class="field" name="message" rows="3" maxlength="{{ \App\Services\Madad\Sending\SendPage::LETTERS }}" lang="{{ $to_language }}" dir="auto" aria-label="{{ $say('message') }}">{{ $for === $person['id'] && $wrote !== null ? $wrote : $ready }}</textarea>
                @if ($to_language !== $language)<p class="hint">{{ $say('means') }} {{ $in($language, 'to_reminder', ['name' => $owner[$language] ?? $owner[$languages[0]]]) }}</p>@endif
                @if ($way->value === 'whatsapp')
                    <label class="label" for="phone-{{ $person['id'] }}">{{ $say('phone_of', ['person' => $person['first']]) }}</label>
                    <input class="field" id="phone-{{ $person['id'] }}" name="phone[{{ $person['id'] }}]" type="tel" dir="ltr" autocomplete="off" maxlength="40" value="{{ $was('phone', $person['id'], $person['phone']) }}" @if ($bad('phone', $person['id'])) aria-invalid="true" @endif>
                    <p class="hint">{{ $say('phone_hint') }}</p>
                @endif
                <button class="btn main" name="to" value="{{ $person['id'] }}">@include('madad.send.icon', ['icon' => $way->value]){{ $say(['whatsapp' => 'open_whatsapp', 'email' => 'remind_email', 'link' => 'remind_link'][$way->value]) }}</button>
            </form>
        </div>
    @elseif ($person['asks'] === 'reminder')
        <p class="note">{{ $person['reminder'] === 'enough' ? $say('remind_enough') : $say($person['reminder'] === 'night' ? 'remind_night' : 'remind_day_off', ['when' => $when($person['reminder_from'])]) }}</p>
    @endif

    @if ($person['address'] !== null && ! $isDone)
        <span class="linked" aria-label="{{ $say('the_link', ['person' => $person['first']]) }}">{{ $person['address'] }}</span>
        <div class="acts">
            <button class="btn" type="button" hidden data-copy="{{ $person['address'] }}" data-done="{{ $say('copied') }}">@include('madad.send.icon', ['icon' => 'link'])<span>{{ $say('copy') }}</span></button>
            <button class="btn" type="button" hidden data-share="{{ $share."\n".$person['address'] }}">@include('madad.send.icon', ['icon' => 'share']){{ $say('share') }}</button>
            <a class="btn" href="{{ $here(['again' => $person['id']]) }}">{{ $say('again') }}</a>
        </div>
    @elseif (! $isDone)
        <div class="acts"><a class="btn main" href="{{ $here(['again' => $person['id']]) }}">{{ $say('send_now') }}</a></div>
    @endif
</section>
