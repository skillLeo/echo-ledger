"""300 ordinary nouns of the three languages, among them the ones that sound or look like a number word or a coin. What stands behind "a month and a
quarter" may own the quarter, and no list of owners ever ends: so sure_numbers.py plays all of these, and the reader may know none of them."""
NOUNS = {
    "en": """deposit payment share hour break burger pound cup teaspoon mile inch acre page turn slice bottle glass pack box bag tank load refund discount bonus commission
        salary rent fee fine tax loan advance balance invoice order delivery shipment stock profit loss margin interest rate stake refill portion helping pint litre gram kilo ton
        meeting lesson shift holiday trip flight night weekend season term contract lease notice warranty trial visit call chapter episode song album movie game
        chicken lamb cake pizza bread butter sugar salt rice coffee tea water juice milk cheese apple melon buck mill mint dye die quid pro quo plot field yard garden house room
        floor wall door window car truck engine wheel road street bridge team crew class group family office shop market town village""".split(),
    "ar": """الإيجار إيجار الدفعة دفعة العربون عربون الراتب راتب القسط قسط الكمية كمية البضاعة بضاعة الشحنة شحنة الطلبية طلبية الأرض أرض البيت بيت الشقة شقة الوحدة وحدة الغرفة
        غرفة المحل محل المكتب مكتب المخزن مخزن السيارة سيارة الشاحنة شاحنة الدوام دوام الإجازة إجازة الرحلة رحلة الاجتماع اجتماع الدرس درس الحصة حصة العمولة عمولة الخصم خصم الربح
        ربح الفائدة فائدة الضريبة ضريبة الرسوم رسوم الضمان ضمان العقد عقد لحم دجاج سمك خبز سكر رز قهوة شاي ماء حليب جبنة تفاح بطيخ عسل زيت علبة كرتون كيس قنينة صندوق
        لوح متر فدان دونم طن رطل ملعقة كوب صفحة فصل حلقة موسم فريق عائلة شارع سوق قرية""".split(),
    "ur": """کرایہ ادائیگی حصہ تنخواہ قسط بیانہ رقم مال آرڈر سامان زمین گھر مکان فلیٹ کمرہ دکان دفتر گودام گاڑی ٹرک انجن سڑک گلی پل چھٹی سفر ملاقات سبق کلاس شفٹ کمیشن
        رعایت منافع نقصان سود ٹیکس فیس جرمانہ قرض بل ضمانت معاہدہ گوشت مرغی مچھلی روٹی چینی نمک چاول چائے کافی پانی دودھ پنیر سیب تربوز شہد تیل ڈبہ کارٹن تھیلا بوتل
        پیالی چمچ صفحہ باب قسمت موسم ٹیم خاندان بازار گاؤں کپڑا سوٹ جوتے کتاب قلم میز کرسی دروازہ کھڑکی دیوار فرش باغ کھیت ڈائی دھائی دہائی سوال سوات صبح ڈیل""".split(),
}
