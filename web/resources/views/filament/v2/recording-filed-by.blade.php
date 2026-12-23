{{-- The recording page's "Filed by" line (v2.0), as the apps': which contact or rule put it in its project. --}}
<p class="v2-help" data-filed-by dir="auto">{{ \App\Services\Projects\FilingRules::filedByLine($getRecord()) }}</p>
