{{-- What every step for a voice hands to the next one: the list as it would be sent, the one from before they spoke, the message, and what they answered. --}}
@include('agreement.after.kept')
<input type="hidden" name="before" value="{{ $before->json() }}">
<input type="hidden" name="voice" value="{{ $voice?->id }}">
<input type="hidden" name="said" value="{{ $answers }}">
