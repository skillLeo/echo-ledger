{{--
    Signed out (since v2.1): the sign-in page's language, each name written in its own language. Picking one keeps it in
    a cookie for the signed-out pages only (VisitorLanguage); once signed in, the account's console language applies.
    Since launch (2.3) in the caption pair, as the website's switch: English in the caption size, Urdu in the Urdu
    caption's size (tokens/), so "اردو" reads as large as "English"; in its face where the page loads it (Urdu pages),
    the system's Urdu face on English ones.
--}}
<nav aria-label="{{ __('Language') }}" data-visitor-language
    style="display:flex;justify-content:center;align-items:baseline;gap:16px;padding:16px 0 24px;font-size:12px;line-height:16px;color:var(--text-muted)">
    @foreach (\App\Http\Middleware\VisitorLanguage::NAMES as $code => $name)
        @php($face = $code !== 'ur' ? '' : (app()->isLocale('ur') ? "font-family:'EchoLedger Nastaliq',system-ui,-apple-system,'Segoe UI',Roboto,sans-serif;" : '').'font-size:14px;line-height:28px;')
        @if (app()->isLocale($code))
            <span lang="{{ $code }}" aria-current="true" style="{!! $face !!}font-weight:600;color:var(--text)">{{ $name }}</span>
        @else
            <a href="{{ request()->fullUrlWithQuery(['lang' => $code]) }}" lang="{{ $code }}" hreflang="{{ $code }}" style="{!! $face !!}text-decoration:underline">{{ $name }}</a>
        @endif
    @endforeach
</nav>
