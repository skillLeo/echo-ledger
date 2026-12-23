<?php

declare(strict_types=1);

/*
 * The public downloads page (resources/views/site/downloads.blade.php and site/v2/downloads.blade.php).
 */

return [
    // The Windows app's Microsoft Store listing (owner decision 3). Set: the Windows build's main button opens it, and
    // the installer is a smaller second way with a line on why the Store is better. Empty until the listing exists:
    // the installer keeps the button.
    'windows_store_url' => env('ECHOLEDGER_WINDOWS_STORE_URL') ?: null,
];
