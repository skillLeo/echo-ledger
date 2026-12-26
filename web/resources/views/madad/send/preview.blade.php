{{-- What a chat app reads for the card of the link (App\Services\Madad\Sending\Preview). No og:url: the address holds the key of the link. --}}
<meta property="og:type" content="website">
<meta property="og:title" content="{{ $preview['title'] }}">
<meta property="og:description" content="{{ $preview['text'] }}">
<meta property="og:image" content="{{ $preview['image'] }}">
<meta property="og:image:type" content="image/png">
<meta property="og:image:width" content="{{ \App\Services\Madad\Sending\Preview::WIDTH }}">
<meta property="og:image:height" content="{{ \App\Services\Madad\Sending\Preview::HEIGHT }}">
<meta name="twitter:card" content="summary_large_image">
