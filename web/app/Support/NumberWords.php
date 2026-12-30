<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Finds a correction that would change a number: digits, amounts, percents, dates and times, and the words for them in
 * English, Arabic, Urdu and Urdu in Latin letters. Such a correction is right in the one line where it was made. Kept as a
 * rule ("always write 4,000 as 5,000") it would change what people said in every later recording.
 */
final class NumberWords
{
    /** Words that say a number, an amount, a date or a time wherever they stand. */
    private const SURE = [
        // Numbers.
        'zero one two three four five six seven eight nine ten eleven twelve thirteen fourteen fifteen sixteen seventeen eighteen nineteen
         twenty thirty forty fourty fifty sixty seventy eighty ninety hundred hundreds thousand thousands lac lacs lakh lakhs crore crores
         million millions billion billions trillion trillions half quarter dozen dozens double triple twice
         first third fourth fifth sixth seventh eighth ninth tenth eleventh twelfth twentieth thirtieth',
        'ایک دو تین چار پانچ چھ چھے چھہ سات آٹھ نو دس گیارہ بارہ تیرہ چودہ پندرہ سولہ سترہ اٹھارہ انیس بیس اکیس بائیس تئیس تیئیس چوبیس پچیس چھبیس
         ستائیس اٹھائیس انتیس تیس اکتیس بتیس تینتیس چونتیس پینتیس چھتیس سینتیس اڑتیس انتالیس چالیس اکتالیس بیالیس تینتالیس چوالیس پینتالیس چھیالیس
         سینتالیس اڑتالیس انچاس پچاس اکیاون باون ترپن چوون پچپن چھپن ستاون اٹھاون انسٹھ ساٹھ اکسٹھ باسٹھ تریسٹھ چونسٹھ پینسٹھ چھیاسٹھ سڑسٹھ اڑسٹھ
         انہتر ستر اکہتر تہتر چوہتر پچہتر چھہتر ستتر اٹھہتر اناسی اسی اکیاسی بیاسی تراسی چوراسی پچاسی چھیاسی ستاسی اٹھاسی نواسی نوے اکیانوے بانوے
         ترانوے چورانوے پچانوے چھیانوے ستانوے اٹھانوے ننانوے سو ہزار ہزاروں لاکھ لاکھوں کروڑ کروڑوں ارب کھرب ملین بلین صفر
         آدھا آدھی آدھے نصف پاؤ چوتھائی تہائی ڈیڑھ ڈھائی ساڑھے پونے پہلا پہلی دوسرا دوسری دوسرے تیسرا تیسری تیسرے چوتھا چوتھی چوتھے چھٹا چھٹی درجن دگنا',
        'واحد واحدة اثنان اثنين اثنتان اثنتين اتنين تنين ثلاث ثلاثة تلات تلاتة أربع أربعة خمس خمسة ست ستة سبع سبعة ثمان ثماني ثمانية تمن تمانية تسع تسعة
         عشر عشرة إحدى عشرون عشرين ثلاثون ثلاثين تلاتين أربعون أربعين خمسون خمسين ستون ستين سبعون سبعين ثمانون ثمانين تمانين تسعون تسعين
         مئة مائة مية ميه مئات مئتان مئتين مائتان مائتين ميتين ثلاثمئة ثلاثمائة أربعمئة أربعمائة خمسمئة خمسمائة ستمئة ستمائة سبعمئة سبعمائة
         ثمانمئة ثمانمائة تسعمئة تسعمائة ألف ألفا ألفان ألفين آلاف مليون مليونان مليونين ملايين مليار مليارات نصف نص ربع ثلث ثلثين ثلثان ضعف دزينة
         أولى ثالث ثالثة رابع رابعة خامس خامسة سادس سادسة سابع سابعة ثامن ثامنة تاسع تاسعة عاشر عاشرة',
        'ek paanch panch chaar chhe gyarah barah terah chaudah pandrah solah satrah atharah unees chalees pachaas pachas hazar hazaar karor
         adha aadha dedh derh dhai sarhe',
        // Amounts and shares.
        'aed dhs dirham dirhams sar riyal riyals rial rials qar kwd bhd omr dinar dinars jod egp pkr inr rs rupee rupees usd dollar dollars
         aud sgd hkd eur euro euros gbp pound pounds chf franc francs cny yuan jpy yen fils halala halalas cents paisa paise pence percent pct
         kg kgs kilo kilos gram grams litre litres liter liters km kilometer kilometers kilometre kilometres meter meters metre metres inch inches',
        'درہم روپے روپیہ روپیے پیسے پیسہ ڈالر پاؤنڈ یورو ریال دینار فیصد کلو کلوگرام گرام میٹر لیٹر',
        'درهم درهما دراهم درهمين ريال ريالا ريالات ريالين دينار دينارا دنانير جنيه جنيها ليرة فلس هللة قرش دولار دولارا دولارات يورو روبية
         فيصد بالمئة بالمائة كيلو كجم غرام جرام متر لتر',
        // Dates and times.
        'january february march april may june july august september october november december
         monday tuesday wednesday thursday friday saturday sunday today tomorrow yesterday tonight noon midnight morning afternoon evening
         hr hrs hour hours min mins minute minutes sec secs second seconds day days week weeks month months year years',
        'جنوری فروری مارچ اپریل مئی جون جولائی اگست ستمبر اکتوبر نومبر دسمبر جمعرات جمعہ ہفتہ اتوار سوموار آج پرسوں صبح دوپہر شام
         سیکنڈ منٹ گھنٹہ گھنٹے گھنٹوں دن دنوں ہفتے ہفتوں ماہ مہینہ مہینے مہینوں سال سالوں تاریخ بجے',
        'يناير فبراير مارس أبريل إبريل مايو يونيو يوليو أغسطس سبتمبر أكتوبر نوفمبر ديسمبر كانون شباط آذار نيسان أيار حزيران تموز أيلول تشرين
         الأحد الاثنين الإثنين الثلاثاء الأربعاء الخميس الجمعة السبت اليوم غدا بكرة أمس صباحا مساء ظهرا
         ثانية ثواني دقيقة دقائق ساعة ساعات ساعتين يوما يومين أيام أسبوع أسبوعين أسابيع شهر شهرا شهرين أشهر شهور سنة سنتين سنوات سنين عام أعوام تاريخ',
        'jumerat itwar',
        // The same as people say them and as speech is written down: spoken Arabic, English numbers in Urdu letters, Urdu in Latin letters.
        'ثنين ثنتين تمان ثمنية تلاف تالاف ملاين بليون مليارين ملياران باوند جنيهات روبيات دينارين دولارين دقيقتين عامين
         ثلاثا ثلاثاء اربعا أربعاء يونيه يوليه النهاردة بكرا باجر باچر امبارح بارحة بارح غد مسا',
        'زیرو پاںچ گیارا ٹویلو چودا پندرا ففٹین فیفٹین سولا سترا اٹھارا ٹونٹی ٹوینٹی بائس چھببیس ستائس اٹھائس تھرٹی تنتیس پنتیس سنتیس فورٹی فارٹی
         تنتالیس پنتالیس سنتالیس ففٹی فیفٹی اکاون تریپن سکسٹی ترسٹھ چوسٹھ پنسٹھ اٹھسٹھ سیونٹی پچھتر پچھہتر چھیہتر ستہتر اٹھتر ایٹی نائنٹی اکانوے پچیانوے
         نناوے اڑھائی ہنڈرڈ تھاؤزنڈ تھاؤزینڈ ساڑے ساڈھے روپیا ڈالرز منٹس پرسنٹ پرسینٹ پرسنٹیج سویرے جمعے منڈے ٹیوزڈے سنیچر سینچر',
        'theen chhay chhey giyarah gyara giara gayarah giarah baarah teerah chodah choda chauda chowda chawda pandra pandarah pundrah pundra pandhra
         soula satra sattrah athara attharah atthara atharha unnees unnis ikkees ikees ikkis ikis akees baees baais bayees baayis taees teyees tayees
         teyis taeis chaubees chobees chobis chaubis chobes pachees pachis pachchees pacchis pchees pachess chabbees chhabbees chabis chabbis chhabbis
         chabees sattaees satais sataees sattais sataais atthaees athais athaees atthais athaais untees unattis untis unatees unattees ikattees iktees
         ikattis iktis ikatees battees batees battis taintees tentis taintis tentees tetees chauntees chontees chauntis chontis paintees pentees paintis
         pentis chattees chhattees chatees chattis chatis saintees sentees saintis adtees adtis arhtees untalees unchalees untalis untaalees untaalis
         chalis chaalees chaalis chaliss iktalees iktalis iktaalees iktaalis bayalees bialees byalees bayalis taintalees tentalees tentalis taintalis
         chawalees chualees chavalees chawalis chauwalees paintalees pentalees paintalis pentalis chiyalees chhiyalees chialees chiyalis saintalees
         sentalees saintalis artees artalees adtalees artalis unchas unchaas pachass ikawan ikyawan ikkawan ikyavan bawan baawan tarpan tirpan tirepan chauwan
         pachpan pachhpan chappan chhappan sattawan satawan atthawan athawan unsath saatth iksath iksat basath baasath tirsath tresath tirsat chonsath
         chaunsath chosath painsath pensath chiyasath chhiyasath sarsath sadsath arsath adsath unhattar unhatar ikhattar ikhatar bahattar bahatar tihattar
         tehattar chohattar chauhattar pichattar pachhattar pachattar pichatar pachatar chihattar chhihattar satattar sathattar athattar atthattar unasi
         unnasi ikyasi ikasi bayasi tirasi terasi chaurasi chorasi pachasi pichasi chiyasi chhiyasi sattasi satasi atthasi athasi nawasi nauasi navvay
         nawway nawwe nabbay ikanway ikyanwe ikanwe ikyanway banway banwe baanway tiranway tiranwe chauranway choranway pachanway pichanway pachanwe
         chiyanway chhiyanway sattanway satanway atthanway athanway ninanway ninyanwe ninnanway ninanwe hazaron hzar laakh karod cror karore
         dairh deirh daidh dhaai adhai dhayi arhai saarhe sadhe saadhe sarhay ponay paunay pauney aadhe aadhi adhe chauthai
         reyal riyaal dirhum derham dirhm dolar rupaye rupaiye rupiya rupaya rupey fisad feesad parcent pasent persent
         ghanta ghante ghantay ghanton ghnte dinon hafta hafte haftay hafton haftey mahina mahine mahinay mahino mahinon maheena maheene maheenay mahiney
         saalon subah subha dopahar dopeher itwaar atwar atwaar etwar somwar somvaar budhh jumeraat jumairat jumayrat sanichar sanicher
         janvari janwari farvari farwari julai agast sitambar aktobar disambar parsoun tmrw',
    ];

    /**
     * Spoken Arabic glues the number together, each speaker a little differently: eleven to nineteen (احداشر, خمسطعش), and three
     * to nine hundred (ثلاثميت, خمسةمية). Folded, as UrduText does it.
     */
    private const GLUED = '/^(?:(?:ا?حد|اہد|ا?[ثط]ن|اتن)ا?[عا]ش(?:رہ?)?|(?:ثلاث|ثلث|ثلا|ثل|تلات|تلت|تلا|تل|اربعہ?|خمسہ?|ستہ?|س|سبعہ?|[ثت]مانیہ?|[ثت]مان|[ثت]من|تسعہ?)[تط][عا]شر?'
        .'|(?:ثلاث|ثلث|ثلا|تلات|تلت|تل|اربعہ?|خمسہ?|خم|ستہ?|سبعہ?|[ثت]مانیہ?|[ثت]مان|[ثت]من|تسعہ?)م(?:ا?یہ|یت))$/u';

    /**
     * Words that are more often something else: a name, a plain word, a letter. They count when both sides have nothing but
     * such words ("am" → "pm", "Sat" → "Sun", the K of "5 K" → M), or beside a sure one ("5 km" → "5 m").
     */
    private const MAYBE = [
        'k m b g h l s t am pm st nd rd th dh sr qr kd bd us re try cad lira cent tn mn mln bn bln cr mg gm gms lb lbs oz ton tons ltr ml cm
         mm mile miles ft feet foot sqft sqm kb mb gb tb hz khz mhz ghz kw kwh mw hp pc pcs piece pieces wk wks mo yr yrs once
         jan feb mar apr jun jul aug sep sept oct nov dec mon tue tues wed thu thur thurs fri sat sun night
         do teen char saat aath nau das dus bees tees saath sattar assi nabbe sau arab sawa paune aaj kal peer mangal budh juma
         next last grand quarters bucks rupay mint mints lack arb mai joon
         aik eik dou tin pach chay che cheh chah chey ath aat nou baara bara tera sola satara unis bis bess bais teis tis batis sentis artis bialis
         bavan trepan chawan chavan chapan unsat sath satter asi biasi navay nabay der dhae so sou soo sava saday saray pone adhi
         din dino saal sal parson parso aj sham shaam raat pir jumma jummah jumah jumay jumme
         fajr fajar dhuhr zuhr zohar duhr asr asar maghrib magrib isha eesha agla agle agli agly pichla pichle pichli',
        'بہتر چون سوا پہلے پیر منگل بدھ کل روز رات محرم رجب شعبان رمضان شوال
         ٹین پونا پون پہر اگلا اگلے اگلی پچھلا پچھلے پچھلی گزشتہ آئندہ فجر ظہر عصر مغرب عشا',
        'في أول ثاني أحد آب محرم رجب شعبان رمضان شوال ليلا يوم
         وحدة متين سمية سماية سميت باكر بكرى ليل ليلة صباح عشاء ربوع خميس سبت بعد عقب جاي قادم ياي مقبل ماضي',
    ];

    /** Whether writing [$to] for [$from] changes a number, or is about nothing but one. A number inside a name may stay: "covid 19" → "COVID-19". */
    public static function changedBy(string $from, string $to): bool
    {
        [$old, $new] = [self::read($from), self::read($to)];
        if (($old['sure'] || $new['sure']) && $old['numbers'] !== $new['numbers']) {
            // Only the spaces moved, in a name: "one drive" → "OneDrive". (With a digit it can be another number: "1 5" → "15".)
            return ! $new['words'] || preg_match('/\p{N}/u', $from.$to) === 1 || self::closed($from) !== self::closed($to);
        }

        return $old['numbers'] !== [] && ! $old['words'] && ! $new['words'];
    }

    /** Whether [$text] is nothing but a number, a date or a time. */
    public static function only(string $text): bool
    {
        $read = self::read($text);

        return $read['numbers'] !== [] && ! $read['words'];
    }

    /** Whether [$text] is [only] such, and none of its words is more often something else ("سوا", "so"). */
    public static function sure(string $text): bool
    {
        return self::only($text) && self::read($text)['sure'];
    }

    /** @return array{numbers: list<string>, sure: bool, words: bool} the numbers of [$text] in their order, and whether it has other words */
    private static function read(string $text): array
    {
        $read = ['numbers' => [], 'sure' => false, 'words' => false];
        // 4,000 and 3:30 are one number each; "5pm" is two parts; % and currency signs stand alone.
        $text = (string) preg_replace('/(?<![\p{L}\p{M}])([ap])\.\s?m(?![\p{L}\p{M}])/u', '$1m', UrduText::fold($text));
        $text = (string) preg_replace('/(?<![\p{L}\p{M}])(per|fi|fee|فی) (cent|sad|صد)(?![\p{L}\p{M}])/u', 'percent', $text);
        preg_match_all('~\p{N}+(?:[.,:/٫٬،-]\p{N}+)*|[\p{L}\p{M}]+|[%٪‰％﹪\p{Sc}]~u', $text, $parts);
        foreach ($parts[0] as $part) {
            $sure = preg_match('/^[\p{L}\p{M}]/u', $part) !== 1 ? true : self::lookUp($part);
            if ($sure === null) {
                $read['words'] = true;

                continue;
            }
            $read['numbers'][] = $part;
            $read['sure'] = $read['sure'] || $sure;
        }

        return $read;
    }

    /** True for a sure number word, false for one that may be something else, null for any other word. */
    private static function lookUp(string $word): ?bool
    {
        /** @var array<string, bool>|null $known */
        static $known = null;
        $known ??= array_fill_keys(self::folded(self::SURE), true) + array_fill_keys(self::folded(self::MAYBE), false);
        if (isset($known[$word]) || preg_match(self::GLUED, $word) === 1) {
            return $known[$word] ?? true;
        }
        // Arabic writes "and", "by", "for" and "the" onto the word (وعشرين, بخمسة, الدرهم); Urdu the "th" (پانچواں, دسویں).
        foreach (['/^[وف]?[بلک]?ال(?=..)/u', '/^لل(?=...)/u', '/^[وف]?[بلک]?(?=...)/u', '/(?<=..)و(?:اں|یں)$/u'] as $glued) {
            $bare = (string) preg_replace($glued, '', $word);
            if (isset($known[$bare]) || preg_match(self::GLUED, $bare) === 1) {
                return $known[$bare] ?? true;
            }
        }

        return null;
    }

    /** [$text] without its spaces and hyphens. */
    private static function closed(string $text): string
    {
        return (string) preg_replace('/[\s\p{Pd}]+/u', '', UrduText::fold($text));
    }

    /**
     * @param  list<string>  $lists
     * @return list<string>
     */
    private static function folded(array $lists): array
    {
        return preg_split('/\s+/u', UrduText::fold(implode(' ', $lists)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
}
