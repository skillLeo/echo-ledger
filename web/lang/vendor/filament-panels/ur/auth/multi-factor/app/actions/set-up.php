<?php

declare(strict_types=1);

// Setting up the authenticator app, in Urdu: Filament's own Urdu has none of it. The two links in the description are
// Filament's own markup and stay as they are.
return [
    'label' => 'سیٹ اپ کریں',
    'modal' => [
        'heading' => 'آتھنٹیکیٹر ایپ سیٹ اپ کریں',
        'description' => <<<'BLADE'
            یہ عمل مکمل کرنے کے لیے آپ کو Google Authenticator جیسی ایپ چاہیے (<x-filament::link href="https://itunes.apple.com/us/app/google-authenticator/id388497605" target="_blank">iOS</x-filament::link>، <x-filament::link href="https://play.google.com/store/apps/details?id=com.google.android.apps.authenticator2" target="_blank">Android</x-filament::link>)۔
            BLADE,
        'content' => [
            'qr_code' => [
                'instruction' => 'یہ QR کوڈ اپنی آتھنٹیکیٹر ایپ سے اسکین کریں:',
                'alt' => 'آتھنٹیکیٹر ایپ سے اسکین کرنے کے لیے QR کوڈ',
            ],
            'text_code' => [
                'instruction' => 'یا یہ کوڈ خود لکھیں:',
                'messages' => ['copied' => 'کاپی ہو گیا'],
            ],
            'recovery_codes' => [
                'instruction' => 'براہِ کرم یہ ریکوری کوڈز کسی محفوظ جگہ رکھ لیں۔ یہ صرف ایک بار دکھائے جائیں گے، لیکن اگر آپ کی آتھنٹیکیٹر ایپ آپ کے پاس نہ رہے تو ان کی ضرورت ہوگی:',
            ],
        ],
        'form' => [
            'password' => [
                'label' => 'موجودہ پاس ورڈ',
                'validation_attribute' => 'موجودہ پاس ورڈ',
            ],
            'code' => [
                'label' => 'اپنی آتھنٹیکیٹر ایپ کا 6 ہندسوں کا کوڈ لکھیں',
                'validation_attribute' => 'کوڈ',
                'below_content' => 'ہر بار سائن اِن کرتے وقت، یا کوئی حساس کام کرتے وقت، آپ کو اپنی آتھنٹیکیٹر ایپ کا 6 ہندسوں کا کوڈ لکھنا ہوگا۔',
                'messages' => [
                    'invalid' => 'آپ کا لکھا ہوا کوڈ درست نہیں۔',
                    'rate_limited' => 'بہت زیادہ کوششیں۔ براہِ کرم بعد میں دوبارہ کوشش کریں۔',
                ],
            ],
        ],
        'actions' => [
            'submit' => ['label' => 'آتھنٹیکیٹر ایپ آن کریں'],
        ],
    ],
    'notifications' => [
        'enabled' => ['title' => 'آتھنٹیکیٹر ایپ آن ہو گئی'],
    ],
];
