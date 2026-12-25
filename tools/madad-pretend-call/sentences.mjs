// What the people in made calls say: an invented shop that orders from an invented supplier. Everything stands here in
// English, Arabic and Urdu, with a place for each fact, for example {amount}. No person, firm or price is real.

/** One way to hear a fact: its value, how it is written in each language, and its unit. */
const heard = (value, en, ar, ur, unit) => ({ value, unit, said: { en, ar, ur } });

/** 15000 → 15,000 */
const digits = (number) => String(number).replace(/\B(?=(\d{3})+$)/g, ',');

/** Every number of the pairs with the same words behind it. */
const each = (pairs, words, unit) => pairs.map((pair) => pair.map((n) => heard(n, ...words(digits(n)), unit)));

/**
 * The facts by the name of their place, each with pairs that sound alike on a phone: one ear can hear the one and
 * another ear the other. A value or a unit that is a word of the line itself has one form for each language.
 */
export const FACTS = {
  amount: {
    kind: 'amount',
    pairs: [
      ...each([[15_000, 50_000], [7_000, 9_000], [16_500, 60_500]], (n) => [`${n} riyals`, `${n} ريال`, `${n} ریال`], 'riyal'),
      ...each([[13_000, 30_000], [1_400, 4_000]], (n) => [`${n} dirhams`, `${n} درهم`, `${n} درہم`], 'dirham'),
    ],
  },
  percent: { kind: 'percent', pairs: each([[15, 50], [13, 30], [14, 40]], (n) => [`${n}%`, `${n}%`, `${n}%`]) },
  count: {
    kind: 'number',
    pairs: [
      ...each([[16, 60], [18, 80]], (n) => [`${n} cartons`, `${n} كرتونًا`, `${n} کارٹن`], { en: 'cartons', ar: 'كرتون', ur: 'کارٹن' }),
      ...each([[17, 70]], (n) => [`${n} chairs`, `${n} كرسيًا`, `${n} کرسیاں`], { en: 'chairs', ar: 'كرسي', ur: 'کرسیاں' }),
    ],
  },
  low: { kind: 'number', end: 'low', pairs: each([[30, 13], [14, 40]], (n) => [n, n, n]) },
  high: {
    kind: 'number', end: 'high', pairs: each([[60, 16], [80, 18]], (n) => [`${n} chairs`, `${n} كرسيًا`, `${n} کرسیاں`], { en: 'chairs', ar: 'كرسي', ur: 'کرسیاں' }),
  },
  duration: { kind: 'duration', pairs: each([[13, 30], [14, 40]], (n) => [`${n} days`, `${n} يومًا`, `${n} دن`], 'day') },
  time: {
    kind: 'time',
    pairs: [[[330, '5:30'], [570, '9:30']], [[315, '5:15'], [350, '5:50']]].map((pair) => pair.map(([min, said]) => heard({ min }, said, said, said))),
  },
  date: {
    kind: 'date',
    pairs: [
      [heard({ day: 13, month: 2 }, '13 February', '13 فبراير', '13 فروری'), heard({ day: 30, month: 1 }, '30 January', '30 يناير', '30 جنوری')],
      [heard({ day: 14, month: 3 }, '14 March', '14 مارس', '14 مارچ'), heard({ day: 4, month: 3 }, '4 March', '4 مارس', '4 مارچ')],
    ],
  },
  weekday: {
    kind: 'weekday',
    pairs: [
      [heard('tuesday', 'Tuesday', 'الثلاثاء', 'منگل'), heard('thursday', 'Thursday', 'الخميس', 'جمعرات')],
      [heard('sunday', 'Sunday', 'الأحد', 'اتوار'), heard('monday', 'Monday', 'الاثنين', 'پیر')],
    ],
  },
  // کل is yesterday or tomorrow, so an Urdu line keeps the word.
  day: { kind: 'day', pairs: [[heard({ en: 'tomorrow', ar: 'tomorrow', ur: 'kal' }, 'tomorrow', 'غدًا', 'کل'), heard('today', 'today', 'اليوم', 'آج')]] },
  month: { kind: 'month', pairs: [[heard(6, 'June', 'يونيو', 'جون'), heard(7, 'July', 'يوليو', 'جولائی')]] },
  per: { kind: 'per', pairs: [[heard('month', 'every month', 'كل شهر', 'ہر مہینے'), heard('week', 'every week', 'كل أسبوع', 'ہر ہفتے')]] },
  prayer: {
    kind: 'prayer', pairs: [[heard('maghrib', 'after Maghrib', 'بعد المغرب', 'مغرب کے بعد', 'after'), heard('asr', 'after Asr', 'بعد العصر', 'عصر کے بعد', 'after')]],
  },
  event: { kind: 'event', pairs: [[heard('eid', 'after Eid', 'بعد العيد', 'عید کے بعد', 'after'), heard('ramadan', 'after Ramadan', 'بعد رمضان', 'رمضان کے بعد', 'after')]] },
  code: { kind: 'code', pairs: [[heard('4471', '4471', '4471', '4471'), heard('4417', '4417', '4417', '4417')]] },
  not: { kind: 'not', pairs: [[heard('not', 'can’t', 'لا يمكننا', 'نہیں بدل سکتے'), heard(null, 'can', 'يمكننا', 'بدل سکتے ہیں')]] },
  name: {
    kind: 'name',
    pairs: [['Hamad', 'حمد', 'حمد', 'Hamdan', 'حمدان', 'حمدان'], ['Salem', 'سالم', 'سالم', 'Salim', 'سليم', 'سلیم']]
      .map((names) => [names.slice(0, 3), names.slice(3)].map(([en, ar, ur]) => heard({ en, ar, ur }, en, ar, ur))),
  },
  yes: { kind: 'yesno', pairs: [[heard('yes', 'Yes', 'نعم', 'جی ہاں'), heard('no', 'No', 'لا', 'نہیں')]] },
  but: { kind: 'yesno', pairs: [[heard('not yet', 'Yes, but', 'نعم، لكن', 'جی ہاں، لیکن'), heard('yes', 'Yes', 'نعم', 'جی ہاں')]] },
  word: { kind: 'word', pairs: [[['labels', 'الملصقات', 'لیبل'], ['tables', 'الطاولات', 'ٹیبل']].map(([en, ar, ur]) => heard({ en, ar, ur }, en, ar, ur))] },
};

const inThree = (list) => list.map(([en, ar, ur]) => ({ en, ar, ur }));

/** What anybody may say at any time. */
export const SENTENCES = inThree([
  ['Good morning, can you hear me?', 'صباح الخير، هل تسمعني؟', 'صبح بخیر، کیا میری آواز آ رہی ہے؟'],
  ['Let me ask the warehouse and call you back.', 'دعني أسأل المستودع ثم أتصل بك.', 'میں گودام سے پوچھ کر آپ کو فون کرتا ہوں۔'],
  ['That sounds good to me.', 'هذا يبدو جيدًا.', 'مجھے یہ ٹھیک لگتا ہے۔'],
  ['The boxes must stay dry, so please keep them inside.', 'يجب أن تبقى الصناديق جافة، فاحفظوها في الداخل.', 'ڈبے خشک رہنے چاہئیں، اس لیے انہیں اندر رکھیں۔'],
  ['Our driver knows the way to your shop.', 'سائقنا يعرف الطريق إلى محلكم.', 'ہمارا ڈرائیور آپ کی دکان کا راستہ جانتا ہے۔'],
  ['How many people work in the new office?', 'كم شخصًا يعمل في المكتب الجديد؟', 'نئے دفتر میں کتنے لوگ کام کرتے ہیں؟'],
  ['A moment please, I am looking for the paper.', 'لحظة من فضلك، أبحث عن الورقة.', 'ذرا رکیے، میں کاغذ ڈھونڈ رہا ہوں۔'],
  ['The label has to show the name in both languages.', 'يجب أن يظهر الاسم على الملصق باللغتين.', 'لیبل پر نام دونوں زبانوں میں ہونا چاہیے۔'],
  ['Last time the delivery came late, and the shop was closed.', 'في المرة الماضية تأخر التوصيل، وكان المحل مغلقًا.', 'پچھلی بار ڈیلیوری دیر سے آئی اور دکان بند تھی۔'],
  ['Please send me the list, then I can check every line.', 'أرسل لي القائمة حتى أراجع كل بند.', 'مجھے فہرست بھیج دیں، پھر میں ہر لائن دیکھ لوں گا۔'],
  ['{yes}, that works for us.', '{yes}، هذا يناسبنا.', '{yes}، یہ ہمارے لیے ٹھیک ہے۔'],
  ['The full price is {amount} with delivery.', 'السعر الكامل {amount} مع التوصيل.', 'پوری قیمت {amount} ہے، ڈیلیوری کے ساتھ۔'],
  ['We need {count} before the opening.', 'نحتاج {count} قبل الافتتاح.', 'ہمیں افتتاح سے پہلے {count} چاہئیں۔'],
  ['We need between {low} and {high} for the fair.', 'نحتاج من {low} إلى {high} للمعرض.', 'ہمیں نمائش کے لیے {low} سے {high} چاہئیں۔'],
  ['Can we meet on {weekday} at {time}?', 'هل نلتقي يوم {weekday} الساعة {time}؟', 'کیا ہم {weekday} کو {time} بجے مل سکتے ہیں؟'],
  ['The first payment is {percent}, the rest after delivery.', 'الدفعة الأولى {percent}، والباقي بعد التسليم.', 'پہلی ادائیگی {percent} ہے، باقی ڈیلیوری کے بعد۔'],
  ['The contract starts on {date}.', 'يبدأ العقد في {date}.', 'معاہدہ {date} سے شروع ہوگا۔'],
  ['{name} will send the drawings {day}.', 'سيرسل {name} الرسومات {day}.', '{name} {day} ڈرائنگ بھیج دیں گے۔'],
  ['The next delivery is {count} for {amount}.', 'الشحنة القادمة {count} بسعر {amount}.', 'اگلی ڈیلیوری {count} کی ہے، قیمت {amount}۔'],
  ['With a large order you get {percent} off.', 'مع الطلب الكبير لك خصم {percent}.', 'بڑے آرڈر پر آپ کو {percent} رعایت ملے گی۔'],
  ['I will talk to {name} {prayer} and let you know.', 'سأتكلم مع {name} {prayer} وأخبرك.', 'میں {prayer} {name} سے بات کر کے بتاتا ہوں۔'],
  ['We pay {amount} {per} for the storage.', 'ندفع {amount} {per} مقابل التخزين.', 'ہم گودام کے لیے {per} {amount} دیتے ہیں۔'],
  ['Is {date} still possible for the delivery?', 'هل ما زال {date} ممكنًا للتسليم؟', 'کیا {date} کو ڈیلیوری اب بھی ممکن ہے؟'],
  ['The work takes {duration} from the first morning.', 'يستغرق العمل {duration} من الصباح الأول.', 'کام میں پہلی صبح سے {duration} لگیں گے۔'],
  ['We {not} change the colour after the order.', '{not} تغيير اللون بعد الطلب.', 'ہم آرڈر کے بعد رنگ {not}۔'],
  ['The old shelves go {event}.', 'ننقل الرفوف القديمة {event}.', 'پرانی شیلفیں {event} جائیں گی۔'],
  ['The new shop opens in {month}.', 'يفتح المحل الجديد في {month}.', 'نئی دکان {month} میں کھلے گی۔'],
  ['The order has the number {code}.', 'رقم الطلب هو {code}.', 'آرڈر کا نمبر {code} ہے۔'],
  ['Please check the {word} before you pack them.', 'افحص {word} قبل التغليف من فضلك.', 'پیک کرنے سے پہلے {word} دیکھ لیں۔'],
  // A smiley is two UTF-16 units and one character: a reader that counts characters marks the wrong words behind it.
  ['Good 👍 then {amount} it is.', 'ممتاز 👍 إذن {amount}.', 'بہت خوب 👍 تو پھر {amount}۔'],
]);

/** The names of the facts in a sentence: 'We need {count}.' → [count]. */
export const keysOf = (words) => [...words.matchAll(/\{(\w+)\}/g)].map(([, key]) => key);

/** The first sentence with these facts in it, and no other: `the('amount', 'per')`. */
export const the = (...keys) => SENTENCES.find(({ en }) => keysOf(en).sort().join() === [...keys].sort().join());

/** What only one moment of a call needs. AGAIN: somebody was asked and says a fact again, {fact} is its place. */
export const [AGAIN, YES, YES_BUT, READ_PRICE, READ_DAYS, BROKEN_OFF, NOISE] = inThree([
  ['I said {fact}.', 'قلت {fact}.', 'میں نے کہا {fact}۔'],
  ['{yes}.', '{yes}.', '{yes}۔'],
  ['{but} I have to ask my partner first.', '{but} يجب أن أسأل شريكي أولًا.', '{but} پہلے مجھے اپنے ساتھی سے پوچھنا ہے۔'],
  ['So {amount} for the shelves, with delivery. Is that right?', 'إذن {amount} للرفوف مع التوصيل. هل هذا صحيح؟', 'تو شیلفوں کے لیے {amount}، ڈیلیوری کے ساتھ۔ کیا یہ درست ہے؟'],
  ['And the work takes {duration}. Is that right?', 'والعمل يستغرق {duration}. هل هذا صحيح؟', 'اور کام میں {duration} لگیں گے۔ کیا یہ درست ہے؟'],
  ['The next delivery is {count} for', 'الشحنة القادمة {count} بسعر', 'اگلی ڈیلیوری {count} کی ہے، قیمت'],
  ['Hm, hm', 'هم، هم', 'ہم، ہم'],
]);

/** The short question our user can ask about two readings, and the two in one text. */
export const QUESTION = { en: (a, b) => `Was that ${a} or ${b}?`, ar: (a, b) => `هل قلت ${a} أم ${b}؟`, ur: (a, b) => `آپ نے ${a} کہا یا ${b}؟` };
export const EITHER = { en: (a, b) => `${a} or ${b}?`, ar: (a, b) => `${a} أو ${b}؟`, ur: (a, b) => `${a} یا ${b}؟` };
