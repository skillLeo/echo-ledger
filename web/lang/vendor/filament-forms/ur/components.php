<?php

declare(strict_types=1);

/*
 * The form fields' words in Urdu (the colour picker's name since W-213), merged over Filament's own `ur` form lines,
 * which leave these in English: mostly what a screen reader says, and what a list says when it is empty or fails.
 */
return [
    'checkbox_list' => [
        'required_description' => 'کم از کم ایک آپشن منتخب کریں۔',
    ],
    'color_picker' => [
        'panel_label' => 'رنگ کا انتخاب',
    ],
    'date_time_picker' => [
        'month_select' => ['label' => 'مہینہ'],
        'year_input' => ['label' => 'سال'],
        'hour_input' => ['label' => 'گھنٹہ'],
        'minute_input' => ['label' => 'منٹ'],
        'second_input' => ['label' => 'سیکنڈ'],
    ],
    'file_upload' => [
        'placeholder' => 'کوئی فائل اپ لوڈ نہیں ہوئی',
        'actions' => [
            'download' => ['label' => 'ڈاؤن لوڈ کریں'],
            'open' => ['label' => 'نئے ٹیب میں کھولیں'],
        ],
        'editor' => ['label' => 'تصویر کا ایڈیٹر'],
    ],
    'repeater' => [
        'reordering' => [
            'item' => 'آئٹم',
            'position' => ':label، :count میں سے :position نمبر پر',
            'moved' => ':label کو :count میں سے :position نمبر پر لے جایا گیا',
        ],
    ],
    'select' => [
        'actions' => [
            'clear' => ['label' => 'انتخاب ختم کریں'],
            'remove_option' => ['label' => ':label ہٹائیں'],
        ],
        'error_message' => 'آپشنز لوڈ نہیں ہو سکے۔ براہِ کرم دوبارہ کوشش کریں۔',
        'no_options_message' => 'کوئی آپشن موجود نہیں۔',
        'required_description' => 'ایک آپشن منتخب کریں۔',
        'search_label' => 'تلاش کریں',
    ],
    'tags_input' => [
        'actions' => [
            'delete' => ['label' => 'حذف کریں'],
        ],
        'tag_added' => 'شامل کیا گیا: :tag',
        'tag_removed' => 'ہٹایا گیا: :tag',
    ],
    'text_input' => [
        'actions' => [
            'copy' => [
                'label' => 'کاپی کریں',
                'message' => 'کاپی ہو گیا',
            ],
        ],
    ],
];
