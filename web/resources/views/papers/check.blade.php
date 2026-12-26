{{--
    Whether a PDF is the original (App\Http\Controllers\CheckFileController). With a script the file is read here in the browser
    and only its SHA-256 and the mark in it are sent; without one the form sends the file. Nothing is kept either way.
--}}
<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $language === 'en' ? 'ltr' : 'rtl' }}">
<head>
    @include('papers.look')
    <title>{{ $answer === null ? $t['check_title'] : $t[$answer['is']] }}</title>
</head>
<body>
<header class="top">
    <span class="mark" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M15.5 9.2a3.4 3.4 0 1 0-3.2 4.9c2.2 0 3.5-1.7 3.5-4M12.3 14.1H8.7c-1.5 0-2.2 1-2.2 2.6V19"/></svg></span>
    <nav class="langs">
        @foreach (['en' => 'English', 'ar' => 'العربية', 'ur' => 'اردو'] as $code => $name)
            <a @class(['lang', 'on' => $code === $language]) lang="{{ $code }}" hreflang="{{ $code }}" href="{{ route('papers.check', ['lang' => $code]) }}" @if ($code === $language) aria-current="true" @endif>{{ $name }}</a>
        @endforeach
    </nav>
</header>
<main>
    @if ($answer === null)
        <h1>{{ $t['check_title'] }}</h1>
        <p class="t2">{{ $t['check_text'] }}</p>
        <p class="note" role="alert" id="empty" @if (! $isEmpty) hidden @endif>{{ $t['no_file'] }}</p>
        <form method="post" action="{{ route('papers.check.file') }}" enctype="multipart/form-data" id="check">
            <input type="hidden" name="lang" value="{{ $language }}">
            <div class="drop" id="drop">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8zM14 3v5h5M12 17v-6M9.5 13.5 12 11l2.5 2.5"/></svg>
                <p>{{ $t['drop'] }}</p>
                <input class="file" type="file" name="file" id="file" accept="application/pdf,.pdf" aria-label="{{ $t['choose'] }}">
                <label class="btn main choose" for="file">{{ $t['choose'] }}</label>
                <button class="btn main send" type="submit">{{ $t['check'] }}</button>
            </div>
        </form>
        <p class="t2">{{ $t['not_kept'] }}</p>
        <script nonce="{{ Vite::cspNonce() }}">
            (function () {
                if (!window.crypto || !crypto.subtle || !window.FileReader || !window.Uint8Array) { return; }
                var form = document.getElementById('check'), drop = document.getElementById('drop'), file = document.getElementById('file'), empty = document.getElementById('empty');
                document.documentElement.classList.add('js');
                function send(sha256, mark) {
                    var values = { sha256: sha256, mark: mark }, name, field;
                    for (name in values) { field = document.createElement('input'); field.type = 'hidden'; field.name = name; field.value = values[name]; form.appendChild(field); }
                    file.disabled = true;
                    form.submit();
                }
                function look(one) {
                    if (!one) { empty.hidden = false; return; }
                    var reader = new FileReader();
                    reader.onerror = function () { empty.hidden = false; };
                    reader.onload = function () {
                        var bytes = new Uint8Array(reader.result), text = '', i;
                        for (i = 0; i < bytes.length; i += 1) { if (bytes[i] !== 0) { text += String.fromCharCode(bytes[i]); } }
                        var found = /{{ App\Services\Madad\Papers\PaperPdf::MARK }}([0-9a-f]{32})/.exec(text);
                        crypto.subtle.digest('SHA-256', reader.result).then(function (hash) {
                            send(Array.prototype.map.call(new Uint8Array(hash), function (b) { return ('0' + b.toString(16)).slice(-2); }).join(''), found ? found[1] : '');
                        });
                    };
                    reader.readAsArrayBuffer(one);
                }
                file.addEventListener('change', function () { look(file.files[0]); });
                form.addEventListener('submit', function (e) { e.preventDefault(); look(file.files[0]); });
                ['dragenter', 'dragover', 'dragleave', 'drop'].forEach(function (name) {
                    window.addEventListener(name, function (e) {
                        e.preventDefault();
                        drop.classList.toggle('over', name === 'dragenter' || name === 'dragover');
                        if (name === 'drop') { look(e.dataTransfer.files[0]); }
                    });
                });
            })();
        </script>
    @else
        <span class="ring {{ $answer['is'] }}" aria-hidden="true"><svg viewBox="0 0 24 24">
            @switch ($answer['is'])
                @case('original')<path d="M5 12.5 10 17.5 19.5 7"/>@break
                @case('changed')<path d="M12 6v8M12 18v.01"/>@break
                @default<path d="M9 9.5a3 3 0 1 1 4.5 2.600c-.9.5-1.5 1-1.5 2.100M12 18v.01"/>
            @endswitch
        </svg></span>
        <h1 class="{{ $answer['is'] }}">{{ $t[$answer['is']] }}</h1>
        <p class="t2">{{ str_replace(':version', (string) $answer['version'], $t[$answer['is'].'_text']) }}</p>
        <p class="act"><a class="btn" href="{{ route('papers.check', ['lang' => $language]) }}">{{ $t['another'] }}</a></p>
        <p class="t2">{{ $t['not_kept'] }}</p>
    @endif
</main>
</body>
</html>
