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

    // Phone builds before 24 December were signed with another key, so the new one can't install over them: a line by
    // the Android build says to let recordings upload, uninstall and install again. On until most phones have moved;
    // set false to take it away.
    'android_reinstall_note' => (bool) env('ECHOLEDGER_ANDROID_REINSTALL_NOTE', true),

    // The desktop updater's public key, the one every installed app trusts (desktop/src-tauri/tauri.conf.json
    // plugins.updater.pubkey, key id FBF4156A0A9B5B35): publish-release stores a Windows or Mac build's updater signature
    // only when it is this key's signature of that file for that version (App\Support\UpdaterSignature). Set it only
    // if the apps ever ship with another key.
    'updater_pubkey' => env('ECHOLEDGER_UPDATER_PUBKEY') ?: 'dW50cnVzdGVkIGNvbW1lbnQ6IG1pbmlzaWduIHB1YmxpYyBrZXk6IEZCRjQxNTZBMEE5QjVCMzUKUldRMVc1c0thaFgwKzJZNSsrMGdsVHJ6SDZvSm1YelRsSUkxTlRHbk5OQUtoWFZ1QWdtTUhOcEIK',
];
