{{-- The PDF of an agreed page is not there yet (App\Http\Controllers\AgreementPaperController). It asks for it once by itself. --}}
<!DOCTYPE html>
<html lang="{{ $language }}" dir="{{ $language === 'en' ? 'ltr' : 'rtl' }}">
<head>
    @include('papers.look')
    <title>{{ $t[$isLate ? 'slow' : 'making'] }}</title>
</head>
<body>
<main role="status">
    <span class="ring" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8zM14 3v5h5"/></svg></span>
    <h1>{{ $t[$isLate ? 'slow' : 'making'] }}</h1>
    <p class="t2">{{ $t[$isLate ? 'slow_text' : 'making_text'] }}</p>
    @if (! $isAsked || $isLate)
        <form class="act" method="post" action="{{ $pdf }}" id="make"><button class="btn main" type="submit">{{ $t['make'] }}</button></form>
    @endif
    <p class="act"><a class="btn" href="{{ $page }}">{{ $t['back'] }}</a></p>
</main>
@if (! $isAsked)
    <script nonce="{{ Vite::cspNonce() }}">document.getElementById('make').submit();</script>
@endif
</body>
</html>
