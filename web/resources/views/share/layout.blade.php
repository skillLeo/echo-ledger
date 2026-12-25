<!doctype html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale()) ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', __('Shared transcript')) · @brand</title>
    {{-- The preview a chat app shows for a shared link, as WhatsApp, Slack or iMessage fetch the page: the same for every
         /s/, /p/ and /r/ link and for every state of one, with no recording or project title, no name and no transcript.
         No og:url either: the link's address holds its token. In the visitor's language, as the page is. --}}
    @php($previewTitle = __('Shared on :app', ['app' => \App\Support\Brand::name()]))
    @php($previewText = __('Someone shared this link with you on :app.', ['app' => \App\Support\Brand::name()]))
    <meta name="description" content="{{ $previewText }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="@brand">
    <meta property="og:title" content="{{ $previewTitle }}">
    <meta property="og:description" content="{{ $previewText }}">
    <meta property="og:image" content="{{ asset('og-share.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="{{ $previewTitle }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $previewTitle }}">
    <meta name="twitter:description" content="{{ $previewText }}">
    <meta name="twitter:image" content="{{ asset('og-share.png') }}">
    <link rel="icon" type="image/svg+xml" href="{{ asset('favicon.svg') }}">
    <link rel="alternate icon" href="{{ asset('favicon.ico') }}">
    <style>
        /* Urdu in Nastaliq, Arabic in Naskh (Noto, OFL: public/fonts); only Arabic-script letters use them. */
        @font-face { font-family: "EL Nastaliq"; src: url("{{ asset('fonts/noto-nastaliq-urdu-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
        @font-face { font-family: "Noto Naskh Arabic"; src: url("{{ asset('fonts/noto-naskh-arabic-arabic.woff2') }}") format("woff2"); font-weight: 400 700; font-display: swap; unicode-range: U+0600-06FF, U+0750-077F, U+0870-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC; }
        [lang="ur"] .line { font-family: "EL Nastaliq", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", sans-serif; line-height: 2.1; }
        [lang="ar"] .line { font-family: "Noto Naskh Arabic", system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", sans-serif; line-height: 1.8; }
        /* The brand's tokens (resources/css/tokens.css), light and dark as the system is: the teal accent, and the
           speakers as in the console (me in the accent, the other side in the text colour). */
        :root { --text: #1A1A1A; --muted: #5C5C58; --line: #E4E4E0; --bg: #FAFAF9; --card: #FFFFFF; --me: #0F6E6A; --client: #1A1A1A; --brand: #0F6E6A; --accent: #0F6E6A; --on-accent: #FFFFFF; --focus: #138781; --success: #0E7654; --danger: #B42318; }
        @media (prefers-color-scheme: dark) {
            :root { --text: #EDEDED; --muted: #A1A1A6; --line: #2C2C31; --bg: #111113; --card: #18181B; --me: #3FB8AF; --client: #EDEDED; --brand: #3FB8AF; --accent: #3FB8AF; --on-accent: #0B1F1E; --focus: #3FB8AF; --success: #4ADE80; --danger: #F97066; }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 15px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, "Noto Sans", "EL Nastaliq", "Noto Sans Devanagari", sans-serif; }
        main { max-width: 760px; margin: 0 auto; padding: 32px 16px 48px; }
        .card { background: var(--card); border: 1px solid var(--line); border-radius: 16px; padding: 24px; }
        h1 { font-size: 22px; line-height: 1.3; margin: 0 0 6px; overflow-wrap: anywhere; }
        /* Urdu letters reach far up and down: in 1.3 the second line of a heading runs into the first. */
        h1:dir(rtl) { line-height: 1.9; }
        body:lang(ur) { line-height: 1.9; }
        .muted { color: var(--muted); }
        .facts { color: var(--muted); margin: 0 0 18px; font-size: 14px; }
        .line { margin: 0 0 12px; overflow-wrap: anywhere; }
        .at { color: var(--muted); font-variant-numeric: tabular-nums; margin-inline-end: 10px; font-size: 13px; }
        .who { font-weight: 600; margin-inline-end: 6px; }
        .spk-1 { color: var(--me); } .spk-2 { color: var(--client); }
        audio { width: 100%; margin: 0 0 20px; color-scheme: light dark; }
        form { display: grid; gap: 12px; max-width: 360px; }
        input[type=password] { font: inherit; padding: 10px 12px; border-radius: 10px; border: 1px solid var(--line); background: var(--bg); color: var(--text); }
        button { font: inherit; font-weight: 600; padding: 10px 14px; border-radius: 10px; border: 0; background: var(--brand); color: var(--on-accent); cursor: pointer; }
        .error { color: var(--danger); margin: 0; }
        footer { margin-top: 18px; font-size: 13px; color: var(--muted); text-align: center; }
        a { color: var(--accent); }
        .button { display: inline-block; font-weight: 600; padding: 10px 14px; border-radius: 10px; background: var(--brand); color: var(--on-accent); text-decoration: none; }
        a:focus-visible, button:focus-visible, input:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
        .actions { margin: 0 0 18px; }
        .crumbs { margin: 0 0 12px; font-size: 14px; }
        .list { list-style: none; margin: 0; padding: 0; }
        .list li { display: grid; gap: 2px; padding: 12px 0; border-top: 1px solid var(--line); overflow-wrap: anywhere; }
        .list li:first-child { border-top: 0; }
        /* A name keeps its own direction (dir=auto) and starts where the page does: "Retainer check-in" stands on the right in Urdu. */
        h1[dir="auto"], .list a[dir="auto"] { display: block; text-align: left; }
        [dir="rtl"] h1[dir="auto"], [dir="rtl"] .list a[dir="auto"] { text-align: right; }
        .list .muted { font-size: 13px; }
        .open-app { margin: 14px 0 0; text-align: center; font-size: 14px; }
        .brand { display: flex; align-items: center; gap: 7px; margin: 0 0 16px; font-weight: 600; font-size: 18px; letter-spacing: -0.4px; }
    </style>
</head>
<body>
<main>
    <p class="brand"><img src="{{ asset('mark.svg') }}" width="24" height="24" alt="">@brand</p>
    @yield('content')
    @isset($pageUrl)
        {{-- Opens the page in the desktop app when it is installed (the phone opens these links itself). --}}
        <p class="open-app"><a href="echoledger://open?link={{ rawurlencode($pageUrl) }}">{{ __('Open in :app', ['app' => \App\Support\Brand::name()]) }}</a></p>
    @endisset
    <footer>@yield('footer', __('Shared with :app · view only', ['app' => \App\Support\Brand::name()]))</footer>
</main>
</body>
</html>
