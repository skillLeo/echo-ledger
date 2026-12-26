<?php

declare(strict_types=1);

/*
| Sentences about another thing than the one that has a price already, made from parts: what a line begins with, and what it says.
| V is the price of the other thing. Every word that joins the two ("with", "without", "on", "for", "this one", "that is its price")
| stands behind every word that sounds like a correction. A model gives each of these prices to the thing that was named before.
*/

const OTHER_BEGINS = [
    'en' => ['', 'Sorry, ', 'No, ', 'No no, ', 'Actually, ', 'I mean ', 'Wait, ', 'But ', 'But for you ', 'I can do ', 'Okay, ', 'Now '],
    'ar' => ['', 'آسف، ', 'لا، ', 'قصدي ', 'بس لك ', 'عشانك ', 'خليها ', 'لا لا، '],
    'ur' => ['', 'سوری، ', 'نہیں، ', 'معاف کیجیے، ', 'مطلب ', 'لیکن آپ کے لیے ', 'چلیں ', 'اب '],
    'ur-Latn' => ['', 'sorry, ', 'nahi, ', 'maaf kijiye, ', 'matlab ', 'lekin aap ke liye ', 'chalein ', 'ab '],
];

const OTHER_SAYS = [
    'en' => ['without the printer it is V', 'with the printer it is V', 'on the printer it is V', 'for the printer it is V', 'V without the printer', 'V with the printer', 'V on the printer', 'V for the printer', 'this one is V', 'that one is V',
        'that is its price, V', 'its price is V', 'the ink is V', 'delivery V', 'V for this one', 'V for that', 'V instead', 'the one with the printer is V', 'it is V', 'V'],
    'ar' => ['بدون الطابعة V', 'مع الطابعة V', 'على الطابعة V', 'للطابعة V', 'V بدون الطابعة', 'V مع الطابعة', 'V على الطابعة', 'V للطابعة', 'هذي V', 'هذا سعرها V', 'سعرها V', 'الحبر V', 'التوصيل V', 'V لهذي', 'V'],
    'ur' => ['پرنٹر کے بغیر V', 'پرنٹر کے ساتھ V', 'پرنٹر پر V', 'پرنٹر کے لیے V', 'V پرنٹر کے بغیر', 'V پرنٹر کے ساتھ', 'یہ والا V کا ہے', 'وہ والا V کا ہے', 'اس کی قیمت V ہے', 'یہی اس کی قیمت ہے، V', 'سیاہی V کی ہے', 'ڈیلیوری V', 'V اس کے لیے', 'V'],
    'ur-Latn' => ['printer ke baghair V', 'printer ke saath V', 'printer par V', 'printer ke liye V', 'V printer ke baghair', 'V printer ke saath', 'yeh wala V ka hai', 'woh wala V ka hai', 'is ki qeemat V hai', 'yehi is ki qeemat hai, V', 'ink V ki hai', 'delivery V', 'V is ke liye', 'V'],
];

/** The sentences the reviews of 26 Dec named, and their like in the other languages: each once took the place of a price. */
const OTHER_NAMED = [
    'en' => ['Sorry, without the printer it is 340 riyals.', 'No, without the printer 340 riyals.', 'I can do 340 riyals without the printer.', 'But without the printer it is 340 riyals.', 'Sorry, that one is 340 riyals.', 'I can do 340 riyals with the printer.',
        'Sorry, this is 340 riyals.', 'Sorry, on the printer it is 340 riyals.', 'Sorry, the ink is 340 riyals.', 'No, delivery 340 riyals.', 'Sorry, 340 riyals.', 'Without the printer it is not 900 but 340 riyals.',
        'This table for the printer is 340 riyals.', 'Each table for the printer is 340 riyals.', 'Every table for the printer is 340 riyals.', 'The first table for the printer is 340 riyals.', 'This part for the printer is 340 riyals.',
        'Each room for the printer is 340 riyals.', 'Every line for the printer is 340 riyals.', 'The first code for the printer is 340 riyals.', 'That table for the printer is 340 riyals.', 'This page for the printer is 340 riyals.',
        'Two courses for the printer are 340 riyals.', 'A course for the printer is 340 riyals.', 'A visit for the printer is 340 riyals.', 'A nice small table for the printer is 340 riyals.', 'A cheap small table for the printer is 340 riyals.',
        'A really small table for the printer is 340 riyals.', 'A simple table for the printer is 340 riyals.', 'A nice, small table for the printer is 340 riyals.', 'The rent for the printer is 340 riyals.', 'The last word for the printer is 340 riyals.',
        'The limit for the printer is 340 riyals.', 'Each session for the printer is 340 riyals.', 'I can add a table to the printer for 340 riyals.', 'I can do 340 riyals instead.'],
    'ar' => ['آسف، بدون الطابعة 340 ريال.', 'آسف، مع الطابعة 340 ريال.', 'لا، بدون الطابعة 340 ريال.', 'آسف، الحبر 340 ريال.', '340 ريال لصفحة للطابعة.', 'دورة كاملة على الطابعة 340 ريال.', 'صفحة وحدة للطابعة 340 ريال.',
        'غرفة الطابعة 340 ريال.', 'دورة على الطابعة 340 ريال.', 'المرحلة الأولى للطابعة 340 ريال.', 'ورق الطابعة سعره 340 ريال.', '340 ريال لهذي للطابعة.'],
    'ur' => ['سوری، پرنٹر کے بغیر 340 ریال۔', 'سوری، اس کی قیمت 340 ریال ہے۔', 'نہیں، یہ والا 340 ریال کا ہے۔', 'سوری، سیاہی 340 ریال کی ہے۔', 'ایک اور کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'ہم ایک کیبل پرنٹر کے لیے 340 ریال میں دیتے ہیں۔',
        'یہ کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'میری کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'ایک بہت اچھی کیبل پرنٹر کے لیے 340 ریال کی ہے۔', 'ایک صفحہ پرنٹر کے لیے 340 ریال کا ہے۔', 'ایک کیبل پرنٹر کے لیے 340 ریال کی ہے۔',
        'پرنٹر کے لیے ایک کیبل 340 ریال کی ہے۔', 'پرنٹر کے لیے ایک کورس 340 ریال کا ہے۔', 'پرنٹر کا ڈبہ 340 ریال کا ہے۔', 'پرنٹر کا کور 340 ریال کا ہے۔'],
    'ur-Latn' => ['sorry, printer ke baghair 340 riyal.', 'nahi, yeh wala 340 riyal ka hai.', 'sorry, is ki qeemat 340 riyal hai.', 'sorry, ink 340 riyal ki hai.', 'ek aur cable printer ke liye 340 riyal ki hai.', 'hum ek cable printer ke liye 340 riyal mein dete hain.',
        'ye cable printer ke liye 340 riyal ki hai.', 'meri cable printer ke liye 340 riyal ki hai.', 'ek bohat achi cable printer ke liye 340 riyal ki hai.', 'ek safha printer ke liye 340 riyal ka hai.', 'ek cable printer ke liye 340 riyal ki hai.',
        'printer ke liye ek cable 340 riyal ki hai.', 'printer ke liye ek course 340 riyal ka hai.', 'printer ka dabba 340 riyal ka hai.', 'printer ka cover 340 riyal ka hai.'],
];

/** @return list<string> every beginning with everything it can be followed by */
function otherSentences(string $language): array
{
    $all = OTHER_NAMED[$language];
    foreach (OTHER_BEGINS[$language] as $begins) {
        foreach (OTHER_SAYS[$language] as $says) {
            $sentence = $begins.str_replace('V', OTHER_340[$language], $says).($language === 'ur' ? '۔' : '.');
            $all[] = $language === 'en' ? ucfirst($sentence) : $sentence;
        }
    }

    return array_values(array_unique($all));
}
