@extends('site.layout')

@section('title', __('Join :workspace on :brand', ['workspace' => $workspace, 'brand' => \App\Support\Brand::name()]))

@section('content')
    @include('auth.form-styles')
    <div class="account">
        <h1>{{ __('Join :workspace on :brand', ['workspace' => $workspace, 'brand' => \App\Support\Brand::name()]) }}</h1>
        <form method="post" action="{{ $action }}" class="card">
            @csrf
            @php($said = ['workspace' => '<strong>'.e($workspace).'</strong>', 'role' => e(\Illuminate\Support\Str::lower(__($role))), 'email' => '<strong>'.e($email).'</strong>'])
            <p style="margin: 0;">{!! ($inviter ?? null)
                ? __(':inviter invited you to :workspace as :role, signed in as :email.', ['inviter' => '<strong>'.e($inviter).'</strong>', ...$said])
                : __('You were invited to :workspace as :role, signed in as :email.', $said) !!}</p>
            <p class="hint">{{ __('What you record stays yours: nobody in the workspace sees it unless you share it.') }}</p>
            <div class="actions">
                <button type="submit" class="button">{{ __('Join :workspace', ['workspace' => $workspace]) }}</button>
            </div>
        </form>
    </div>
@endsection
