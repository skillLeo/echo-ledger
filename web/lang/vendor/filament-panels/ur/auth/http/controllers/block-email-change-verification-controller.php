<?php

declare(strict_types=1);

// What the "This wasn't me" link of an email change answers with, in Urdu: Filament's own Urdu has none of it. It says
// the same as this app's English file: who asked knew the password or a code, and where to change the password.
return [
    'notifications' => [
        'blocked' => [
            'title' => 'ای میل کی تبدیلی روک دی گئی',
            'body' => 'ای میل ایڈریس کو :email میں بدلنا روک دیا گیا ہے، اور آپ اپنی دوسری ڈیوائسز اور براؤزرز سے سائن آؤٹ ہو گئے ہیں۔ جس نے یہ درخواست کی اسے آپ کا پاس ورڈ یا کوئی کوڈ معلوم تھا: اپنا پاس ورڈ ابھی بدلیں، ترتیبات › سائن اِن اور سکیورٹی میں۔',
        ],
        'failed' => [
            'title' => 'ای میل ایڈریس کی تبدیلی روکی نہیں جا سکی',
            'body' => 'ای میل ایڈریس کو :email میں بدلنے سے نہیں روکا جا سکا، کیونکہ آپ کے روکنے سے پہلے اس کی تصدیق ہو چکی تھی۔ اگر یہ درخواست آپ نے نہیں کی تھی تو براہِ کرم فوراً ہم سے رابطہ کریں۔',
        ],
    ],
];
