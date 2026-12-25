<?php

declare(strict_types=1);

/*
 * The line under new recovery codes in Urdu. The page builds one sentence from the parts, in this order: 0, the copy
 * button, 1, the download button, 2 ("You can" copy "or" download "all the codes at once"), so the Urdu parts are cut
 * where that order still reads as a sentence.
 */
return [
    'actions' => [
        0 => 'آپ سب کوڈز ایک ساتھ',
        'copy' => ['label' => 'کاپی'],
        1 => 'یا',
        'download' => ['label' => 'ڈاؤن لوڈ'],
        2 => 'کر سکتے ہیں۔',
    ],
    'messages' => [
        'copied' => 'کاپی ہو گیا',
    ],
];
