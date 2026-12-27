{{-- A no: one of four reasons and a few words. The first one leads to the changes. --}}
<h1>{{ $say('why') }}</h1>
<p class="t2">{{ $say('why_text') }}</p>
<form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
    <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
    <input type="hidden" name="code" value="{{ $code }}">
    <input type="hidden" name="step" value="no">
    <input type="hidden" name="picks" value="{{ $picks }}">
    @if ($note !== null)
        <p class="note" role="alert" id="note">{{ $say($note) }}</p>
    @endif
    <fieldset class="why" @if ($note === 'no_reason') aria-describedby="note" @endif>
        <legend class="hear">{{ $say('why') }}</legend>
        @foreach ($reasons as $n => $reason)
            <label class="pick"><input type="radio" name="reason" value="{{ $reason }}" required @checked(($wrote['reason'] ?? null) === $reason)><span>{{ $say('reason_'.$n) }}</span></label>
        @endforeach
    </fieldset>
    <label class="ask" for="words">{{ $say('few') }}</label>
    <textarea class="field" id="words" name="words" rows="2" dir="auto" maxlength="{{ $letters }}" @if ($note === 'long') aria-invalid="true" aria-describedby="note" @endif>{{ $wrote['words'] ?? '' }}</textarea>
    <div class="act"><button class="btn main" name="answer" value="no"><span>{{ $say('send_answer') }}</span></button></div>
</form>
<a class="btn" href="{{ $back }}">{{ $say('keep') }}</a>
