<?php

declare(strict_types=1);

/*
 * A record's edit page in Urdu: "Save changes", "Cancel", its title and its breadcrumb. Filament's own Urdu has these
 * lines under resources/edit-record.php, not the resources/pages/edit-record.php the page reads.
 */
return [
    'title' => ':label میں ترمیم کریں',
    'breadcrumb' => 'ترمیم کریں',
    'navigation_label' => 'ترمیم کریں',
    'form' => [
        'actions' => [
            'cancel' => ['label' => 'منسوخ کریں'],
            'save' => ['label' => 'تبدیلیاں محفوظ کریں'],
        ],
    ],
    'content' => [
        'tab' => ['label' => 'ترمیم'],
    ],
    'notifications' => [
        'saved' => ['title' => 'محفوظ ہو گیا'],
    ],
];
