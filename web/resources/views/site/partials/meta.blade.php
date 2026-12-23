{{--
    Every site page's description, its one address for search engines (canonical: the page without its query), and
    the preview a link shows when it is shared on WhatsApp, LinkedIn or X (Open Graph and Twitter card): the page's
    title and description over the product's picture. A page gives its own line with @section('description', '…').
    yieldContent() hands both back escaped already, so they are printed as they are. Only the site's public pages
    (App\Support\SitePages) get a canonical address and a preview: an invitation's or an invite link's address holds
    its secret token and its title a workspace's name.
--}}
@php
    $metaTitle = trim($__env->yieldContent('title', \App\Support\Brand::name()));
    $metaDescription = trim($__env->yieldContent('description', __(':name records your own calls and meetings on your phone and computer and writes them down as transcripts, including Urdu and Roman Urdu.', ['name' => \App\Support\Brand::name()])));
    $metaImage = asset('og-image.png');
    $metaPublic = \App\Support\SitePages::isPublic(request());
@endphp
<meta name="description" content="{!! $metaDescription !!}">
@if ($metaPublic)
    <link rel="canonical" href="{{ url()->current() }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="{{ \App\Support\Brand::name() }}">
    <meta property="og:title" content="{!! $metaTitle !!}">
    <meta property="og:description" content="{!! $metaDescription !!}">
    <meta property="og:url" content="{{ url()->current() }}">
    <meta property="og:image" content="{{ $metaImage }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="{{ __(':name: your calls and meetings, written down.', ['name' => \App\Support\Brand::name()]) }}">
    <meta property="og:locale" content="{{ app()->getLocale() === 'ur' ? 'ur_PK' : 'en_US' }}">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{!! $metaTitle !!}">
    <meta name="twitter:description" content="{!! $metaDescription !!}">
    <meta name="twitter:image" content="{{ $metaImage }}">
@endif
