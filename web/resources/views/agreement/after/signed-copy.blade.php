{{-- The PDF with both signatures. It is not a download: while it is being made, the address shows a page that says so. --}}
<a class="btn" href="{{ $address.'/pdf?'.http_build_query(['lang' => $language]) }}">@include('agreement.after.icon', ['icon' => 'save'])<span>{{ $say('copy') }}</span></a>
