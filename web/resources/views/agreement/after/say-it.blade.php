{{-- "Say it" beside writing. It stands here only when somebody would hear it now; else the page has no such button. It belongs to the other form of the page, so Enter never means it. --}}
@if (app(App\Services\Madad\Voice\PageVoices::class)->isOfferedOn((string) request()->route('token')))
    @php($spoken = (require resource_path('views/agreement/after/voice-words.php'))[$language])
    <button class="btn speak" form="edit" formaction="{{ $address }}/voice?{{ http_build_query(['lang' => $language]) }}" name="do" value="say:{{ $which }}">@include('agreement.after.icon', ['icon' => 'mic'])<span>{{ $spoken['say_it'] }}</span></button>
@endif
