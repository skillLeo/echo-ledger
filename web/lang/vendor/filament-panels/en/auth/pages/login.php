<?php

declare(strict_types=1);

// A failed sign-in in the apps' words (desktop/src-tauri/src/error.rs, invalid_credentials). The same words whatever
// failed (the password, an unknown email, an account that may not sign in there), on purpose; and no link, as the admin
// panel has no password reset.
return [
    'messages' => [
        'failed' => 'The email or password is not right. Check both and try again.',
    ],
];
