{{-- Only a question. It is kept as "I want to talk first" with its words: no change, and no yes. --}}
<h1>{{ $say('question_title') }}</h1>
<p class="t2">{{ $say('question_text') }} @if ($list->changes !== [] || $answered === 'changes'){{ $say('question_replaces') }}@endif</p>
<form id="page" method="post" action="{{ $here(['lang' => $language]) }}">
    @include('agreement.after.kept')
    <input type="hidden" name="step" value="question">
    <input type="hidden" name="reason" value="{{ $reasons[2] }}">
    @if ($note !== null)
        <p class="note" role="alert" id="note">{{ $say($note) }}</p>
    @endif
    <textarea class="field" id="words" name="words" rows="4" dir="auto" maxlength="{{ $letters }}" required aria-label="{{ $say('question_title') }}" @if (in_array($note, ['no_question', 'long'], true)) aria-invalid="true" aria-describedby="note" @endif>{{ $wrote['words'] ?? '' }}</textarea>
    <div class="act"><button class="btn main" name="answer" value="no">@include('agreement.after.icon', ['icon' => 'send'])<span>{{ $say('send') }}</span></button></div>
</form>
<form id="edit" method="post" action="{{ $here(['lang' => $language]) }}">
    @include('agreement.after.kept')
    <button class="btn" name="do" value="list">{{ $say('keep') }}</button>
</form>
