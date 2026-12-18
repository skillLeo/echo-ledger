<?php

declare(strict_types=1);

/*
 * Support (PR-H09): the WhatsApp number people can write to from the apps' and the console's "WhatsApp support". The
 * apps read it from GET /api/config (`support`), with its wa.me link; an empty SUPPORT_WHATSAPP hides the item.
 */
return [
    'whatsapp' => env('SUPPORT_WHATSAPP', '+92 310 1111571'),
];
