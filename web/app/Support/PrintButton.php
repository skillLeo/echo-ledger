<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Vite;

/**
 * The print pages' "Print or save as PDF" button (the transcript's print page and the meeting pack): the button carries
 * `data-print-button`, and this script, with the answer's nonce, makes a click print. Pages outside the console run no
 * inline handler (`onclick=`) and no inline script without the nonce (App\Http\Middleware\SecurityHeaders).
 */
final class PrintButton
{
    public const ATTRIBUTE = 'data-print-button';

    /** The script for the page's print buttons; with [$onLoad], the print dialog also opens once the fonts are in. */
    public static function script(bool $onLoad = false): string
    {
        $nonce = Vite::cspNonce();
        $js = 'document.querySelectorAll("['.self::ATTRIBUTE.']").forEach(function(b){b.addEventListener("click",function(){window.print();});});'
            .($onLoad ? 'window.addEventListener("load",function(){(document.fonts?document.fonts.ready:Promise.resolve()).then(function(){window.print();});});' : '');

        return '<script'.($nonce !== null ? ' nonce="'.e($nonce).'"' : '').'>'.$js.'</script>';
    }
}
