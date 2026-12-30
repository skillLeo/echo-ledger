// The words of People & projects in English, Arabic and Urdu. The texts of the design (design/source: Client-files,
// Client-file, Teach-Madad, First-time) stand here as they are there; the rest was written beside them.
// needs_native_check: every ar and ur text waits for a native speaker's check before release.
// {assistant} is filled in by itself: its name stands in one place for the whole app (tokens/words/call.json).
import { word, type WindowLang } from "../../madad/words";

export type PeopleLang = WindowLang;
type Line = readonly [en: string, ar: string, ur: string];

const LINES = {
  title: ["People & projects", "الأشخاص والمشاريع", "لوگ اور پروجیکٹ"],
  about: [
    "Everyone you talk with, in one place. {assistant} remembers what was said and reminds you in the next call.",
    "كل من تتحدث معهم في مكان واحد. يتذكر {assistant} ما قيل ويذكّرك به في المكالمة القادمة.",
    "جن سے آپ بات کرتے ہیں، سب ایک جگہ۔ {assistant} یاد رکھتا ہے کہ کیا بات ہوئی اور اگلی کال میں یاد دلاتا ہے۔",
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
    "One came from {name}’s number. Put it in {name}’s file, so {assistant} can use it next time.",
    "إحداها من رقم {name}. ضعها في ملف {name} ليستخدمها {assistant} في المرة القادمة.",
    "ایک {name} کے نمبر سے آئی تھی۔ اسے {name} کی فائل میں رکھیں تاکہ {assistant} اگلی بار اسے استعمال کر سکے۔",
  ],
  "loose.name": [
    "{name} is named in one. Put it in {name}’s file, so {assistant} can use it next time.",
    "ورد اسم {name} في إحداها. ضعها في ملف {name} ليستخدمها {assistant} في المرة القادمة.",
    "ایک میں {name} کا نام آیا ہے۔ اسے {name} کی فائل میں رکھیں تاکہ {assistant} اگلی بار اسے استعمال کر سکے۔",
  ],
  "loose.none": [
    "Put a call in a file, so {assistant} can use it next time.",
    "ضع المكالمة في ملف ليستخدمها {assistant} في المرة القادمة.",
    "کال کو کسی فائل میں رکھیں تاکہ {assistant} اگلی بار اسے استعمال کر سکے۔",
  ],
  putInFile: ["Put in {name}’s file", "ضعها في ملف {name}", "{name} کی فائل میں رکھیں"],
  chooseMyself: ["Choose myself", "أختار بنفسي", "خود چنیں"],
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
  whereWhy: ["So {assistant} knows the days off and the clock there.", "ليعرف {assistant} أيام العطلة والوقت هناك.", "تاکہ {assistant} کو وہاں کی چھٹیوں اور وقت کا پتا ہو۔"],
  isIt: ["{place}?", "\u200f{place}؟", "\u200f{place}؟"],
  timeThere: ["{time} there now", "الوقت هناك الآن {time}", "وہاں ابھی {time}"],
  yes: ["Yes", "نعم", "ہاں"],
  no: ["No", "لا", "نہیں"],
  otherPlace: ["Another place", "مكان آخر", "کوئی اور جگہ"],
  change: ["Change", "تغيير", "بدلیں"],
  takeAway: ["Take away", "إزالة", "ہٹائیں"],
  placeGone: ["The place is taken away", "تمت إزالة المكان", "جگہ ہٹا دی گئی"],
  // Whether the person is a man or a woman, for Arabic and Urdu.
  formAsk: ["Is {name} a man or a woman?", "هل {name} رجل أم امرأة؟", "{name}: مرد یا خاتون؟"],
  formOfThem: ["Man or woman?", "رجل أم امرأة؟", "مرد یا خاتون؟"],
  "form.him": ["Man", "رجل", "مرد"],
  "form.her": ["Woman", "امرأة", "خاتون"],
  "form.none": ["Not said", "لم يُحدَّد", "نہیں بتایا"],
  formWhy: ["Arabic and Urdu have different words for each.", "للعربية والأردية كلمات مختلفة لكل منهما.", "عربی اور اردو میں دونوں کے لیے الفاظ الگ ہیں۔"],
  whichCity: ["Which city?", "أي مدينة؟", "کون سا شہر؟"],
  place: ["City or country", "المدينة أو البلد", "شہر یا ملک"],
  placeHint: ["Type the first letters", "اكتب الحروف الأولى", "پہلے حروف لکھیں"],
  placeMissing: ["Choose a place from the list.", "اختر مكانًا من القائمة.", "فہرست سے جگہ چنیں۔"],
  placeNone: ["No place with this name", "لا يوجد مكان بهذا الاسم", "اس نام کی کوئی جگہ نہیں"],

  // One person's page.
  where: ["Where you are", "أين أنت", "آپ کہاں ہیں"],
  aboutOne: [
    "Everything about {name} in one place. {assistant} reads it before the call and remembers it during the call.",
    "كل ما يخص {name} في مكان واحد. يقرؤه {assistant} قبل المكالمة ويتذكره أثناءها.",
    "{name} کی ہر بات ایک جگہ۔ {assistant} کال سے پہلے سب پڑھتا ہے اور کال کے دوران یاد رکھتا ہے۔",
  ],
  teach: ["Teach {assistant}", "علّم {assistant}", "{assistant} کو سکھائیں"],
  openCall: ["Open call window", "افتح نافذة المكالمة", "کال ونڈو کھولیں"],
  order: ["{assistant} reads in this order", "{assistant} يقرأ بهذا الترتيب", "{assistant} اس ترتیب سے پڑھتا ہے"],
  thisCall: ["This call", "هذه المكالمة", "یہ کال"],
  thisCallAbout: ["starts when you talk", "تبدأ عندما تتحدث", "جب آپ بات کریں گے"],
  knows: ["What {assistant} knows", "ما يعرفه {assistant}", "{assistant} کیا جانتا ہے"],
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
  "state.said": ["Said", "قيل", "کہا گیا"],
  "state.unsure": ["Was agreed {day}", "تم الاتفاق في {day}", "{day} کو طے ہوا تھا"],
  "state.cancelled": ["Called off", "أُلغي", "منسوخ ہوا"],
  wasKept: ["Kept", "تم الوفاء به", "پورا ہوا"],
  wasBroken: ["Not kept", "لم يتم الوفاء به", "پورا نہیں ہوا"],
  // What a yes is about when nothing names it.
  aYes: ["A yes", "موافقة", "ایک ہاں"],
  moreOf: ["More: {what}", "المزيد: {what}", "مزید: {what}"],
  before: ["Before: {value}, on {day}", "قبل ذلك: {value} في {day}", "پہلے: {value}، {day} کو"],
  knowsNothing: ["{assistant} knows nothing here yet", "لا يعرف {assistant} شيئًا هنا بعد", "{assistant} ابھی یہاں کچھ نہیں جانتا"],
  knowsNothingAbout: [
    "Add a call or a file. {assistant} finds the prices, dates and promises in it.",
    "أضف مكالمة أو ملفًا. سيجد {assistant} الأسعار والتواريخ والوعود فيها.",
    "کوئی کال یا فائل شامل کریں۔ {assistant} اس میں سے قیمتیں، تاریخیں اور وعدے نکال لے گا۔",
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
  allFiles: ["See all files", "عرض كل الملفات", "تمام فائلیں دیکھیں"],
  addedOn: ["added {day}", "أضيف في {day}", "{day} کو شامل ہوا"],
  drop: ["Drop a file here, or choose one", "ضع ملفًا هنا أو اختر ملفًا", "فائل یہاں چھوڑیں یا چنیں"],
  dropKinds: ["PDF, Word, Excel, pictures, text and voice notes", "PDF وWord وExcel والصور والنصوص والرسائل الصوتية", "PDF، Word، Excel، تصویریں، متن اور وائس نوٹس"],

  dropKindsApp: ["PDF, Word, Excel, pictures and text", "PDF وWord وExcel والصور والنصوص", "PDF، Word، Excel، تصویریں اور متن"],
  heicPhoto: [
    "This photo is in Apple's HEIC format. Save it as JPEG or PNG and add it again.",
    "هذه الصورة بصيغة HEIC من آبل. احفظها بصيغة JPEG أو PNG ثم أضفها مرة أخرى.",
    "یہ تصویر ایپل کے HEIC فارمیٹ میں ہے۔ اسے JPEG یا PNG میں محفوظ کریں اور دوبارہ شامل کریں۔",
  ],
  adding: ["Adding", "تتم الإضافة", "شامل ہو رہا ہے"],

  // Your rules.
  rulePlace: ["Write a rule in your own words", "اكتب تعليمة بكلماتك", "اپنے الفاظ میں ہدایت لکھیں"],
  ruleNote: [
    "{assistant} follows your rules during the call. If {name} asks for something else, you see a check with the rule number.",
    "يلتزم {assistant} بتعليماتك أثناء المكالمة. إذا طلب {name} شيئًا مختلفًا يظهر لك تنبيه مع رقم التعليمة.",
    "{assistant} کال کے دوران آپ کی ہدایات پر چلتا ہے۔ اگر {name} کچھ اور مانگے تو ہدایت کے نمبر کے ساتھ آپ کو بتا دیا جاتا ہے۔",
  ],
  ruleIdeas: ["Rules you may need", "تعليمات قد تحتاجها", "یہ ہدایات کام آ سکتی ہیں"],
  onlyYou: ["Only you see this", "أنت فقط ترى هذا", "یہ صرف آپ دیکھتے ہیں"],
  hidden: ["Private rule", "تعليمة خاصة", "نجی ہدایت"],
  show: ["Show", "إظهار", "دکھائیں"],
  hide: ["Hide", "إخفاء", "چھپائیں"],
  fix: ["Fix", "صحّح", "ٹھیک کریں"],
  fixOf: ["Fix: {what}", "صحّح: {what}", "ٹھیک کریں: {what}"],
  showOf: ["Show rule {n}", "إظهار التعليمة {n}", "ہدایت {n} دکھائیں"],
  hideOf: ["Hide rule {n}", "إخفاء التعليمة {n}", "ہدایت {n} چھپائیں"],
  fixRule: ["Fix rule {n}", "تعديل التعليمة {n}", "ہدایت {n} ٹھیک کریں"],
  remove: ["Delete", "حذف", "حذف کریں"],
  ruleGone: ["Rule deleted", "حُذفت التعليمة", "ہدایت حذف ہو گئی"],

  ruleAsk: ["{assistant} is not sure what this means. Please choose.", "{assistant} غير متأكد من المعنى. اختر من فضلك.", "{assistant} کو اس کا مطلب صاف سمجھ نہیں آیا۔ براہ کرم چنیں۔"],
  ruleMeans: ["What does it say?", "ماذا تقول التعليمة؟", "ہدایت کیا کہتی ہے؟"],
  ruleAbout: ["What is it about?", "عمّ تتحدث؟", "یہ کس بارے میں ہے؟"],
  choose: ["Choose", "اختر", "چنیں"],
  ruleMoney: ["Which money is it? Write its three letters, for example SAR or AED.", "ما العملة؟ اكتب حروفها الثلاثة، مثل SAR أو AED.", "کون سی کرنسی؟ اس کے تین حروف لکھیں، جیسے SAR یا AED۔"],
  ruleSilent: [
    "{assistant} cannot notice when this one is broken, so it stays quiet about it. With a number or a day in it, it can.",
    "لا يستطيع {assistant} أن يلاحظ مخالفة هذه التعليمة، لذلك يبقى صامتًا. إذا كان فيها رقم أو يوم فسيلاحظ.",
    "{assistant} یہ نہیں پہچان سکتا کہ اس ہدایت کے خلاف بات ہوئی، اس لیے خاموش رہتا ہے۔ اس میں کوئی رقم یا دن ہو تو پہچان لے گا۔",
  ],
  "op.at_least": ["Not less than", "ليس أقل من", "اس سے کم نہیں"],
  "op.at_most": ["Not more than", "ليس أكثر من", "اس سے زیادہ نہیں"],
  "op.never": ["Never", "ممنوع تمامًا", "کبھی نہیں"],
  "kind.price": ["Price", "السعر", "قیمت"],
  "kind.payment": ["Payment", "الدفع", "ادائیگی"],
  "kind.date": ["Date", "الموعد", "تاریخ"],
  "kind.scope": ["What is included", "ما يشمله العمل", "کام میں کیا شامل ہے"],
  "kind.quantity": ["Quantity", "الكمية", "تعداد"],
  "kind.person": ["Person", "الشخص", "شخص"],
  "kind.place": ["Place", "المكان", "جگہ"],
  "kind.promise": ["Promise", "الوعد", "وعدہ"],
  "kind.condition": ["Condition", "الشرط", "شرط"],
  "kind.other": ["Something else", "شيء آخر", "کچھ اور"],

  // Why something was not saved. The words stay in the field.
  offlineNotSaved: ["You are offline. This was not saved.", "أنت غير متصل. لم يتم الحفظ.", "انٹرنیٹ نہیں چل رہا۔ یہ محفوظ نہیں ہوا۔"],
  "why.not_allowed": ["You can look at this, but not change it.", "يمكنك رؤية هذا، لكن لا يمكنك تغييره.", "آپ یہ دیکھ سکتے ہیں، بدل نہیں سکتے۔"],
  "why.fact_changed": ["This was changed somewhere else. Look at it again.", "تغيّر هذا في مكان آخر. راجعه مرة أخرى.", "یہ کہیں اور بدل دیا گیا ہے۔ دوبارہ دیکھیں۔"],
  "why.fix_needs_value": ["Write one clear value, for example 4,500.", "اكتب قيمة واحدة واضحة، مثل 4,500.", "ایک صاف قیمت لکھیں، جیسے 4,500۔"],
  "why.fix_needs_day": ["Write one clear day, for example 12 January.", "اكتب يومًا واحدًا واضحًا، مثل 12 يناير.", "ایک صاف دن لکھیں، جیسے 12 جنوری۔"],
  "why.fix_needs_included": ["Write “included” or “not included”.", "اكتب «شامل» أو «غير شامل».", "«شامل ہے» یا «شامل نہیں» لکھیں۔"],
  "why.rule_needs_number": ["Write a number in it, for example 4,500 SAR.", "اكتب فيها رقمًا، مثل 4,500 SAR.", "اس میں رقم لکھیں، جیسے 4,500 SAR۔"],
  "why.rule_one_number": ["Write only one clear number in it.", "اكتب فيها رقمًا واحدًا واضحًا فقط.", "اس میں صرف ایک صاف رقم لکھیں۔"],
  "why.rule_needs_money": ["Which money is it? Write it in, for example 4,500 SAR.", "ما العملة؟ اكتبها، مثل 4,500 SAR.", "کون سی کرنسی؟ وہ بھی لکھیں، جیسے 4,500 SAR۔"],
  "why.rules_full": ["There are 50 rules here already. Delete one first.", "توجد هنا 50 تعليمة بالفعل. احذف واحدة أولًا.", "یہاں پہلے ہی 50 ہدایات ہیں۔ پہلے ایک حذف کریں۔"],
  "why.not_checked": ["{assistant} could not look at it just now. Try again in a minute.", "لم يتمكن {assistant} من فحصها الآن. حاول مرة أخرى بعد دقيقة.", "{assistant} ابھی یہ نہیں دیکھ سکا۔ ایک منٹ بعد دوبارہ کوشش کریں۔"],
  "why.kind_off": ["This kind of warning is turned off for now.", "هذا النوع من التنبيهات متوقف حاليًا.", "اس قسم کی تنبیہ فی الحال بند ہے۔"],
  "why.rate_limited": ["That was a lot in a short time. Try again later.", "محاولات كثيرة في وقت قصير. حاول مرة أخرى لاحقًا.", "تھوڑی دیر میں بہت زیادہ کوششیں ہو گئیں۔ بعد میں دوبارہ کوشش کریں۔"],
  "why.turned_off": ["This is turned off for now.", "هذا متوقف حاليًا.", "یہ فی الحال بند ہے۔"],
  "why.feature_not_in_plan": ["Your plan does not have this.", "خطتك لا تشمل هذا.", "آپ کے پلان میں یہ شامل نہیں۔"],
  "why.budget_exhausted": ["This is paused for now. Try again later.", "هذا متوقف مؤقتًا. حاول مرة أخرى لاحقًا.", "یہ ابھی رکا ہوا ہے۔ بعد میں دوبارہ کوشش کریں۔"],
  "why.price_changed": ["The price changed, so nothing was read. Look at the new one first.", "تغيّر السعر، لذلك لم يُقرأ شيء. راجع السعر الجديد أولًا.", "قیمت بدل گئی ہے، اس لیے کچھ نہیں پڑھا گیا۔ پہلے نئی قیمت دیکھیں۔"],
  "why.busy": ["These calls are being prepared. Try again in a moment.", "يجري تجهيز هذه المكالمات. حاول مرة أخرى بعد لحظة.", "یہ کالز تیار کی جا رہی ہیں۔ تھوڑی دیر میں دوبارہ کوشش کریں۔"],
  "why.being_read": ["This call is being read right now. Answer again when it is done.", "تتم قراءة هذه المكالمة الآن. أجب مرة أخرى عند الانتهاء.", "یہ کال ابھی پڑھی جا رہی ہے۔ مکمل ہونے پر دوبارہ جواب دیں۔"],
  "why.no_such_voice": ["This call was changed meanwhile. Look at it again.", "تغيّرت هذه المكالمة في هذه الأثناء. راجعها مرة أخرى.", "اس دوران یہ کال بدل گئی ہے۔ دوبارہ دیکھیں۔"],
  "why.ai_notes_off": ["AI notes are off for this project. Turn them on to read its calls.", "ملاحظات الذكاء الاصطناعي متوقفة لهذا المشروع. فعّلها لقراءة مكالماته.", "اس پروجیکٹ کے لیے اے آئی نوٹس بند ہیں۔ اس کی کالز پڑھنے کے لیے انہیں آن کریں۔"],
  "why.ai_unavailable": ["Calls cannot be read right now.", "لا يمكن قراءة المكالمات الآن.", "کالز ابھی پڑھی نہیں جا سکتیں۔"],
  "why.ai_budget_reached": ["Your AI credits for this month are used up.", "نفد رصيد الذكاء الاصطناعي لهذا الشهر.", "اس مہینے کے AI کریڈٹس ختم ہو گئے۔"],
  "why.rule_changed": ["This rule was changed somewhere else. Look at it again.", "تغيّرت هذه التعليمة في مكان آخر. راجعها مرة أخرى.", "یہ ہدایت کہیں اور بدل دی گئی ہے۔ دوبارہ دیکھیں۔"],
  "why.rule_gone": ["This rule was deleted somewhere else.", "حُذفت هذه التعليمة في مكان آخر.", "یہ ہدایت کہیں اور حذف کر دی گئی ہے۔"],

  // Today's pages, one press away.
  requestFiles: ["Request files", "اطلب ملفات", "فائلیں منگوائیں"],
  archivedShared: ["Archived and shared", "المؤرشفة والمشتركة", "آرکائیو اور شیئر شدہ"],
  everything: ["Everything in this project", "كل ما في هذا المشروع", "اس پروجیکٹ میں سب کچھ"],

  // Try it before the call.
  try: ["Try it before the call", "جرّبه قبل المكالمة", "کال سے پہلے آزمائیں"],
  tryAbout: ["Tap a sentence {name} could say.", "اضغط على جملة قد يقولها {name}.", "ایسا جملہ دبائیں جو {name} کہہ سکتے ہیں۔"],
  sayThis: ["Say this", "قل هذا", "یہ کہیں"],
  quiet: ["Nothing to fix", "كل شيء سليم", "سب ٹھیک ہے"],
  quietAbout: ["{assistant} stays quiet. {words} needs no check.", "يبقى {assistant} صامتًا. {words} لا تحتاج إلى تنبيه.", "{assistant} خاموش رہتا ہے۔ {words} پر کچھ بتانے کی ضرورت نہیں۔"],
  ruleNumber: ["Your rules · number {n}", "تعليماتك · رقم {n}", "آپ کی ہدایات · نمبر {n}"],
  looking: ["{assistant} is looking", "{assistant} يبحث", "{assistant} دیکھ رہا ہے"],

  // Teach {assistant}.
  teachAbout: ["Teach {assistant} about {name}", "علّم {assistant} عن {name}", "{assistant} کو {name} کے بارے میں سکھائیں"],
  teachOnce: ["Do it once. After that, {assistant} learns more from every call.", "افعلها مرة واحدة. بعدها يتعلم {assistant} أكثر من كل مكالمة.", "یہ ایک بار کریں۔ اس کے بعد {assistant} ہر کال سے مزید سیکھتا ہے۔"],
  backTo: ["Back to {name}", "العودة إلى {name}", "{name} پر واپس"],
  step1: ["Add", "أضف", "شامل کریں"],
  step1About: ["Calls, files, text or your own voice", "مكالمات أو ملفات أو نص أو صوتك", "کالز، فائلیں، متن یا آپ کی آواز"],
  step1AboutFew: ["Calls and files", "مكالمات وملفات", "کالز اور فائلیں"],
  showAll: ["Show all {n}", "عرض الكل: {n}", "سب دکھائیں: {n}"],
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
  // Earlier calls nobody read yet: the price first. The Urdu is that of the web page (web/lang/ur.json).
  "old.title": ["Earlier calls", "المكالمات السابقة", "پہلے کی کالز"],
  "old.about": [
    "{assistant} finds the prices, dates and promises in them, and reminds you in your next call.",
    "يجد {assistant} فيها الأسعار والتواريخ والوعود، ويذكّرك بها في مكالمتك القادمة.",
    "{assistant} ان میں قیمتیں، تاریخیں اور وعدے ڈھونڈتا ہے اور اگلی کال میں آپ کو یاد دلاتا ہے۔",
  ],
  "old.read": ["Read {calls} for {price}", "اقرأ {calls} مقابل {price}", "{price} میں {calls} پڑھیں"],
  "old.credits": ["Paid from your AI credits: {left} left this month.", "تُدفع من رصيد الذكاء الاصطناعي: بقي {left} هذا الشهر.", "اس کی قیمت آپ کے AI کریڈٹس سے کٹے گی: اس مہینے {left} باقی ہیں۔"],
  "old.newest": ["The newest ones first. The others can follow later.", "الأحدث أولًا. ويمكن قراءة الباقي لاحقًا.", "سب سے نئی کالز پہلے۔ باقی بعد میں پڑھی جا سکتی ہیں۔"],
  "old.tooLittle": [
    "You have {left} of AI credits left this month. That is not enough for the newest call.",
    "بقي لديك {left} من رصيد الذكاء الاصطناعي هذا الشهر. هذا لا يكفي لأحدث مكالمة.",
    "اس مہینے آپ کے {left} کے AI کریڈٹس باقی ہیں۔ یہ سب سے نئی کال کے لیے کافی نہیں۔",
  ],
  "old.dearer": ["The price changed, so nothing was read. This is the new one.", "تغيّر السعر، لذلك لم يُقرأ شيء. هذا هو السعر الجديد.", "قیمت بدل گئی ہے، اس لیے کچھ نہیں پڑھا گیا۔ یہ نئی قیمت ہے۔"],
  "old.stopped": ["Stopped. What was read stays.", "توقفت القراءة. ما قُرئ يبقى.", "روک دیا گیا۔ جو پڑھا جا چکا ہے وہ رہے گا۔"],
  "old.going": ["Reading earlier calls", "تتم قراءة المكالمات السابقة", "پہلے کی کالز پڑھ رہا ہے"],
  "old.far": ["{done} read, {waiting} waiting", "قُرئت: {done}، في الانتظار: {waiting}", "{done} پڑھی گئیں، {waiting} انتظار میں"],
  "old.leave": ["You can leave this page. If you stop, what is read stays.", "يمكنك مغادرة هذه الصفحة. إذا أوقفت القراءة، يبقى ما قُرئ.", "آپ یہ صفحہ چھوڑ سکتے ہیں۔ اگر آپ روک دیں تو جو پڑھا جا چکا ہے وہ رہے گا۔"],
  "old.waits.credits": ["Your AI credits for this month are used up. These go on when there are new ones.", "نفد رصيد الذكاء الاصطناعي لهذا الشهر. تستمر القراءة عند توفر رصيد جديد.", "اس مہینے کے AI کریڈٹس ختم ہو گئے۔ نئے کریڈٹس ملنے پر یہ جاری رہیں گی۔"],
  "old.waits.ai": ["Calls cannot be read right now. These wait and are tried again.", "لا يمكن قراءة المكالمات الآن. ستنتظر وتُعاد المحاولة.", "کالز ابھی پڑھی نہیں جا سکتیں۔ یہ انتظار میں رہیں گی اور دوبارہ کوشش کی جائے گی۔"],
  "old.stop": ["Stop", "إيقاف", "روکیں"],
  which: ["Which one is you?", "أي صوت هو صوتك؟", "ان میں سے آپ کون ہیں؟"],
  whichAbout: ["Until you say so, nothing in this call counts as agreed.", "حتى تجيب، لا يُعد أي شيء في هذه المكالمة متفقًا عليه.", "جب تک آپ نہ بتائیں، اس کال کی کوئی بات طے شدہ نہیں مانی جائے گی۔"],
  whichMe: ["This is me", "هذا أنا", "یہ میں ہوں"],
  whichMePaid: ["This is me · read again for {price}", "هذا أنا · اقرأها مرة أخرى مقابل {price}", "یہ میں ہوں · {price} میں دوبارہ پڑھیں"],
  whichAgain: ["If you choose a voice, it is read once more.", "إذا اخترت صوتًا، فستُقرأ مرة أخرى.", "اگر آپ کوئی آواز چنیں تو یہ ایک بار پھر پڑھی جائے گی۔"],
  whichNot: ["Not sure", "لست متأكدًا", "یقین نہیں"],
  step2: ["Check", "راجع", "چیک کریں"],
  step2About: ["{assistant} found these. Are they right?", "وجد {assistant} هذه المعلومات. هل هي صحيحة؟", "{assistant} کو یہ ملا ہے۔ کیا یہ درست ہے؟"],
  twoPrices: ["Two prices. Which one is right?", "سعران. أيهما الصحيح؟", "دو قیمتیں۔ کون سی درست ہے؟"],
  twoDates: ["Two dates. Which one is right?", "تاريخان. أيهما الصحيح؟", "دو تاریخیں۔ کون سی درست ہے؟"],
  twoAnswers: ["Two answers. Which one is right?", "إجابتان. أيهما الصحيحة؟", "دو جواب۔ کون سا درست ہے؟"],
  right: ["Right", "صحيح", "درست"],
  rightOf: ["Right: {what}", "صحيح: {what}", "درست: {what}"],
  notImportant: ["Not important", "غير مهم", "ضروری نہیں"],
  notImportantOf: ["Not important: {what}", "غير مهم: {what}", "ضروری نہیں: {what}"],
  fixValue: ["What is right?", "ما الصحيح؟", "درست کیا ہے؟"],
  saved: ["Saved", "تم الحفظ", "محفوظ ہو گیا"],
  allChecked: ["All checked", "تمت مراجعة كل شيء", "سب چیک ہو گیا"],
  allCheckedAbout: ["New facts show here after the next call.", "تظهر المعلومات الجديدة هنا بعد المكالمة القادمة.", "نئی باتیں اگلی کال کے بعد یہاں آئیں گی۔"],
  nothingFound: ["Add something first. Then {assistant} shows here what it found.", "أضف شيئًا أولًا، ثم يعرض {assistant} هنا ما وجده.", "پہلے کچھ شامل کریں۔ پھر {assistant} یہاں دکھائے گا کہ اسے کیا ملا۔"],
  step3: ["Try", "جرّب", "آزمائیں"],
  step3About: ["See what you will get in the call", "شاهد ما ستحصل عليه في المكالمة", "دیکھیں کہ کال میں آپ کو کیا ملے گا"],
  couldSay: ["What could {name} say?", "ماذا قد يقول {name}؟", "{name} کیا کہہ سکتے ہیں؟"],
  goodAnswer: ["Good answer", "إجابة جيدة", "اچھا جواب"],
  correctIt: ["Correct it", "صحّحه", "اسے ٹھیک کریں"],
  whatIsRight: ["What is right?", "ما الصحيح؟", "درست کیا ہے؟"],
  correctAbout: ["{assistant} reads it. What it finds then waits under “Check”.", "يقرؤه {assistant}. وما يجده ينتظرك بعدها تحت «راجع».", "{assistant} اسے پڑھے گا۔ جو ملے گا وہ ”چیک کریں“ کے نیچے ہوگا۔"],
  thanks: ["Thank you.", "شكرًا.", "شکریہ۔"],
  thanksReads: ["Thank you. {assistant} reads it now.", "شكرًا. {assistant} يقرؤه الآن.", "شکریہ۔ {assistant} اسے ابھی پڑھ رہا ہے۔"],
  "gist.quiet": ["{assistant} stays quiet", "يبقى {assistant} صامتًا", "{assistant} خاموش رہتا ہے"],
  "gist.rule": ["Against your rule", "يخالف تعليماتك", "آپ کی ہدایت کے خلاف"],
  "gist.changed": ["Careful: it changed", "انتبه: تغيّر", "دھیان دیں: بدل گیا"],
  "gist.note": ["A reminder", "تذكير", "ایک یاد دہانی"],
  madadReady: ["{assistant} is ready for {name}", "{assistant} جاهز لـ{name}", "{name} کے لیے {assistant} تیار ہے"],
  madadReading: ["{assistant} is reading", "{assistant} يقرأ الآن", "{assistant} پڑھ رہا ہے"],

  // The first time.
  firstAbout: ["Everything about one person or project, in one place.", "كل ما يخص شخصًا أو مشروعًا في مكان واحد.", "ایک شخص یا پروجیکٹ کی ہر بات ایک جگہ۔"],
  firstKinds: ["For example: {kinds}", "مثال: {kinds}", "مثال: {kinds}"],
  firstExample: ["Example", "مثال", "مثال"],
  firstAgreed: ["You agreed {value}", "اتفقتما على {value}", "{value} طے ہوئے تھے"],
  first1: ["Put calls, voice notes and files inside.", "ضع فيه المكالمات والرسائل الصوتية والملفات.", "کالز، وائس نوٹس اور فائلیں اس میں رکھیں۔"],
  first2: ["{assistant} reads them before your call.", "يقرؤها {assistant} قبل مكالمتك.", "{assistant} کال سے پہلے سب پڑھ لیتا ہے۔"],
  first3: ["In the call, {assistant} reminds you, with proof.", "أثناء المكالمة يذكّرك {assistant}، ومعه الدليل.", "کال میں {assistant} ثبوت کے ساتھ یاد دلاتا ہے۔"],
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
  voiceNotes: [
    { one: "{n} voice note", other: "{n} voice notes" },
    { one: "رسالة صوتية واحدة", two: "رسالتان صوتيتان", few: "{n} رسائل صوتية", other: "{n} رسالة صوتية" },
    { one: "{n} وائس نوٹ", other: "{n} وائس نوٹس" },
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
  oldCalls: [
    { one: "{n} earlier call is not read yet", other: "{n} earlier calls are not read yet" },
    { one: "مكالمة سابقة واحدة لم تُقرأ بعد", two: "مكالمتان سابقتان لم تُقرآ بعد", few: "{n} مكالمات سابقة لم تُقرأ بعد", other: "{n} مكالمة سابقة لم تُقرأ بعد" },
    { one: "پہلے کی {n} کال پڑھنی باقی ہے", other: "پہلے کی {n} کالز پڑھنی باقی ہیں" },
  ],
  oldRead: [
    { one: "{n} earlier call is read", other: "{n} earlier calls are read" },
    { one: "قُرئت مكالمة سابقة واحدة", two: "قُرئت مكالمتان سابقتان", few: "قُرئت {n} مكالمات سابقة", other: "قُرئت {n} مكالمة سابقة" },
    { one: "پہلے کی {n} کال پڑھ لی ہے", other: "پہلے کی {n} کالز پڑھ لی ہیں" },
  ],
  "oldFailed.refused": [
    { one: "{n} call could not be read: its words were not accepted.", other: "{n} calls could not be read: their words were not accepted." },
    { one: "تعذّرت قراءة مكالمة واحدة: لم تُقبل كلماتها.", two: "تعذّرت قراءة مكالمتين: لم تُقبل كلماتهما.", few: "تعذّرت قراءة {n} مكالمات: لم تُقبل كلماتها.", other: "تعذّرت قراءة {n} مكالمة: لم تُقبل كلماتها." },
    { one: "{n} کال پڑھی نہیں جا سکی: اس کے الفاظ قبول نہیں ہوئے۔", other: "{n} کالز پڑھی نہیں جا سکیں: ان کے الفاظ قبول نہیں ہوئے۔" },
  ],
  "oldFailed.try_again": [
    { one: "{n} call could not be read. You can try it again.", other: "{n} calls could not be read. You can try them again." },
    { one: "تعذّرت قراءة مكالمة واحدة. يمكنك المحاولة مرة أخرى.", two: "تعذّرت قراءة مكالمتين. يمكنك المحاولة مرة أخرى.", few: "تعذّرت قراءة {n} مكالمات. يمكنك المحاولة مرة أخرى.", other: "تعذّرت قراءة {n} مكالمة. يمكنك المحاولة مرة أخرى." },
    { one: "{n} کال پڑھی نہیں جا سکی۔ آپ دوبارہ کوشش کر سکتے ہیں۔", other: "{n} کالز پڑھی نہیں جا سکیں۔ آپ دوبارہ کوشش کر سکتے ہیں۔" },
  ],
  oldLeftOut: [
    { one: "{n} uploaded recording is left out, because its day is not known.", other: "{n} uploaded recordings are left out, because their day is not known." },
    { one: "لا يشمل ذلك تسجيلًا واحدًا مرفوعًا، لأن يومه غير معروف.", two: "لا يشمل ذلك تسجيلين مرفوعين، لأن يومهما غير معروف.", few: "لا يشمل ذلك {n} تسجيلات مرفوعة، لأن أيامها غير معروفة.", many: "لا يشمل ذلك {n} تسجيلًا مرفوعًا، لأن أيامها غير معروفة.", other: "لا يشمل ذلك {n} تسجيل مرفوع، لأن أيامها غير معروفة." },
    { one: "{n} اپ لوڈ کی گئی ریکارڈنگ شامل نہیں، کیونکہ اس کا دن معلوم نہیں۔", other: "{n} اپ لوڈ کی گئی ریکارڈنگز شامل نہیں، کیونکہ ان کا دن معلوم نہیں۔" },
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
    { one: "{assistant} used it in {n} answer", other: "{assistant} used it in {n} answers" },
    { one: "استخدمه {assistant} في رد واحد", two: "استخدمه {assistant} في ردّين", few: "استخدمه {assistant} في {n} ردود", many: "استخدمه {assistant} في {n} ردًا", other: "استخدمه {assistant} في {n} رد" },
    { one: "{assistant} نے اسے {n} جواب میں استعمال کیا", other: "{assistant} نے اسے {n} جوابات میں استعمال کیا" },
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
  const assistant = word("brand.assistant", lang);
  const filled = (line: string, fill: Record<string, string | number>) => line.replace(HOLE, (_, k: string) => {
    if (k === "assistant") return own(assistant);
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
