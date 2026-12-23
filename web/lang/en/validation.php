<?php

declare(strict_types=1);

/*
 * Only the lines this console words differently from Laravel's English (vendor/laravel/framework/src/Illuminate/
 * Translation/lang/en/validation.php); every other line stays Laravel's.
 */
return [

    'password' => [
        // App\Support\Api\AccountRules::LEAKED says the same to the apps.
        'uncompromised' => 'This :attribute has appeared in a data leak. Choose a different one.',
    ],

];
