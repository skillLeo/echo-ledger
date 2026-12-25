{{-- "Check amount" on the shared page (App\Services\Views\CheckMarks): only on a page that has a line to check, so every
     other page stays as it was. The colours are the brand's warning text, light and dark (resources/css/tokens.css). --}}
<style>
    :root { --check: #B54708; }
    @media (prefers-color-scheme: dark) { :root { --check: #FDB022; } }
    {!! \App\Services\Views\CheckMarks::css('var(--check)') !!}
</style>
