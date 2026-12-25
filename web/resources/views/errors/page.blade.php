{{--
    The error pages (404, 403, 419, 429, 500, 503; each file includes this one with its $code): what happened in one
    sentence, what to do next and one main button, with the error's number small for support. They stand alone: no
    built assets, no database and no signed-in person needed, so they still show when the rest of the site cannot. The colours and sizes are the tokens'
    (resources/css/tokens.css, read here), light or dark as the system is; Urdu reads right to left.
--}}
@php
    // Nothing chose a language yet (an address no route knows runs before the language middleware): the browser's.
    if (app()->getLocale() === config('app.locale') && request()->getPreferredLanguage(['en', 'ur']) === 'ur') {
        app()->setLocale('ur');
    }
    $locale = app()->getLocale();
    $rtl = in_array($locale, ['ur', 'ar'], true);
    // The standard words for the number (404 Not Found), in English as support reads them.
    $reason = \Symfony\Component\HttpFoundation\Response::$statusTexts[$code] ?? 'Page Expired';
    // Where the main button goes: the Library for someone signed in, else the site's home page. Read carefully: the
    // page may be showing because the database or the session is down.
    $signedIn = rescue(fn (): bool => auth()->check(), false, false);
    $home = $signedIn ? url('/app/sessions') : url('/');
    // Try again: the same address for a page that was opened, the page before for a form that was sent, but only when
    // that page is on this site (the page before comes from the Referer, which another site can set).
    $origin = fn (string $url): array => [parse_url($url, PHP_URL_SCHEME), parse_url($url, PHP_URL_HOST), parse_url($url, PHP_URL_PORT)];
    $before = url()->previous($home);
    $retry = request()->isMethod('GET') ? request()->fullUrl() : ($origin($before) === $origin(url('/')) ? $before : $home);
    $label = [
        'home' => $signedIn ? __('Go to your Library') : __('Go to the home page'),
        'retry' => __('Try again'),
        'reopen' => __('Open the page again'),
    ];
    $href = ['home' => $home, 'retry' => $retry, 'reopen' => $retry];
    $waits = $code === 503 && request()->isMethod('GET');
    // Each page: its title, what to do next, its main button and maybe a second one.
    [$title, $text, $main, $second] = match ($code) {
        // Another account's recording, or a page a member's role leaves out (Projects, Devices, Upgrade): one sentence for both.
        403 => [__('You can\'t open this page'), __('It belongs to another account or workspace, or your role here doesn\'t include it. Sign in with the account it was shared with, or ask the workspace\'s owner.'), 'home', null],
        419 => [__('This page was open for too long'), __('For your safety it has expired, and what you did last was not saved. Open the page again and try once more.'), 'reopen', null],
        429 => [__('Too many tries in a short time'), __('Wait a minute, then try again.'), 'retry', null],
        500 => [__('Something went wrong on our side'), __('It wasn\'t something you did. Try again in a moment; if it keeps happening, write to us.'), 'retry', 'home'],
        // A deploy takes seconds: a page that was opened tries its address again by itself (the refresh in the head). A
        // button's request answered inside the console's error box keeps the Try again button only.
        503 => [__('We\'ll be back in a few minutes'), $waits ? __('We\'re making the service better. Your recordings are safe, and this page opens by itself as soon as we\'re back.') : __('We\'re making the service better. Your recordings are safe; try again shortly.'), 'retry', null],
        default => [__('We can\'t find that page'), __('The link may be old, or the page has moved. Check the address, or start again from here.'), 'home', null],
    };
    $support = (string) config('echoledger.site.support_email');
    $tokens = rescue(fn (): string => (string) file_get_contents(resource_path('css/tokens.css')), '', false);
    // The mark beside the name, drawn into the page so it shows even when nothing else can be loaded.
    $mark = rescue(fn (): string => trim((string) file_get_contents(public_path('mark.svg'))), '', false);
    $mark = $mark === '' ? '' : (string) preg_replace('/<svg[^>]*>/', '<svg class="err-mark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64" aria-hidden="true" focusable="false">', $mark, 1);
@endphp
<!doctype html>
<html lang="{{ str_replace('_', '-', $locale) }}" dir="{{ $rtl ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · @brand</title>
    @if ($waits)
        <meta http-equiv="refresh" content="10;url={{ $retry }}">
    @endif
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <style>
        {!! $tokens !!}
        @font-face { font-family: "EchoLedger Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+FB50-FDFF, U+FE70-FEFF; }
        *, *::before, *::after { box-sizing: border-box; }
        html { color-scheme: light dark; }
        body {
            margin: 0;
            min-height: 100vh;
            display: grid;
            place-items: center;
            padding: var(--el-space-24) var(--el-space-16);
            background-color: var(--el-role-bg-canvas);
            color: var(--el-role-text-primary);
            font-family: var(--el-text-body-font);
            font-size: var(--el-text-body-size);
            line-height: var(--el-text-body-line);
            -webkit-font-smoothing: antialiased;
        }
        main { width: 100%; max-width: calc(var(--el-space-40) * 11); text-align: center; }
        .err-brand { display: inline-flex; align-items: center; gap: var(--el-space-8); margin: 0 0 var(--el-space-32); color: var(--el-role-text-primary); font-family: var(--el-text-title-s-font); font-size: var(--el-text-title-s-size); line-height: var(--el-text-title-s-line); font-weight: var(--el-text-title-s-weight); text-decoration: none; }
        .err-mark { flex: none; width: var(--el-space-24); height: var(--el-space-24); }
        h1 { margin: 0 0 var(--el-space-8); font-size: var(--el-text-title-m-size); line-height: var(--el-text-title-m-line); font-weight: var(--el-text-title-m-weight); }
        .err-text { margin: 0 0 var(--el-space-24); color: var(--el-role-text-secondary); }
        .err-actions { display: flex; flex-wrap: wrap; justify-content: center; gap: var(--el-space-12); }
        .err-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: var(--el-space-40);
            padding: 0 var(--el-space-16);
            border: var(--el-border-hairline) solid var(--el-role-border-default);
            border-radius: var(--el-radius-md);
            color: var(--el-role-text-primary);
            font-weight: 500;
            text-decoration: none;
            transition: background-color var(--el-motion-fast) var(--el-motion-ease-out);
        }
        .err-btn:hover { background-color: var(--el-role-bg-subtle); }
        .err-btn-primary { border-color: var(--el-role-accent-default); background-color: var(--el-role-accent-default); color: var(--el-role-text-on-accent); font-weight: 600; }
        .err-btn-primary:hover { border-color: var(--el-role-accent-hover); background-color: var(--el-role-accent-hover); }
        .err-btn:focus-visible { outline: var(--el-focus-width) solid var(--el-role-accent-focus); outline-offset: var(--el-focus-offset); }
        .err-foot { margin: var(--el-space-32) 0 0; color: var(--el-role-text-secondary); font-size: var(--el-text-caption-size); line-height: var(--el-text-caption-line); }
        .err-foot a { color: var(--el-role-accent-text); }
        .err-code { font-variant-numeric: tabular-nums; }
        [dir="rtl"] body { font-family: var(--el-text-urdu-body-font); font-size: var(--el-text-urdu-body-size); line-height: var(--el-text-urdu-body-line); }
        [dir="rtl"] h1 { font-family: var(--el-text-urdu-title-m-font); line-height: var(--el-text-urdu-title-m-line); }
        .err-brand:focus-visible { outline: var(--el-focus-width) solid var(--el-role-accent-focus); outline-offset: var(--el-focus-offset); border-radius: var(--el-radius-sm); }
        @media (pointer: coarse) { .err-btn { min-height: calc(var(--el-space-4) * 11); } }
        @media (prefers-reduced-motion: reduce) { .err-btn { transition: none; } }
    </style>
</head>
<body>
    <main>
        <a class="err-brand" href="{{ $home }}" dir="ltr">{!! $mark !!}@brand</a>
        <h1>{{ $title }}</h1>
        <p class="err-text">{{ $text }}</p>
        <div class="err-actions">
            <a class="err-btn err-btn-primary" href="{{ $href[$main] }}">{{ $label[$main] }}</a>
            @if ($second !== null)
                <a class="err-btn" href="{{ $href[$second] }}">{{ $label[$second] }}</a>
            @endif
        </div>
        <p class="err-foot">
            <span class="err-code" dir="ltr" lang="en">{{ $code }} {{ $reason }}</span>
            @if ($support !== '')
                · {{ __('Need help?') }} <a href="mailto:{{ $support }}" dir="ltr">{{ $support }}</a>
            @endif
        </p>
    </main>
</body>
</html>
