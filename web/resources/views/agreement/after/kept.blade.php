{{-- What every step of the changes hands to the next one: the text that was read, and the list so far. Nothing of it is saved, and none of it is ever in an address. --}}
<input type="hidden" name="fingerprint" value="{{ $fingerprint }}">
<input type="hidden" name="code" value="{{ $code }}">
<input type="hidden" name="changes" value="{{ $list->json() }}">
<input type="hidden" name="picks" value="{{ $picks }}">
<input type="hidden" name="files" value="{{ $files->implode('id', ',') }}">
<input type="hidden" name="name" value="{{ $named }}">
