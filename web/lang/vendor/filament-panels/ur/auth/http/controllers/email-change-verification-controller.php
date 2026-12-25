<?php

declare(strict_types=1);

// What the link in the "confirm your new address" email answers with, in Urdu: Filament's own Urdu has none of it.
return [
    'notifications' => [
        'rejected' => [
            'title' => 'ای میل ایڈریس تبدیل نہیں ہو سکا',
            'body' => 'ای میل کی تبدیلی مکمل نہیں ہو سکی۔ براہِ کرم اپنا ای میل ایڈریس دوبارہ تبدیل کریں۔',
        ],
        'unavailable' => [
            'title' => 'یہ ای میل ایڈریس اب دستیاب نہیں۔',
            'body' => 'آپ کے تصدیقی لنک کھولنے سے پہلے یہ ایڈریس کسی اور اکاؤنٹ نے لے لیا۔',
        ],
        'verified' => [
            'title' => 'ای میل ایڈریس تبدیل ہو گیا',
            'body' => 'آپ کا ای میل ایڈریس اب :email ہے۔',
        ],
    ],
];
