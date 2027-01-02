<?php

declare(strict_types=1);

// A folding section's button (W-213), the button for the tabs that do not fit and what a screen
// reader says before a notice, in Urdu, merged over Filament's own `ur` schema lines, which leave them in English.
return [
    'callout' => [
        'statuses' => [
            'danger' => 'خرابی:',
            'info' => 'نوٹ:',
            'success' => 'کامیاب:',
            'warning' => 'انتباہ:',
        ],
    ],
    'section' => [
        'actions' => [
            'collapse' => [
                'label' => 'حصہ سمیٹیں',
            ],
            'expand' => [
                'label' => 'حصہ کھولیں',
            ],
        ],
    ],
    'tabs' => [
        'actions' => [
            'more' => ['label' => 'مزید ٹیبز'],
        ],
    ],
];
