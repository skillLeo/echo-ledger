{{-- The door of a page after a call in a window of the app (App\Http\Controllers\Madad\PageWindowController): seen for a moment, or by whoever opens it anywhere else. --}}
<!doctype html>
<html lang="{{ $language }}" dir="{{ $dir }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="color-scheme" content="light dark">
    <title>{{ $say('title') }}</title>
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    @php($hasUrdu = $language === 'ur')
    @include('madad.check.look')
</head>
<body>
<div class="all"><main class="body"><p class="t2" id="says" role="status">{{ $say('only_app') }}</p></main></div>
<form method="post" action="{{ \App\Http\Middleware\OwnWindow::PATH }}" id="enter" hidden>
    @csrf
    <input type="hidden" name="secret"><input type="hidden" name="proof"><input type="hidden" name="how"><input type="hidden" name="lang" value="{{ $language }}">
</form>
<script nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
(() => {
    // The secret stands in the address, what proves this window comes from the app (page_window.rs). Neither stays here.
    const form = document.getElementById('enter'), secret = location.hash.slice(1), { proof = '', how = '' } = window.madadWindow ?? {};
    history.replaceState(null, '', location.pathname);
    if (!secret || !proof) return;
    document.getElementById('says').textContent = @json($say('opening'));
    Object.assign(form.elements.secret, { value: secret });
    Object.assign(form.elements.proof, { value: proof });
    Object.assign(form.elements.how, { value: how });
    form.submit();
})();
</script>
</body>
</html>
