// The words of People & projects in English, Arabic and Urdu. The texts of the design (design/source: Client-files,
// Client-file, Teach-Madad, First-time) stand here as they are there; the rest was written beside them.
// needs_native_check: every ar and ur text waits for a native speaker's check before release.
import type { WindowLang } from "../../madad/words";

export type PeopleLang = WindowLang;
type Line = readonly [en: string, ar: string, ur: string];

const LINES = {
  title: ["People & projects", "الأشخاص والمشاريع", "لوگ اور پروجیکٹ"],
  about: [
    "Everyone you talk with, in one place. Madad remembers what was said and reminds you in the next call.",
    "كل من تتحدث معهم في مكان واحد. يتذكر مدد ما قيل ويذكّرك به في المكالمة القادمة.",
    "جن سے آپ بات کرتے ہیں، سب ایک جگہ۔ مدد یاد رکھتا ہے کہ کیا بات ہوئی اور اگلی کال میں یاد دلاتا ہے۔",
  ],
  add: ["Add a person or project", "أضف شخصًا أو مشروعًا", "شخص یا پروجیکٹ شامل کریں"],
  search: ["Search a name, a price or a word", "ابحث عن اسم أو سعر أو كلمة", "نام، قیمت یا کوئی لفظ تلاش کریں"],
  clearSearch: ["Clear search", "امسح البحث", "تلاش صاف کریں"],
  filter: ["Show", "عرض", "دکھائیں"],
  all: ["All", "الكل", "سب"],
  more: ["More", "المزيد", "مزید"],
  noneFound: ["Nothing found", "لا توجد نتائج", "کچھ نہیں ملا"],
  noneFoundAbout: ["Try another name, price or word.", "جرّب اسمًا أو سعرًا أو كلمة أخرى.", "کوئی اور نام، قیمت یا لفظ آزمائیں۔"],
  loading: ["Loading", "جارٍ التحميل", "لوڈ ہو رہا ہے"],
  failed: ["This could not be opened", "تعذّر فتح هذه الصفحة", "یہ صفحہ نہیں کھل سکا"],
  failedAbout: ["Nothing is lost. Try again in a moment.", "لم يُفقد شيء. حاول مرة أخرى بعد لحظات.", "کچھ ضائع نہیں ہوا۔ تھوڑی دیر میں دوبارہ کوشش کریں۔"],
  offline: ["You are offline", "أنت غير متصل بالإنترنت", "انٹرنیٹ نہیں چل رہا"],
  offlineAbout: ["This opens when you are online again.", "ستفتح هذه الصفحة عندما يعود الاتصال.", "انٹرنیٹ آتے ہی یہ صفحہ کھل جائے گا۔"],
  stale: ["You are offline. This is what was saved last.", "أنت غير متصل. هذا آخر ما تم حفظه.", "انٹرنیٹ نہیں چل رہا۔ یہ وہ ہے جو آخری بار محفوظ ہوا۔"],
  staleFailed: ["This may not be the newest.", "قد لا يكون هذا الأحدث.", "شاید یہ تازہ ترین نہیں ہے۔"],
  notSaved: ["This was not saved. Try again.", "لم يتم الحفظ. حاول مرة أخرى.", "یہ محفوظ نہیں ہوا۔ دوبارہ کوشش کریں۔"],
  again: ["Try again", "حاول مرة أخرى", "دوبارہ کوشش کریں"],
  close: ["Close", "إغلاق", "بند کریں"],
  cancel: ["Cancel", "إلغاء", "منسوخ کریں"],
  save: ["Save", "حفظ", "محفوظ کریں"],
  undo: ["Undo", "تراجع", "واپس کریں"],

  // The labels: one person's, and the filters'.
  "label.client": ["Client", "عميل", "کلائنٹ"],
  "label.supplier": ["Supplier", "مورّد", "سپلائر"],
  "label.developer": ["Developer", "مطوّر", "ڈویلپر"],
  "label.team": ["Team", "فريق", "ٹیم"],
  "label.project": ["Project", "مشروع", "پروجیکٹ"],
  "label.interview": ["Interview", "مقابلة", "انٹرویو"],
  "label.none": ["No label", "بلا تصنيف", "کوئی لیبل نہیں"],
  "labels.client": ["Clients", "العملاء", "کلائنٹس"],
  "labels.supplier": ["Suppliers", "المورّدون", "سپلائرز"],
  "labels.developer": ["Developers", "المطوّرون", "ڈویلپرز"],
  "labels.team": ["Teams", "الفرق", "ٹیمیں"],
  "labels.project": ["Projects", "المشاريع", "پروجیکٹس"],
  "labels.interview": ["Interviews", "المقابلات", "انٹرویوز"],

  // A card of the list.
  "next.call": ["Next call {when}", "المكالمة القادمة {when}", "اگلی کال {when}"],
  "next.meeting": ["Next meeting {when}", "الاجتماع القادم {when}", "اگلی میٹنگ {when}"],
  "next.interview": ["Next one {when}", "القادمة {when}", "اگلا {when}"],
  "last.call": ["Last call {when}", "آخر مكالمة {when}", "آخری کال {when}"],
  "last.meeting": ["Last meeting {when}", "آخر اجتماع {when}", "آخری میٹنگ {when}"],
  "last.interview": ["Last one {when}", "الأخيرة {when}", "آخری {when}"],
  noCallYet: ["No call yet", "لا مكالمات بعد", "ابھی کوئی کال نہیں"],
  today: ["today", "اليوم", "آج"],
  tomorrow: ["tomorrow", "غدًا", "کل"],
  yesterday: ["yesterday", "أمس", "گزشتہ کل"],
  // No letter of its own stands in this line, so in Arabic and Urdu a mark says which way it runs; without it a value
  // around it (a proof, "Next call …") would take it for left to right and show the time first.
  dayAndTime: ["{day}, {time}", "\u200f{day}، {time}", "\u200f{day}، {time}"],
  lastAgreed: ["Last agreed", "آخر اتفاق", "آخری اتفاق"],
  toSettle: ["To settle", "لم يُحسم", "طے ہونا باقی"],
  mustHave: ["Must have", "لا بد منه", "لازمی"],
  toPrepare: ["To prepare", "للتحضير", "تیاری"],
  nothing: ["Nothing", "لا شيء", "کچھ نہیں"],
  nothingOpen: ["Nothing open", "لا شيء مفتوح", "کچھ باقی نہیں"],
  ready: ["Ready", "جاهز", "تیار"],
  notReady: ["Not ready yet", "ليس جاهزًا بعد", "ابھی تیار نہیں"],
  cv: ["My CV", "سيرتي الذاتية", "میری CV"],
  and: ["{a} and {b}", "{a} و{b}", "{a} اور {b}"],

  // The calls that are in no file.
  "loose.number": [
    "One came from {name}’s number. Put it in {name}’s file, so Madad can use it next time.",
    "إحداها من رقم {name}. ضعها في ملف {name} ليستخدمها مدد في المرة القادمة.",
    "ایک {name} کے نمبر سے آئی تھی۔ اسے {name} کی فائل میں رکھیں تاکہ مدد اگلی بار اسے استعمال کر سکے۔",
  ],
  "loose.name": [
    "{name} is named in one. Put it in {name}’s file, so Madad can use it next time.",
    "ورد اسم {name} في إحداها. ضعها في ملف {name} ليستخدمها مدد في المرة القادمة.",
    "ایک میں {name} کا نام آیا ہے۔ اسے {name} کی فائل میں رکھیں تاکہ مدد اگلی بار اسے استعمال کر سکے۔",
  ],
  "loose.none": [
    "Put a call in a file, so Madad can use it next time.",
    "ضع المكالمة في ملف ليستخدمها مدد في المرة القادمة.",
    "کال کو کسی فائل میں رکھیں تاکہ مدد اگلی بار اسے استعمال کر سکے۔",
  ],
  putInFile: ["Put in {name}’s file", "ضعها في ملف {name}", "{name} کی فائل میں رکھیں"],
  chooseMyself: ["Choose myself", "أختار بنفسي", "میں خود چنوں گا"],
  whichCalls: ["Which calls?", "أي مكالمات؟", "کون سی کالز؟"],
  whoseFile: ["Whose file?", "ملف من؟", "کس کی فائل؟"],
  putThere: ["Put in the file", "ضع في الملف", "فائل میں رکھیں"],
  filed: ["Now in {name}’s file", "أصبحت في ملف {name}", "اب {name} کی فائل میں ہے"],

  // Add a person or project, Rename.
  addAbout: ["A name is enough. You can add the rest later.", "الاسم يكفي. يمكنك إضافة الباقي لاحقًا.", "نام کافی ہے۔ باقی بعد میں شامل کر سکتے ہیں۔"],
  name: ["Name", "الاسم", "نام"],
  nameHint: ["For example: James · Harbor Foods", "مثال: جيمس · Harbor Foods", "مثال: جیمز · Harbor Foods"],
  who: ["What is it?", "ما هو؟", "یہ کون ہے؟"],
  addIt: ["Add", "إضافة", "شامل کریں"],
  nameMissing: ["Write a name first.", "اكتب اسمًا أولًا.", "پہلے نام لکھیں۔"],
  nameTaken: ["You already have {name}.", "لديك {name} بالفعل.", "{name} پہلے سے موجود ہے۔"],
  rename: ["Rename", "إعادة تسمية", "نام بدلیں"],

  // Where the person is, on their page and in its small window.
  whereIs: ["Where is {name}?", "أين {name}؟", "{name} کہاں ہیں؟"],
  whereWhy: ["So Madad knows the days off and the clock there.", "ليعرف مدد أيام العطلة والوقت هناك.", "تاکہ مدد کو وہاں کی چھٹیوں اور وقت کا پتا ہو۔"],
  isIt: ["{place}?", "\u200f{place}؟", "\u200f{place}؟"],
  cityCountry: ["{city}, {country}", "\u200f{city}، {country}", "\u200f{city}، {country}"],
  timeThere: ["{time} there now", "الوقت هناك الآن {time}", "وہاں ابھی {time}"],
  yes: ["Yes", "نعم", "ہاں"],
  no: ["No", "لا", "نہیں"],
  otherPlace: ["Another place", "مكان آخر", "کوئی اور جگہ"],
  change: ["Change", "تغيير", "بدلیں"],
  takeAway: ["Take away", "إزالة", "ہٹائیں"],
  placeGone: ["The place is taken away", "تمت إزالة المكان", "جگہ ہٹا دی گئی"],
  country: ["Country", "البلد", "ملک"],
  countryHint: ["Type the first letters", "اكتب الحروف الأولى", "پہلے حروف لکھیں"],
  countryMissing: ["Choose a country from the list.", "اختر بلدًا من القائمة.", "فہرست سے ملک چنیں۔"],
  countryNone: ["No country with this name", "لا يوجد بلد بهذا الاسم", "اس نام کا کوئی ملک نہیں"],
  city: ["City", "المدينة", "شہر"],
  cityHint: ["Only if you know it", "فقط إن كنت تعرفها", "صرف اگر معلوم ہو"],
  clock: ["Same time as in", "نفس التوقيت في", "وقت کس شہر جیسا ہے"],
  clockChoose: ["Choose a city", "اختر مدينة", "شہر چنیں"],

  // One person's page.
  where: ["Where you are", "أين أنت", "آپ کہاں ہیں"],
  aboutOne: [
    "Everything about {name} in one place. Madad reads it before the call and remembers it during the call.",
    "كل ما يخص {name} في مكان واحد. يقرؤه مدد قبل المكالمة ويتذكره أثناءها.",
    "{name} کی ہر بات ایک جگہ۔ مدد کال سے پہلے سب پڑھتا ہے اور کال کے دوران یاد رکھتا ہے۔",
  ],
  teach: ["Teach Madad", "علّم مدد", "مدد کو سکھائیں"],
  openCall: ["Open call window", "افتح نافذة المكالمة", "کال ونڈو کھولیں"],
  order: ["Madad reads in this order", "مدد يقرأ بهذا الترتيب", "مدد اس ترتیب سے پڑھتا ہے"],
  thisCall: ["This call", "هذه المكالمة", "یہ کال"],
  thisCallAbout: ["starts when you talk", "تبدأ عندما تتحدث", "جب آپ بات کریں گے"],
  knows: ["What Madad knows", "ما يعرفه مدد", "مدد کیا جانتا ہے"],
  calls: ["Calls and voice notes", "المكالمات والصوتيات", "کالز اور وائس نوٹس"],
  onlyCalls: ["Calls", "المكالمات", "کالز"],
  documents: ["Documents", "المستندات", "دستاویزات"],
  rules: ["Your rules", "تعليماتك", "آپ کی ہدایات"],
  auto: ["New calls with {name} are added here", "أضف مكالمات {name} الجديدة تلقائيًا", "{name} کی نئی کالز خود یہاں آتی ہیں"],
  hear: ["Hear it", "استمع", "سنیں"],
  hearOf: ["Hear it: {what}", "استمع: {what}", "سنیں: {what}"],
  open: ["Open", "افتح", "کھولیں"],
  openOf: ["Open: {what}", "افتح: {what}", "کھولیں: {what}"],
  "state.agreed": ["Both agreed", "وافق الطرفان", "دونوں راضی"],
  "state.document": ["From a document", "من مستند", "دستاویز سے"],
  "state.changed": ["Changed", "تغيّر", "بدل گیا"],
  "state.open": ["Still open", "ما زال مفتوحًا", "ابھی باقی"],
  "state.them": ["{name} said", "قاله {name}", "{name} نے کہا"],
  "state.me": ["You said", "أنت قلته", "آپ نے کہا"],
  "state.noted": ["You wrote it", "أنت كتبته", "آپ نے لکھا"],
  before: ["Before: {value}, on {day}", "قبل ذلك: {value} في {day}", "پہلے: {value}، {day} کو"],
  knowsNothing: ["Madad knows nothing here yet", "لا يعرف مدد شيئًا هنا بعد", "مدد ابھی یہاں کچھ نہیں جانتا"],
  knowsNothingAbout: [
    "Add a call, a file or a few words. Madad finds the prices, dates and promises in it.",
    "أضف مكالمة أو ملفًا أو بضع كلمات. سيجد مدد الأسعار والتواريخ والوعود فيها.",
    "کوئی کال، فائل یا چند الفاظ شامل کریں۔ مدد اس میں سے قیمتیں، تاریخیں اور وعدے نکال لے گا۔",
  ],
  noCalls: ["No calls here yet", "لا مكالمات هنا بعد", "یہاں ابھی کوئی کال نہیں"],
  noCallsAbout: ["Calls with {name} show here.", "تظهر هنا مكالماتك مع {name}.", "{name} کے ساتھ کالز یہاں آئیں گی۔"],
  "source.call": ["Call", "مكالمة", "کال"],
  "source.voice_note": ["Voice note", "رسالة صوتية", "وائس نوٹ"],
  "source.voice": ["Your voice", "صوتك", "آپ کی آواز"],
  "source.email": ["Old email", "بريد قديم", "پرانی ای میل"],
  "source.web": ["Web page", "صفحة ويب", "ویب صفحہ"],
  "source.user": ["You wrote it", "أنت كتبته", "آپ نے لکھا"],
  "source.text": ["Pasted text", "نص ملصق", "پیسٹ کیا ہوا متن"],
  // The word and its number stay on one line.
  minute: ["minute\u00a0{time}", "الدقيقة\u00a0{time}", "منٹ\u00a0{time}"],
  page: ["page\u00a0{n}", "صفحة\u00a0{n}", "صفحہ\u00a0{n}"],
  addedOn: ["added {day}", "أضيف في {day}", "{day} کو شامل ہوا"],
  drop: ["Drop a file here, or choose one", "ضع ملفًا هنا أو اختر ملفًا", "فائل یہاں چھوڑیں یا چنیں"],
  dropKinds: ["PDF, Word, Excel, pictures, text and voice notes", "PDF وWord وExcel والصور والنصوص والرسائل الصوتية", "PDF، Word، Excel، تصویریں، متن اور وائس نوٹس"],

  // Your rules.
  rulePlace: ["Write a rule in your own words", "اكتب تعليمة بكلماتك", "اپنے الفاظ میں ہدایت لکھیں"],
  ruleNote: [
    "Madad follows your rules during the call. If {name} asks for something else, you see a check with the rule number.",
    "يلتزم مدد بتعليماتك أثناء المكالمة. إذا طلب {name} شيئًا مختلفًا يظهر لك تنبيه مع رقم التعليمة.",
    "مدد کال کے دوران آپ کی ہدایات پر چلتا ہے۔ اگر {name} کچھ اور مانگے تو ہدایت کے نمبر کے ساتھ آپ کو بتا دیا جاتا ہے۔",
  ],
  ruleIdeas: ["Rules you may need", "تعليمات قد تحتاجها", "یہ ہدایات کام آ سکتی ہیں"],
  onlyYou: ["Only you see this", "أنت فقط ترى هذا", "یہ صرف آپ دیکھتے ہیں"],
  hidden: ["Private rule", "تعليمة خاصة", "نجی ہدایت"],
  show: ["Show", "إظهار", "دکھائیں"],
  hide: ["Hide", "إخفاء", "چھپائیں"],
  fix: ["Fix", "تعديل", "درست کریں"],
  fixOf: ["Fix: {what}", "تعديل: {what}", "درست کریں: {what}"],
  showOf: ["Show rule {n}", "أظهر التعليمة {n}", "ہدایت {n} دکھائیں"],
  hideOf: ["Hide rule {n}", "أخفِ التعليمة {n}", "ہدایت {n} چھپائیں"],
  fixRule: ["Fix rule {n}", "عدّل التعليمة {n}", "ہدایت {n} درست کریں"],
  remove: ["Delete", "حذف", "حذف کریں"],
  ruleGone: ["Rule deleted", "حُذفت التعليمة", "ہدایت حذف ہو گئی"],

  // Try it before the call.
  try: ["Try it before the call", "جرّبه قبل المكالمة", "کال سے پہلے آزمائیں"],
  tryAbout: ["Tap a sentence {name} could say.", "اضغط على جملة قد يقولها {name}.", "ایسا جملہ دبائیں جو {name} کہہ سکتے ہیں۔"],
  sayThis: ["Say this", "قل هذا", "یہ کہیں"],
  quiet: ["Nothing to fix", "كل شيء سليم", "سب ٹھیک ہے"],
  quietAbout: ["Madad stays quiet. {words} needs no check.", "يبقى مدد صامتًا. {words} لا تحتاج إلى تنبيه.", "مدد خاموش رہتا ہے۔ {words} پر کچھ بتانے کی ضرورت نہیں۔"],
  ruleNumber: ["Your rules · number {n}", "تعليماتك · رقم {n}", "آپ کی ہدایات · نمبر {n}"],
  looking: ["Madad is looking", "مدد يبحث", "مدد دیکھ رہا ہے"],

  // Teach Madad.
  teachAbout: ["Teach Madad about {name}", "علّم مدد عن {name}", "مدد کو {name} کے بارے میں سکھائیں"],
  teachOnce: ["Do it once. After that, Madad learns more from every call.", "افعلها مرة واحدة. بعدها يتعلم مدد أكثر من كل مكالمة.", "یہ ایک بار کریں۔ اس کے بعد مدد ہر کال سے مزید سیکھتا ہے۔"],
  backTo: ["Back to {name}", "العودة إلى {name}", "{name} پر واپس"],
  step1: ["Add", "أضف", "شامل کریں"],
  step1About: ["Calls, files, text or your own voice", "مكالمات أو ملفات أو نص أو صوتك", "کالز، فائلیں، متن یا آپ کی آواز"],
  chooseCalls: ["Choose calls", "اختر مكالمات", "کالز چنیں"],
  uploadFiles: ["Upload files", "ارفع ملفات", "فائلیں اپ لوڈ کریں"],
  pasteText: ["Paste text", "الصق نصًا", "متن پیسٹ کریں"],
  justTalk: ["Just talk about it", "تحدّث عنه فقط", "بس بول کر بتائیں"],
  dropMore: ["Drop more files here", "ضع المزيد من الملفات هنا", "مزید فائلیں یہاں چھوڑیں"],
  dropMoreKinds: ["PDF, Word, Excel, pictures and voice notes", "PDF وWord وExcel والصور والرسائل الصوتية", "PDF، Word، Excel، تصویریں اور وائس نوٹس"],
  read: ["Read", "قُرئ", "پڑھ لیا"],
  reading: ["Reading", "تتم القراءة", "پڑھ رہا ہے"],
  unread: ["Could not read", "تعذّرت القراءة", "نہیں پڑھ سکا"],
  yourText: ["Your text", "نصك", "آپ کا متن"],
  pasteAbout: ["A chat, an email or your notes about {name}.", "محادثة أو بريد أو ملاحظاتك عن {name}.", "{name} کے بارے میں چیٹ، ای میل یا آپ کے نوٹس۔"],
  callsNone: ["Every call is already in a file.", "كل المكالمات موجودة في ملفات.", "تمام کالز پہلے ہی کسی فائل میں ہیں۔"],
  step2: ["Check", "راجع", "چیک کریں"],
  step2About: ["Madad found these. Are they right?", "وجد مدد هذه المعلومات. هل هي صحيحة؟", "مدد کو یہ ملا ہے۔ کیا یہ ٹھیک ہے؟"],
  twoPrices: ["Two prices. Which one is right?", "سعران. أيهما الصحيح؟", "دو قیمتیں۔ کون سی ٹھیک ہے؟"],
  twoDates: ["Two dates. Which one is right?", "تاريخان. أيهما الصحيح؟", "دو تاریخیں۔ کون سی ٹھیک ہے؟"],
  twoAnswers: ["Two answers. Which one is right?", "إجابتان. أيهما الصحيحة؟", "دو جواب۔ کون سا ٹھیک ہے؟"],
  right: ["Right", "صحيح", "ٹھیک"],
  rightOf: ["Right: {what}", "صحيح: {what}", "ٹھیک: {what}"],
  notImportant: ["Not important", "غير مهم", "ضروری نہیں"],
  notImportantOf: ["Not important: {what}", "غير مهم: {what}", "ضروری نہیں: {what}"],
  fixValue: ["What is right?", "ما الصحيح؟", "ٹھیک کیا ہے؟"],
  saved: ["Saved", "تم الحفظ", "محفوظ ہو گیا"],
  allChecked: ["All checked", "تمت مراجعة كل شيء", "سب چیک ہو گیا"],
  allCheckedAbout: ["New facts show here after the next call.", "تظهر المعلومات الجديدة هنا بعد المكالمة القادمة.", "نئی باتیں اگلی کال کے بعد یہاں آئیں گی۔"],
  nothingFound: ["Add something first. Then Madad shows here what it found.", "أضف شيئًا أولًا، ثم يعرض مدد هنا ما وجده.", "پہلے کچھ شامل کریں۔ پھر مدد یہاں دکھائے گا کہ اسے کیا ملا۔"],
  step3: ["Try", "جرّب", "آزمائیں"],
  step3About: ["See what you will get in the call", "شاهد ما ستحصل عليه في المكالمة", "دیکھیں کہ کال میں آپ کو کیا ملے گا"],
  couldSay: ["What could {name} say?", "ماذا قد يقول {name}؟", "{name} کیا کہہ سکتے ہیں؟"],
  goodAnswer: ["Good answer", "إجابة جيدة", "اچھا جواب"],
  correctIt: ["Correct it", "صحّحه", "اسے درست کریں"],
  correctAbout: ["What should Madad say here?", "ماذا يجب أن يقول مدد هنا؟", "یہاں مدد کو کیا کہنا چاہیے؟"],
  thanks: ["Thank you. Madad keeps this.", "شكرًا. سيحتفظ مدد بهذا.", "شکریہ۔ مدد یہ یاد رکھے گا۔"],
  "gist.quiet": ["Madad stays quiet", "يبقى مدد صامتًا", "مدد خاموش رہتا ہے"],
  "gist.rule": ["Against your rule", "يخالف تعليمتك", "آپ کی ہدایت کے خلاف"],
  "gist.changed": ["Careful: it changed", "انتبه: تغيّر", "خیال رکھیں: بدل گیا"],
  "gist.note": ["A reminder", "تذكير", "ایک یاد دہانی"],
  madadReady: ["Madad is ready for {name}", "مدد جاهز لـ{name}", "مدد {name} کے لیے تیار ہے"],
  madadReading: ["Madad is reading", "مدد يقرأ الآن", "مدد پڑھ رہا ہے"],

  // The first time.
  firstAbout: ["Everything about one person or project, in one place.", "كل ما يخص شخصًا أو مشروعًا في مكان واحد.", "ایک شخص یا پروجیکٹ کی ہر بات ایک جگہ۔"],
  firstAgreed: ["You agreed {value}", "اتفقتما على {value}", "{value} طے ہوئے تھے"],
  first1: ["Put calls, voice notes and files inside.", "ضع فيه المكالمات والرسائل الصوتية والملفات.", "کالز، وائس نوٹس اور فائلیں اس میں رکھیں۔"],
  first2: ["Madad reads them before your call.", "يقرؤها مدد قبل مكالمتك.", "مدد کال سے پہلے سب پڑھ لیتا ہے۔"],
  first3: ["In the call, Madad reminds you, with proof.", "أثناء المكالمة يذكّرك مدد، ومعه الدليل.", "کال میں مدد ثبوت کے ساتھ یاد دلاتا ہے۔"],
} as const satisfies Record<string, Line>;

export type WordKey = keyof typeof LINES;

/** A number with its word, by the language's own plural forms (Arabic has a form of its own for two, and for 3 to 10). */
type Forms = Partial<Record<Intl.LDMLPluralRule, string>> & { other: string };
type Count = readonly [en: Forms, ar: Forms, ur: Forms];

const COUNTS = {
  calls: [
    { one: "{n} call", other: "{n} calls" },
    { zero: "لا مكالمات", one: "مكالمة واحدة", two: "مكالمتان", few: "{n} مكالمات", other: "{n} مكالمة" },
    { one: "{n} کال", other: "{n} کالز" },
  ],
  meetings: [
    { one: "{n} meeting", other: "{n} meetings" },
    { zero: "لا اجتماعات", one: "اجتماع واحد", two: "اجتماعان", few: "{n} اجتماعات", many: "{n} اجتماعًا", other: "{n} اجتماع" },
    { one: "{n} میٹنگ", other: "{n} میٹنگز" },
  ],
  practice: [
    { one: "{n} practice call", other: "{n} practice calls" },
    { zero: "لا مكالمات تدريب", one: "مكالمة تدريب واحدة", two: "مكالمتا تدريب", few: "{n} مكالمات تدريب", other: "{n} مكالمة تدريب" },
    { one: "{n} مشق کی کال", other: "{n} مشق کی کالز" },
  ],
  documents: [
    { one: "{n} document", other: "{n} documents" },
    { zero: "لا مستندات", one: "مستند واحد", two: "مستندان", few: "{n} مستندات", many: "{n} مستندًا", other: "{n} مستند" },
    { one: "{n} دستاویز", other: "{n} دستاویزات" },
  ],
  files: [
    { one: "{n} file", other: "{n} files" },
    { zero: "لا ملفات", one: "ملف واحد", two: "ملفان", few: "{n} ملفات", many: "{n} ملفًا", other: "{n} ملف" },
    { one: "{n} فائل", other: "{n} فائلیں" },
  ],
  saved: [
    { other: "{n} saved" },
    { zero: "لا شيء بعد", one: "واحدة محفوظة", two: "اثنتان محفوظتان", other: "{n} محفوظة" },
    { other: "{n} محفوظ" },
  ],
  rules: [
    { one: "{n} rule", other: "{n} rules" },
    { zero: "لا تعليمات", one: "تعليمة واحدة", two: "تعليمتان", few: "{n} تعليمات", other: "{n} تعليمة" },
    { one: "{n} ہدایت", other: "{n} ہدایات" },
  ],
  facts: [
    { one: "{n} fact", other: "{n} facts" },
    { zero: "لا معلومات", one: "معلومة واحدة", two: "معلومتان", few: "{n} معلومات", other: "{n} معلومة" },
    { one: "{n} بات", other: "{n} باتیں" },
  ],
  agreed: [
    { other: "{n} agreed" },
    { zero: "لا اتفاقات", one: "اتفاق واحد", two: "اتفاقان", few: "{n} اتفاقات", many: "{n} اتفاقًا", other: "{n} اتفاق" },
    { other: "{n} طے" },
  ],
  decisions: [
    { one: "{n} decision", other: "{n} decisions" },
    { zero: "لا قرارات", one: "قرار واحد", two: "قراران", few: "{n} قرارات", many: "{n} قرارًا", other: "{n} قرار" },
    { one: "{n} فیصلہ", other: "{n} فیصلے" },
  ],
  stillOpen: [
    { other: "{n} still open" },
    { one: "واحد ما زال مفتوحًا", two: "اثنان ما زالا مفتوحين", other: "{n} ما زالت مفتوحة" },
    { other: "{n} ابھی باقی" },
  ],
  stories: [
    { one: "{n} story", other: "{n} stories" },
    { one: "قصة واحدة", two: "قصتان", few: "{n} قصص", other: "{n} قصة" },
    { one: "{n} کہانی", other: "{n} کہانیاں" },
  ],
  loose: [
    { one: "{n} call is not in a file yet", other: "{n} calls are not in a file yet" },
    { one: "مكالمة واحدة ليست في ملف بعد", two: "مكالمتان ليستا في ملف بعد", few: "{n} مكالمات ليست في ملف بعد", other: "{n} مكالمة ليست في ملف بعد" },
    { one: "{n} کال ابھی کسی فائل میں نہیں", other: "{n} کالز ابھی کسی فائل میں نہیں" },
  ],
  promised: [
    { one: "Promised once", other: "Promised {n} times" },
    { one: "وعد بها مرة واحدة", two: "وعد بها مرتين", few: "وعد بها {n} مرات", other: "وعد بها {n} مرة" },
    { one: "ایک بار وعدہ کیا", other: "{n} بار وعدہ کیا" },
  ],
  minutes: [
    { other: "{n} min" },
    { one: "دقيقة واحدة", two: "دقيقتان", few: "{n} دقائق", other: "{n} دقيقة" },
    { other: "{n} منٹ" },
  ],
  pages: [
    { one: "{n} page", other: "{n} pages" },
    { one: "صفحة واحدة", two: "صفحتان", few: "{n} صفحات", other: "{n} صفحة" },
    { one: "{n} صفحہ", other: "{n} صفحے" },
  ],
  rows: [
    { one: "{n} row", other: "{n} rows" },
    { one: "صف واحد", two: "صفان", few: "{n} صفوف", many: "{n} صفًا", other: "{n} صف" },
    { one: "{n} قطار", other: "{n} قطاریں" },
  ],
  messages: [
    { one: "{n} message", other: "{n} messages" },
    { one: "رسالة واحدة", two: "رسالتان", few: "{n} رسائل", other: "{n} رسالة" },
    { one: "{n} پیغام", other: "{n} پیغامات" },
  ],
  usedIn: [
    { one: "Madad used it in {n} answer", other: "Madad used it in {n} answers" },
    { one: "استخدمه مدد في رد واحد", two: "استخدمه مدد في ردّين", few: "استخدمه مدد في {n} ردود", many: "استخدمه مدد في {n} ردًا", other: "استخدمه مدد في {n} رد" },
    { one: "مدد نے اسے {n} جواب میں استعمال کیا", other: "مدد نے اسے {n} جوابات میں استعمال کیا" },
  ],
  putCalls: [
    { one: "Add {n} call", other: "Add {n} calls" },
    { one: "أضف مكالمة واحدة", two: "أضف مكالمتين", few: "أضف {n} مكالمات", other: "أضف {n} مكالمة" },
    { one: "{n} کال شامل کریں", other: "{n} کالز شامل کریں" },
  ],
} as const satisfies Record<string, Count>;

export type CountKey = keyof typeof COUNTS;

const AT: Record<PeopleLang, 0 | 1 | 2> = { en: 0, ar: 1, ur: 2 };
const HOLE = /\{(\w+)\}/g;
const FSI = "\u2068";
const PDI = "\u2069";
const plural: Partial<Record<PeopleLang, Intl.PluralRules>> = {};

/** The words of one language. In Arabic and Urdu every filled-in value stands in an isolate of its own, so "5,000 SAR",
 *  "Harbor Foods" or a time never swaps places with the words around it. */
export interface Words {
  lang: PeopleLang;
  rtl: boolean;
  w: (key: WordKey, fill?: Record<string, string | number>) => string;
  n: (key: CountKey, n: number) => string;
  /** "Call · Tue 1 Dec 2026 · minute 14:32": parts that keep their order in every direction; empty ones are left out. */
  dots: (...parts: (string | null | undefined | false)[]) => string;
}

function make(lang: PeopleLang): Words {
  const at = AT[lang];
  const rtl = lang !== "en";
  const own = (value: string | number) => (rtl ? `${FSI}${value}${PDI}` : String(value));
  const filled = (line: string, fill: Record<string, string | number>) => line.replace(HOLE, (_, k: string) => {
    if (!(k in fill)) throw new Error(`people word needs ${k}`);
    return own(fill[k]);
  });
  return {
    lang,
    rtl,
    w: (key, fill = {}) => filled(LINES[key][at], fill),
    n: (key, n) => {
      const forms: Forms = COUNTS[key][at];
      const rule = (plural[lang] ??= new Intl.PluralRules(lang)).select(n);
      return filled(forms[rule] ?? forms.other, { n: n.toLocaleString("en-US") });
    },
    dots: (...parts) => parts.filter((p): p is string => !!p).map(own).join(" · "),
  };
}

const made: Partial<Record<PeopleLang, Words>> = {};
export const wordsOf = (lang: PeopleLang): Words => (made[lang] ??= make(lang));

/** Every line and count, for the tests. */
export const ALL_LINES: Record<string, Line> = LINES;
export const ALL_COUNTS: Record<string, Count> = COUNTS;
