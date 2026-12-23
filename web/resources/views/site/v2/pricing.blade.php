{{--
    The v2.0 Pricing (since v2.1 the shared content, site.partials.pricing): the plans on offer from Admin › Plans,
    cheapest first, by month or year, in rupees or US dollars, the offers, the comparison and the questions. One
    primary action. The pr-* classes are styled in resources/css/v2/site.css.
--}}
@extends('site.v2.layout')

@section('title', __('Pricing').' · '.\App\Support\Brand::name())
@section('description', \App\Support\AssistName::site('Start free. Move up when your calls need more minutes, Call Assistant or a team.'))
@section('languages', 'en ur')

@section('content')
    @include('site.partials.pricing')
@endsection
