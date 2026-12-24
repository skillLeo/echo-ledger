{{-- Laravel's panel, with its accent rule on the side the text starts from (the right in Urdu); in English the theme's
     border-left stays as it is. --}}
<table class="panel" width="100%" cellpadding="0" cellspacing="0" role="presentation"@if (\App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale())) style="border-left: 0; border-right: #0F6E6A solid 4px;"@endif>
<tr>
<td class="panel-content">
<table width="100%" cellpadding="0" cellspacing="0" role="presentation">
<tr>
<td class="panel-item">
{{ Illuminate\Mail\Markdown::parse($slot) }}
</td>
</tr>
</table>
</td>
</tr>
</table>
