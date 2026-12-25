<?php

declare(strict_types=1);

// The authenticator app's step of signing in, in Urdu: Filament's own Urdu has none of it. The management_schema lines
// are left out: Settings › Sign-in & security draws its own row for two-step sign-in.
return [
    'login_form' => [
        'label' => 'اپنی آتھنٹیکیٹر ایپ کا کوڈ استعمال کریں',
        'code' => [
            'label' => 'اپنی آتھنٹیکیٹر ایپ کا 6 ہندسوں کا کوڈ لکھیں',
            'validation_attribute' => 'کوڈ',
            'actions' => [
                'use_recovery_code' => ['label' => 'اس کی بجائے ریکوری کوڈ استعمال کریں'],
            ],
            'messages' => [
                'invalid' => 'آپ کا لکھا ہوا کوڈ درست نہیں۔',
            ],
        ],
        'recovery_code' => [
            'label' => 'یا کوئی ریکوری کوڈ لکھیں',
            'validation_attribute' => 'ریکوری کوڈ',
            'messages' => [
                'invalid' => 'آپ کا لکھا ہوا ریکوری کوڈ درست نہیں۔',
            ],
        ],
    ],
];
