{{--
    The row while elPrepVoice records (assist-prep-voice-script), in place of the composer's or the quick question's:
    Cancel, a dot with "Recording…", the time and the plan's longest, the microphone's level, then Stop (it sends the
    voice note) or, for a spoken answer, Done (its words come back into the field). Under it, why the microphone could
    not start.
--}}
<div class="el-prep-recording" x-show="recording" x-cloak role="group" aria-label="{{ __('Recording…') }}">
    <button type="button" class="el-text-btn" x-on:click="cancel()" x-bind:disabled="state === 'sending'"
        @if (! $answer) aria-label="{{ __('Cancel the voice note') }}" @endif>{{ __('Cancel') }}</button>
    <span class="el-prep-rec-state">
        <span class="el-prep-rec-dot" aria-hidden="true"></span>
        <span class="el-prep-rec-words" x-text="state === 'sending' ? @js($answer ? __('Reading your answer…') : __('Uploading…')) : @js(__('Recording…'))">{{ __('Recording…') }}</span>
        {{-- A timer: read when asked, not every second; in its own order in Urdu too. --}}
        <span class="el-tabular" role="timer" dir="ltr" x-bind:aria-label="timerLabel()" x-text="clock(seconds) + ' / ' + clock(max)"></span>
        <span class="el-prep-level" aria-hidden="true">
            <span x-bind:data-on="level >= 1 ? '' : null"></span><span x-bind:data-on="level >= 2 ? '' : null"></span><span x-bind:data-on="level >= 3 ? '' : null"></span><span x-bind:data-on="level >= 4 ? '' : null"></span><span x-bind:data-on="level >= 5 ? '' : null"></span>
        </span>
    </span>
    <button type="button" class="el-pill el-pill-sm el-pill-primary" x-ref="stop" x-on:click="stop()" x-bind:disabled="state === 'sending'"
        @if (! $answer) title="{{ __('Send the voice note') }}" @endif>{{ $answer ? __('Done') : __('Stop') }}</button>
</div>
<p class="el-caption el-prep-voice-error" role="alert" x-show="error" x-text="error" x-cloak></p>
