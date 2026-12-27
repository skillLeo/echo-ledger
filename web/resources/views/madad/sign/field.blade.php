{{--
    The field to sign in, for the owner and for the other person: drawn with a finger or a mouse, or typed. Without a script it is
    typed. What is drawn goes as points and not as a picture (Signing\Handwriting). $t: the words. $drawn, $letters: what came back.
--}}
<fieldset class="signs" id="signs">
    <legend class="hear">{{ $t('here') }}</legend>
    <div class="ways2" hidden>
        <label><input type="radio" name="way" value="draw" disabled><span>{{ $t('draw') }}</span></label>
        <label><input type="radio" name="way" value="type" checked><span>{{ $t('type') }}</span></label>
    </div>
    <div class="ink" hidden>
        <canvas width="1000" height="320" role="img" aria-label="{{ $t('field') }}"></canvas>
        <button class="wipe" type="button">{{ $t('clear') }}</button>
    </div>
    <div class="typed">
        <label class="lab" for="letters">{{ $t('letters') }}</label>
        <input class="field" id="letters" name="letters" type="text" dir="auto" maxlength="80" autocomplete="off" value="{{ $letters }}" @if (($bad ?? null) === 'letters') aria-invalid="true" aria-describedby="note" @endif>
        <p class="hand" dir="auto" aria-hidden="true">{{ $letters }}</p>
    </div>
    <input type="hidden" name="drawn" value="{{ $drawn }}">
</fieldset>
