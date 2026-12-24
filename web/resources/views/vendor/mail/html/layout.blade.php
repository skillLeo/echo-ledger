{{--
    Every email's frame: Laravel's layout, with the email's language and direction on the page, the outer table and the
    body cell (Gmail keeps only the last two), so Urdu reads right to left in every template; and a dark look for the
    mail apps that ask for one (Apple Mail, Outlook for Mac, Outlook.com through its data-ogsc/data-ogsb marks). Gmail
    and Outlook for Windows darken the light colours themselves. The colours are the brand's fixed ones
    (resources/css/tokens.css), light and dark.
--}}
@php
    $rtl = \App\Support\Translation\IsolatingTranslator::isRtl(app()->getLocale());
    $dir = $rtl ? 'rtl' : 'ltr';
@endphp
<!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.0 Transitional//EN" "http://www.w3.org/TR/xhtml1/DTD/xhtml1-transitional.dtd">
<html xmlns="http://www.w3.org/1999/xhtml" lang="{{ str_replace('_', '-', app()->getLocale()) }}" dir="{{ $dir }}">
<head>
<title>{{ \App\Support\Brand::name() }}</title>
<meta name="viewport" content="width=device-width, initial-scale=1.0" />
<meta http-equiv="Content-Type" content="text/html; charset=UTF-8" />
<meta name="color-scheme" content="light dark">
<meta name="supported-color-schemes" content="light dark">
<style>
:root {
color-scheme: light dark;
supported-color-schemes: light dark;
}

@media only screen and (max-width: 600px) {
.inner-body {
width: 100% !important;
}

.footer {
width: 100% !important;
}
}

@media only screen and (max-width: 500px) {
.button {
width: 100% !important;
}
}

@media (prefers-color-scheme: dark) {
body, .wrapper, .body {
background-color: #111113 !important;
border-color: #111113 !important;
}

.inner-body {
background-color: #18181B !important;
border-color: #2C2C31 !important;
}

.header a, h1, h2, h3, strong, .code {
color: #EDEDED !important;
}

p, ul, ol, blockquote, td, .panel-content {
color: #A1A1A6 !important;
}

a {
color: #3FB8AF !important;
}

.button-primary, .button-blue {
background-color: #3FB8AF !important;
border-color: #3FB8AF !important;
color: #0B1F1E !important;
}

.button-secondary {
background-color: #0B1F1E !important;
border-color: #0B1F1E !important;
color: #3FB8AF !important;
}

.panel {
border-color: #3FB8AF !important;
}

.panel-content {
background-color: #1F1F23 !important;
}

.subcopy, .table th {
border-color: #2C2C31 !important;
}

[data-storage-bar] td {
background-color: #2C2C31 !important;
}

.footer p, .footer a {
color: #A1A1A6 !important;
}
}

[data-ogsb] .wrapper, [data-ogsb] .body {
background-color: #111113 !important;
}

[data-ogsb] .inner-body {
background-color: #18181B !important;
}

[data-ogsc] h1, [data-ogsc] h2, [data-ogsc] h3, [data-ogsc] strong, [data-ogsc] .header a, [data-ogsc] .code {
color: #EDEDED !important;
}

[data-ogsc] p, [data-ogsc] td, [data-ogsc] .footer p {
color: #A1A1A6 !important;
}

[data-ogsc] a {
color: #3FB8AF !important;
}

[data-ogsb] .button-primary {
background-color: #3FB8AF !important;
border-color: #3FB8AF !important;
}

[data-ogsc] .button-primary {
color: #0B1F1E !important;
}
</style>
{!! $head ?? '' !!}
</head>
<body dir="{{ $dir }}">

<table class="wrapper" width="100%" cellpadding="0" cellspacing="0" role="presentation" dir="{{ $dir }}">
<tr>
<td align="center">
<table class="content" width="100%" cellpadding="0" cellspacing="0" role="presentation">
{!! $header ?? '' !!}

<!-- Email Body -->
<tr>
<td class="body" width="100%" cellpadding="0" cellspacing="0" style="border: hidden !important;">
<table class="inner-body" align="center" width="570" cellpadding="0" cellspacing="0" role="presentation">
<!-- Body content: its side follows the language (the theme leaves paragraphs and headings to it) -->
<tr>
<td class="content-cell" dir="{{ $dir }}" align="{{ $rtl ? 'right' : 'left' }}">
{!! Illuminate\Mail\Markdown::parse($slot) !!}

{!! $subcopy ?? '' !!}
</td>
</tr>
</table>
</td>
</tr>

{!! $footer ?? '' !!}
</table>
</td>
</tr>
</table>
</body>
</html>
