<?php

declare(strict_types=1);

// Making new recovery codes, in Urdu: Filament's own Urdu has none of it.
return [
    'label' => 'ریکوری کوڈز دوبارہ بنائیں',
    'modal' => [
        'heading' => 'آتھنٹیکیٹر ایپ کے ریکوری کوڈز دوبارہ بنائیں',
        'description' => 'اگر آپ کے ریکوری کوڈز کھو جائیں تو آپ یہاں نئے بنا سکتے ہیں۔ پرانے ریکوری کوڈز اسی وقت کام کرنا چھوڑ دیں گے۔',
        'form' => [
            'code' => [
                'label' => 'اپنی آتھنٹیکیٹر ایپ کا 6 ہندسوں کا کوڈ لکھیں',
                'validation_attribute' => 'کوڈ',
                'messages' => [
                    'invalid' => 'آپ کا لکھا ہوا کوڈ درست نہیں۔',
                    'rate_limited' => 'بہت زیادہ کوششیں۔ براہِ کرم بعد میں دوبارہ کوشش کریں۔',
                ],
            ],
            'password' => [
                'label' => 'اپنا موجودہ پاس ورڈ لکھیں',
                'validation_attribute' => 'پاس ورڈ',
            ],
        ],
        'actions' => [
            'submit' => ['label' => 'ریکوری کوڈز دوبارہ بنائیں'],
        ],
    ],
    'notifications' => [
        'regenerated' => ['title' => 'آتھنٹیکیٹر ایپ کے نئے ریکوری کوڈز بن گئے'],
    ],
    'show_new_recovery_codes' => [
        'modal' => [
            'heading' => 'نئے ریکوری کوڈز',
            'description' => 'براہِ کرم یہ ریکوری کوڈز کسی محفوظ جگہ رکھ لیں۔ یہ صرف ایک بار دکھائے جائیں گے، لیکن اگر آپ کی آتھنٹیکیٹر ایپ آپ کے پاس نہ رہے تو ان کی ضرورت ہوگی:',
            'actions' => [
                'submit' => ['label' => 'بند کریں'],
            ],
        ],
    ],
];
