{{-- What is different, in their own words. It is saved as a no with the first reason, until AG-08 changes the lines themselves. --}}
<h1>{{ $say('different') }}</h1>
<p class="t2">{{ $say('different_text') }}</p>
<form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
    <input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
    <input type="hidden" name="code" value="{{ $code }}">
    <input type="hidden" name="step" value="change">
    <input type="hidden" name="reason" value="{{ $reasons[0] }}">
    @if ($note !== null)
        <p class="note" role="alert" id="note">{{ $say($note) }}</p>
    @endif
    <label class="ask" for="words">{{ $say('fix') }}</label>
    <textarea class="field" id="words" name="words" rows="4" dir="auto" maxlength="{{ $letters }}" required @if (in_array($note, ['no_words', 'long'], true)) aria-invalid="true" aria-describedby="note" @endif>{{ $wrote['words'] ?? '' }}</textarea>
    <div class="act"><button class="btn main" name="answer" value="no"><span>{{ $say('send') }}</span></button></div>
</form>
<a class="btn" href="{{ $back }}">{{ $say('keep') }}</a>
