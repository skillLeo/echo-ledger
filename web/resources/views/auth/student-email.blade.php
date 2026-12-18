{{-- The student offer's link (since PR-H06): one button confirms the university email (mail scanners only open the page). --}}
@extends('site.layout')

@section('title', __('Confirm your university email').' · '.\App\Support\Brand::name())

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Confirm your university email') }}</h1>
        <form class="card" method="post" action="{{ $action }}">
            @csrf
            <p style="margin: 0;">{{ __('Confirm it and you get :percent% off :plan. You see the student price wherever you choose a plan.', ['percent' => $percent, 'plan' => $plan]) }}</p>
            <div class="actions"><button type="submit" class="button">{{ __('Confirm my university email') }}</button></div>
        </form>
    </div>
@endsection
