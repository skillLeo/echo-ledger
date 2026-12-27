{{-- The files beside the changes: their names and sizes, and a button to add one, which is shown only where a script can send it. Nothing is read out of a file. --}}
@if ($canEdit || $files->isNotEmpty())
    <section class="files" id="files"@if ($canEdit && $files->isEmpty()) hidden @endif>
        <h2 class="h2">{{ $say('files') }}</h2>
        @if ($files->isNotEmpty())
            <ul>
                @foreach ($files as $file)
                    <li>
                        @include('agreement.after.icon', ['icon' => 'file'])
                        <span class="in"><bdi>{{ $file->name }}</bdi> <span class="s"><bdi dir="ltr">{{ Illuminate\Support\Number::fileSize($file->size_bytes, maxPrecision: 1) }}</bdi></span></span>
                        @if ($canEdit)
                            <button class="small" form="edit" name="do" value="nofile:{{ $file->id }}">{{ $say('file_out') }}<span class="hear"> {{ $file->name }}</span></button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
        @if ($canEdit)
            @if ($files->count() < $mostFiles)
                <label class="btn" id="attach" hidden>@include('agreement.after.icon', ['icon' => 'plus'])<span>{{ $say('add_file') }}</span><input id="file" type="file" multiple accept=".pdf,.docx,.txt,.png,.jpg,.jpeg,.webp" aria-describedby="file-rules"></label>
                <p class="t2" id="file-rules">{{ $say('file_rules') }}</p>
            @endif
            <progress id="file-bar" max="1" value="0" hidden aria-label="{{ $say('file_comes') }}"></progress>
            <p class="note" id="file-note" role="status" hidden></p>
        @endif
    </section>
@endif
