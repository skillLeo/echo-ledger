{{--
    The frame of the pages written for the classic site (About, Contact, Security, Refund, the Terms, the Privacy Policy
    and Delete your account): while the new website is on (WebsiteV2) they sit in its frame, so every public page has
    the same header and footer as Home, Pricing and Download; else in the classic one. Their own styles read the classic
    colour names, which the new frame points at the same tokens (.s-classic in resources/css/v2/site.css).
--}}
@extends(\App\Support\WebsiteV2::on(request()) ? 'site.v2.layout' : 'site.layout')

@section('classic', 'yes')
