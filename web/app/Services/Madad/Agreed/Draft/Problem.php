<?php

declare(strict_types=1);

namespace App\Services\Madad\Agreed\Draft;

/**
 * Why a point of a call may not stand on a page, or not before its owner has looked at it. `stop …`: it stands under "What
 * Madad left out". `ask …`: the owner sees one question and taps. The words are those of the shared table agreed_page.json.
 */
enum Problem: string
{
    case NoProof = 'stop nobody said it';
    case NoQuote = 'stop the quote is not in the call';
    case NoNumber = 'stop nobody said this number';
    case Private = 'stop this price is private';
    case NoDay = 'stop nobody said this day';
    case OtherDay = 'stop the day does not fit';
    case LostNot = "stop a 'not' was lost";
    case NewNot = "stop a 'not' was added";
    case LostIf = "stop an 'if' was lost";
    case NewIf = "stop an 'if' was added";
    case Order = 'stop the words speak to Madad';
    case Forbidden = 'stop a page never says this';
    case NoWords = 'stop the line has no words';
    case Languages = 'stop the two languages do not say the same';
    case OtherMeaning = 'stop the line says something else';
    case Unsure = 'stop it was not clear enough';
    case OtherPerson = 'stop it was about somebody else or another time';
    case Replaced = 'stop another value was said later';
    case NotWritten = 'stop no line was written';
    case NotForPage = 'stop it is no point for a page';
    case TooMany = 'stop there is no room for it';
    case Missing = 'stop it was said and no line holds it';
    case NotAgreed = 'stop nobody said yes to it';
    case TwoReadings = 'ask two readings of the amount';
    case WhichMoney = 'ask which money was meant';
    case About = 'ask they said about';
    case TwoDays = 'ask two days are possible';
    case Time = 'ask from when and for how long';
    case MoreSaid = 'ask what else was said with it';
    case Doubt = 'ask another call says something else';
    case Maybe = 'ask they said maybe';
    case Red = 'ask the words are not sure';
    case OneSide = 'ask only one side said it';
    case TwoAnswers = 'ask two answers in the call';
    case OfWhat = 'ask a part of which price';
    case Who = 'ask who does it';
    case Agreed = 'ask is this agreed';
    case Fits = 'ask do these words fit';
    case Differs = 'ask is the not or the if right';
    case BothLanguages = 'ask do both languages say the same';

    /** It may not stand on the page at all. */
    public function stops(): bool
    {
        return str_starts_with($this->value, 'stop ');
    }

    /**
     * Code finds another "not" or "if" in the written words than in the quote. It can be the words, and it can be our own reading:
     * "ما" is a "not", and in "after I see it" it is none. So a second reader has to say that both mean the same, and then the owner is
     * asked (Differs). Without that such words stand nowhere.
     */
    public function isDoubt(): bool
    {
        return in_array($this, [self::LostNot, self::NewNot, self::LostIf, self::NewIf], true);
    }

    /**
     * What the owner reads. Short, no technical word. Arabic and Urdu: needs_native_check.
     *
     * @return array{en: string, ar: string, ur: string}
     */
    public function words(): array
    {
        [$en, $ar, $ur] = match ($this) {
            self::NoProof, self::NoQuote, self::NoNumber => ['Madad did not find it in the call.', 'لم يجده مدد في المكالمة.', 'مدد کو یہ کال میں نہیں ملا۔'],
            self::Private => ['This is one of your private numbers.', 'هذا من أرقامك الخاصة.', 'یہ آپ کے نجی نمبروں میں سے ہے۔'],
            self::NoDay, self::OtherDay => ['The day does not fit the words in the call.', 'اليوم لا يطابق ما قيل في المكالمة.', 'دن کال کی بات سے نہیں ملتا۔'],
            self::LostNot, self::NewNot => ['A “not” was different in the call.', 'النفي في المكالمة مختلف.', 'کال میں "نہیں" مختلف تھا۔'],
            self::LostIf, self::NewIf => ['It depends on something else.', 'هذا مرتبط بشرط.', 'یہ کسی شرط پر ہے۔'],
            self::Order => ['These words speak to Madad, not to you.', 'هذا الكلام موجّه إلى مدد وليس إليك.', 'یہ بات مدد سے کہی گئی، آپ سے نہیں۔'],
            self::Forbidden => ['A page never says this.', 'هذا لا يُكتب في الصفحة.', 'یہ صفحے پر نہیں لکھا جاتا۔'],
            self::NoWords, self::NotWritten => ['Madad found no clear words for it.', 'لم يجد مدد كلمات واضحة له.', 'مدد کو اس کے لیے صاف الفاظ نہیں ملے۔'],
            self::Languages => ['The two languages did not say the same.', 'اللغتان لم تقولا الشيء نفسه.', 'دونوں زبانوں میں ایک ہی بات نہیں تھی۔'],
            self::OtherMeaning => ['The line said something else than the call.', 'السطر يقول غير ما قيل في المكالمة.', 'سطر کال سے مختلف بات کہہ رہا تھا۔'],
            self::Unsure => ['The words were not clear enough.', 'الكلام لم يكن واضحًا بما يكفي.', 'الفاظ کافی صاف نہیں تھے۔'],
            self::OtherPerson => ['It was about somebody else, an example, or an earlier time.', 'كان عن شخص آخر أو مثالًا أو وقتًا سابقًا.', 'یہ کسی اور کے بارے میں، مثال، یا پہلے کی بات تھی۔'],
            self::Replaced => ['Something else was said later.', 'قيل شيء آخر بعد ذلك.', 'بعد میں کچھ اور کہا گیا۔'],
            self::NotForPage => ['It does not belong on a page like this.', 'لا مكان له في صفحة كهذه.', 'یہ ایسے صفحے کی بات نہیں۔'],
            self::TooMany => ['The page is full.', 'الصفحة ممتلئة.', 'صفحہ بھر گیا ہے۔'],
            self::Missing => ['It was said in the call and stands in no line.', 'قيل في المكالمة ولا يوجد في أي سطر.', 'یہ کال میں کہا گیا مگر کسی سطر میں نہیں۔'],
            self::NotAgreed => ['Only one of you said this. Madad found no yes to it.', 'قاله أحدكما فقط، ولم يجد مدد موافقة عليه.', 'یہ صرف ایک نے کہا تھا، مدد کو اس پر ہاں نہیں ملی۔'],
            self::TwoReadings => ['This amount can be read in two ways. Is it right?', 'يمكن قراءة هذا المبلغ بطريقتين. هل هو صحيح؟', 'یہ رقم دو طرح پڑھی جا سکتی ہے۔ کیا یہ درست ہے؟'],
            self::WhichMoney => ['Which money did you mean?', 'أي عملة قصدتما؟', 'کون سی کرنسی مراد تھی؟'],
            self::About => ['You said “about”. Is this the exact number?', 'قيل «تقريبًا». هل هذا هو الرقم بالضبط؟', '"تقریباً" کہا گیا تھا۔ کیا یہی درست رقم ہے؟'],
            self::TwoDays => ['Which day did you mean?', 'أي يوم قصدتما؟', 'کون سا دن مراد تھا؟'],
            self::Time => ['From when, and for how long?', 'من متى، ولأي مدة؟', 'کب سے، اور کتنے وقت کے لیے؟'],
            self::MoreSaid => ['Something more was said with this. What goes with it?', 'قيل مع هذا شيء آخر. ما الذي يرتبط به؟', 'اس کے ساتھ کچھ اور بھی کہا گیا۔ اس کے ساتھ کیا طے ہے؟'],
            self::Doubt => ['Another call says something else. Which one is right?', 'في مكالمة أخرى قيل شيء مختلف. أيهما الصحيح؟', 'دوسری کال میں کچھ اور کہا گیا تھا۔ کون سا درست ہے؟'],
            self::Maybe => ['Somebody said “maybe”. Is it agreed?', 'قال أحدكما «ربما». هل اتفقتما عليه؟', 'کسی نے "شاید" کہا تھا۔ کیا یہ طے ہے؟'],
            self::Red => ['The sound was not clear here. Is this right?', 'الصوت لم يكن واضحًا هنا. هل هذا صحيح؟', 'یہاں آواز صاف نہیں تھی۔ کیا یہ درست ہے؟'],
            self::OneSide => ['Only one of you said this. Is it agreed?', 'قاله أحدكما فقط. هل اتفقتما عليه؟', 'یہ صرف ایک نے کہا تھا۔ کیا یہ طے ہے؟'],
            self::TwoAnswers => ['There are two answers in the call. Which one is right?', 'في المكالمة جوابان. أيهما الصحيح؟', 'کال میں دو جواب ہیں۔ کون سا درست ہے؟'],
            self::OfWhat => ['A part of which price?', 'جزء من أي سعر؟', 'کس قیمت کا حصہ؟'],
            self::Agreed => ['Madad is not sure here. Is this agreed?', 'مدد غير متأكد هنا. هل اتفقتما على هذا؟', 'مدد کو یہاں یقین نہیں۔ کیا یہ طے ہے؟'],
            self::Fits => ['Do these words say what was said?', 'هل تقول هذه الكلمات ما قيل فعلًا؟', 'کیا یہ الفاظ وہی کہتے ہیں جو کہا گیا؟'],
            self::Differs => ['A “not” or an “if” may be different here. Do these words say what was said?', 'قد يختلف النفي أو الشرط هنا. هل تقول هذه الكلمات ما قيل فعلًا؟', 'یہاں "نہیں" یا "اگر" مختلف ہو سکتا ہے۔ کیا یہ الفاظ وہی کہتے ہیں جو کہا گیا؟'],
            self::BothLanguages => ['Do both languages say the same here?', 'هل تقول اللغتان الشيء نفسه هنا؟', 'کیا یہاں دونوں زبانوں میں ایک ہی بات لکھی ہے؟'],
            self::Who => ['Who does this?', 'من سيقوم بهذا؟', 'یہ کون کرے گا؟'],
        };

        return ['en' => $en, 'ar' => $ar, 'ur' => $ur];
    }
}
