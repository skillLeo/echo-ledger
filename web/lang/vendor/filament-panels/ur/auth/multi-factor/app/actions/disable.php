<?php

declare(strict_types=1);

// Turning the authenticator app off, in Urdu: Filament's own Urdu has none of it.
return [
    'label' => 'بند کریں',
    'modal' => [
        'heading' => 'آتھنٹیکیٹر ایپ بند کریں',
        'description' => 'کیا آپ واقعی آتھنٹیکیٹر ایپ کا استعمال بند کرنا چاہتے ہیں؟ اس سے آپ کے اکاؤنٹ کی حفاظت کی ایک اضافی تہہ ختم ہو جائے گی۔',
        'form' => [
            'password' => [
                'label' => 'موجودہ پاس ورڈ',
                'validation_attribute' => 'موجودہ پاس ورڈ',
            ],
            'code' => [
                'label' => 'اپنی آتھنٹیکیٹر ایپ کا 6 ہندسوں کا کوڈ لکھیں',
                'validation_attribute' => 'کوڈ',
                'actions' => [
                    'use_recovery_code' => ['label' => 'اس کی بجائے ریکوری کوڈ استعمال کریں'],
                ],
                'messages' => [
                    'invalid' => 'آپ کا لکھا ہوا کوڈ درست نہیں۔',
                    'rate_limited' => 'بہت زیادہ کوششیں۔ براہِ کرم بعد میں دوبارہ کوشش کریں۔',
                ],
            ],
            'recovery_code' => [
                'label' => 'یا کوئی ریکوری کوڈ لکھیں',
                'validation_attribute' => 'ریکوری کوڈ',
                'messages' => [
                    'invalid' => 'آپ کا لکھا ہوا ریکوری کوڈ درست نہیں۔',
                    'rate_limited' => 'بہت زیادہ کوششیں۔ براہِ کرم بعد میں دوبارہ کوشش کریں۔',
                ],
            ],
        ],
        'actions' => [
            'submit' => ['label' => 'آتھنٹیکیٹر ایپ بند کریں'],
        ],
    ],
    'notifications' => [
        'disabled' => ['title' => 'آتھنٹیکیٹر ایپ بند ہو گئی'],
    ],
];
