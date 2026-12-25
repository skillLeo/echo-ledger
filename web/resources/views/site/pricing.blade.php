{{-- Pricing on the classic site (since v2.1): the shared content (site.partials.pricing) in the site's own values. --}}
@extends('site.layout')

@section('title', __('Pricing').' · '.\App\Support\Brand::name())
@section('description', \App\Support\AssistName::site('Start free. Move up when your calls need more minutes, Call Assistant or a team.'))
@section('languages', 'en ur')

@push('head')
    <style>
        .pr-head { margin-bottom: 28px; }
        .pr-title { margin-bottom: 8px; }
        .pr-lead { margin: 0 0 20px; max-width: 620px; color: var(--muted); font-size: 18px; }
        .pr-switches { display: flex; flex-wrap: wrap; gap: 12px; }
        .pr-seg { display: inline-flex; padding: 3px; border: 1px solid var(--line); border-radius: 999px; background: var(--card); }
        .pr-seg-opt { display: inline-flex; align-items: center; gap: 8px; min-height: 36px; padding: 0 14px; border-radius: 999px; color: var(--muted); font-size: 15px; font-weight: 500; text-decoration: none; }
        .pr-seg-opt:hover { color: var(--text); }
        .pr-seg-opt[aria-current='true'] { background: var(--accent-soft); color: var(--accent); font-weight: 600; }
        .pr-save { padding: 1px 8px; border-radius: 999px; background: var(--card); color: var(--accent); font-size: 12px; font-weight: 600; white-space: nowrap; }
        .pr-cards { display: grid; gap: 16px; grid-template-columns: 1fr; align-items: start; }
        @media (min-width: 840px) { .pr-cards { grid-template-columns: repeat(3, 1fr); } }
        .pr-card { display: flex; flex-direction: column; gap: 14px; padding: 22px; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
        .pr-card-main { border-color: var(--brand); box-shadow: 0 0 0 1px var(--brand); }
        .pr-name { margin: 0; font-size: 18px; }
        .pr-price { display: flex; flex-wrap: wrap; align-items: baseline; column-gap: 6px; }
        .pr-amount { margin: 0; font-size: 34px; font-weight: 700; line-height: 1.1; letter-spacing: -0.6px; font-variant-numeric: tabular-nums; }
        .pr-per { margin: 0; color: var(--muted); font-size: 15px; }
        .pr-note { flex-basis: 100%; margin: 6px 0 0; color: var(--muted); font-size: 14px; line-height: 1.45; }
        .pr-desc { margin: 0; color: var(--muted); font-size: 15px; line-height: 1.5; }
        .pr-btn { display: flex; align-items: center; justify-content: center; min-height: 44px; padding: 0 18px; border-radius: 999px; font-weight: 600; text-decoration: none; }
        .pr-btn-main { background: var(--brand); color: var(--on-accent); }
        .pr-btn-quiet { background: var(--accent-soft); color: var(--accent); }
        .pr-cta-note { margin: 8px 0 0; color: var(--muted); font-size: 13px; text-align: center; }
        .pr-everything { margin: 4px 0 0; font-size: 15px; font-weight: 600; }
        .pr-lines, .pr-limits { margin: 0; padding: 0; list-style: none; }
        .pr-lines { display: flex; flex-direction: column; gap: 8px; font-size: 15px; line-height: 1.45; }
        .pr-lines li { display: flex; gap: 8px; }
        .pr-lines .v2-icon, .pr-yes { flex: none; width: 18px; height: 18px; margin-top: 2px; color: var(--accent); }
        .pr-limits { display: flex; flex-direction: column; gap: 4px; padding-top: 12px; border-top: 1px solid var(--line); color: var(--muted); font-size: 14px; line-height: 1.5; }
        .pr-offers { display: grid; gap: 12px; margin-top: 20px; grid-template-columns: 1fr; }
        @media (min-width: 720px) { .pr-offers { grid-template-columns: 1fr 1fr; } }
        .pr-offer { display: flex; flex-wrap: wrap; align-items: center; gap: 4px 10px; margin: 0; padding: 14px 18px; border: 1px dashed var(--line); border-radius: 14px; font-size: 15px; }
        .pr-offer span:first-of-type { color: var(--muted); }
        .pr-student { margin-top: 2px; color: var(--accent); font-weight: 500; }
        .pr-trial { margin: -4px 0 0; font-size: 14px; text-align: center; }
        .pr-trial a { font-weight: 600; }
        .pr-trial span { color: var(--muted); }
        .pr-offer-how { flex-basis: 100%; color: var(--muted); font-size: 14px; }
        .pr-soon { padding: 1px 10px; border-radius: 999px; background: var(--accent-soft); color: var(--accent); font-size: 12px; font-weight: 600; white-space: nowrap; }
        .pr-section { margin-top: 56px; }
        .pr-h2 { margin: 0 0 16px; font-size: 24px; }
        .pr-table { position: relative; overflow-x: auto; border: 1px solid var(--line); border-radius: 14px; background: var(--card); }
        .pr-table:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
        .pr-compare { width: 100%; min-width: 520px; border-collapse: collapse; font-size: 15px; }
        .pr-compare th, .pr-compare td { padding: 11px 14px; border-bottom: 1px solid var(--line); text-align: start; vertical-align: top; }
        .pr-compare tbody tr:last-child th, .pr-compare tbody tr:last-child td { border-bottom: 0; }
        .pr-compare thead th { font-size: 15px; }
        .pr-compare tbody th { color: var(--muted); font-weight: 500; }
        .pr-compare td { font-variant-numeric: tabular-nums; }
        @media (max-width: 560px) {
            .pr-compare { min-width: 0; font-size: 14px; }
            .pr-compare th, .pr-compare td { padding: 10px 8px; }
            .pr-compare th:first-child { padding-inline-start: 12px; }
        }
        .pr-compare .pr-yes { display: block; margin: 0; }
        .pr-no { color: var(--muted); }
        .pr-faq { border-top: 1px solid var(--line); }
        .pr-faq-item { border-bottom: 1px solid var(--line); }
        .pr-faq-item summary { display: flex; justify-content: space-between; gap: 16px; padding: 16px 0; cursor: pointer; font-weight: 600; list-style: none; }
        .pr-faq-item summary::-webkit-details-marker { display: none; }
        .pr-faq-item summary::after { content: '+'; content: '+' / ''; color: var(--muted); font-weight: 400; }
        .pr-faq-item[open] summary::after { content: '\2212'; content: '\2212' / ''; }
        .pr-faq-item p { max-width: 680px; margin: 0 0 18px; color: var(--muted); }
        .pr-more { margin: 20px 0 0; color: var(--muted); }
        html[lang='ur'] .pr-amount { letter-spacing: 0; }
        /* Nastaliq needs a higher line than 1.45, or two lines of a card touch. */
        html[lang='ur'] :is(.pr-note, .pr-desc, .pr-lines, .pr-limits) { line-height: 1.95; }
    </style>
@endpush

@section('content')
    @include('site.partials.pricing')
@endsection
