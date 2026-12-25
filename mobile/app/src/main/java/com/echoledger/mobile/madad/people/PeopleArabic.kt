package com.echoledger.mobile.madad.people

import com.echoledger.mobile.R

/**
 * The Arabic lines of People & projects, one for each English one in strings_madad_people.xml. They stand here because the
 * rest of the app has no Arabic: a values-ar folder with one file in it would tell the release check that every other line
 * of the app is missing. needs_native_check: every line waits for a native speaker.
 */
internal object PeopleArabic {
    val LINES: Map<Int, String> = mapOf(
        R.string.md_pe_about to "كل من تتحدث معهم في مكان واحد. يتذكر Madad ما قيل ويذكّرك به في المكالمة القادمة.",
        R.string.md_pe_search to "ابحث عن اسم أو سعر أو كلمة",
        R.string.md_pe_all to "الكل %1\$s",
        R.string.md_pe_add to "أضف شخصًا أو مشروعًا",
        R.string.md_pe_none_found to "لا توجد نتائج",
        R.string.md_pe_none_found_about to "جرّب اسمًا أو سعرًا أو كلمة أخرى.",
        R.string.md_pe_nobody to "لا أحد هنا بعد",
        R.string.md_pe_nobody_about to "أضف شخصًا أو مشروعًا وضع فيه المكالمات والملفات. يقرؤها Madad قبل مكالمتك القادمة.",
        R.string.md_pe_rest to "المشاريع والمجلدات والأرشيف",
        R.string.md_pe_label_client to "عميل",
        R.string.md_pe_label_supplier to "مورّد",
        R.string.md_pe_label_developer to "مطوّر",
        R.string.md_pe_label_team to "فريق",
        R.string.md_pe_label_project to "مشروع",
        R.string.md_pe_label_interview to "مقابلة",
        R.string.md_pe_labels_client to "العملاء %1\$s",
        R.string.md_pe_labels_supplier to "المورّدون %1\$s",
        R.string.md_pe_labels_developer to "المطوّرون %1\$s",
        R.string.md_pe_labels_team to "الفرق %1\$s",
        R.string.md_pe_labels_project to "المشاريع %1\$s",
        R.string.md_pe_labels_interview to "المقابلات %1\$s",
        R.string.md_pe_inside to "في %1\$s",
        R.string.md_pe_next to "المكالمة القادمة %1\$s",
        R.string.md_pe_last to "آخر مكالمة %1\$s",
        R.string.md_pe_no_call to "لا مكالمات بعد",
        R.string.md_pe_today to "اليوم",
        R.string.md_pe_yesterday to "أمس",
        R.string.md_pe_today_at to "اليوم، %1\$s",
        R.string.md_pe_tomorrow_at to "غدًا، %1\$s",
        R.string.md_pe_last_agreed to "آخر اتفاق",
        R.string.md_pe_to_settle to "لم يُحسم",
        R.string.md_pe_waits to "ينتظر موافقتك",
        R.string.md_pe_nothing_open to "لا شيء مفتوح",
        R.string.md_pe_failed to "تعذّر فتح هذه الصفحة",
        R.string.md_pe_failed_about to "لم يُفقد شيء. حاول مرة أخرى بعد لحظات.",
        R.string.md_pe_offline to "أنت غير متصل بالإنترنت",
        R.string.md_pe_offline_about to "ما قيل وما اتُّفق عليه لا يُحفظ على هذا الهاتف. يُفتح عندما يعود الاتصال.",
        R.string.md_pe_gone to "لم يعد هذا موجودًا",
        R.string.md_pe_gone_about to "تم حذفه أو أرشفته.",
        R.string.md_pe_names_only to "أنت غير متصل. الأسماء فقط موجودة هنا.",
        R.string.md_pe_names_only_failed to "أمكن عرض الأسماء فقط.",
        R.string.md_pe_stale to "قد لا يكون هذا الأحدث.",
        R.string.md_pe_again to "حاول مرة أخرى",
        R.string.md_pe_more to "المكالمات والملفات والمزيد",
        R.string.md_pe_read to "قُرئ %1\$s من %2\$s حتى الآن. قد يظهر المزيد.",
        R.string.md_pe_counts to "ما يسري الآن",
        R.string.md_pe_promises to "الوعود",
        R.string.md_pe_asked to "عُرض ولم يُجب عنه بعد",
        R.string.md_pe_also to "معلومات أخرى",
        R.string.md_pe_knows_nothing to "لا يعرف Madad شيئًا هنا بعد",
        R.string.md_pe_knows_nothing_about to "ضع هنا مكالمة أو ملفًا. سيجد Madad الأسعار والتواريخ والوعود فيه.",
        R.string.md_pe_agreed to "وافق الطرفان",
        R.string.md_pe_changed to "تغيّر",
        R.string.md_pe_unsure to "اتُّفق عليه في %1\$s",
        R.string.md_pe_unsure_about to "توجد مكالمة أحدث لم تُقرأ بعد، أو موافقة على قيمة أخرى تنتظر.",
        R.string.md_pe_cancelled to "أُلغي",
        R.string.md_pe_document to "من مستند",
        R.string.md_pe_said_them to "قاله %1\$s",
        R.string.md_pe_said_me to "أنت قلته",
        R.string.md_pe_noted to "أنت كتبته",
        R.string.md_pe_still_open to "ما زال مفتوحًا",
        R.string.md_pe_before to "قبل ذلك: %1\$s في %2\$s",
        R.string.md_pe_yes_them to "وافق %1\$s. هل هذا صحيح؟",
        R.string.md_pe_yes_me to "أنت وافقت. هل هذا صحيح؟",
        R.string.md_pe_promised_them to "وعد %1\$s",
        R.string.md_pe_promised_me to "أنت وعدت",
        R.string.md_pe_offered_them to "عرض %1\$s",
        R.string.md_pe_offered_me to "أنت عرضت",
        R.string.md_pe_by_day to "حتى %1\$s",
        R.string.md_pe_late to "متأخر",
        R.string.md_pe_kept to "تم الوفاء به",
        R.string.md_pe_broken to "لم يُوفَ به",
        R.string.md_pe_tax_plus to "%1\$s غير شامل الضريبة",
        R.string.md_pe_tax_included to "%1\$s شامل الضريبة",
        R.string.md_pe_them to "الطرف الآخر",
        R.string.md_pe_you to "أنت",
        R.string.md_pe_proof to "اعرض الدليل",
        R.string.md_pe_hear to "استمع",
        R.string.md_pe_hear_of to "استمع: %1\$s",
        R.string.md_pe_not_here to "هذه المكالمة ليست في مكتبة هذا الهاتف بعد.",
        R.string.md_pe_no_sound to "لم يعد صوت هذه المكالمة موجودًا. الكلمات باقية.",
        R.string.md_pe_right to "صحيح",
        R.string.md_pe_fix to "تعديل",
        R.string.md_pe_not_important to "غير مهم",
        R.string.md_pe_sure to "لن يستخدم Madad هذا بعد الآن ولن يذكّرك به.",
        R.string.md_pe_fix_value to "ما الصحيح؟",
        R.string.md_pe_save to "حفظ",
        R.string.md_pe_cancel to "إلغاء",
        R.string.md_pe_saved to "تم الحفظ",
        R.string.md_pe_not_saved to "لم يتم الحفظ. حاول مرة أخرى.",
        R.string.md_pe_read_only to "يمكنك القراءة فقط في مساحة العمل هذه.",
        R.string.md_pe_meanwhile to "تغيّر هذا في هذه الأثناء. هذا هو الأحدث.",
        R.string.md_pe_needs_value to "اكتب قيمة واحدة واضحة، مثل 4,500.",
        R.string.md_pe_needs_included to "اكتب «مشمول» أو «غير مشمول».",
        R.string.md_pe_needs_day to "اكتب يومًا واضحًا، مثل 15 يناير."
    )

    /** By the form a number asks for in Arabic (zero, one, two, few, many, other). */
    val NUMBERS: Map<Int, Map<String, String>> = mapOf(
        R.plurals.md_pe_calls to mapOf(
            "zero" to "لا مكالمات",
            "one" to "مكالمة واحدة",
            "two" to "مكالمتان",
            "few" to "%1\$s مكالمات",
            "other" to "%1\$s مكالمة"
        ),
        R.plurals.md_pe_notes to mapOf(
            "zero" to "لا رسائل صوتية",
            "one" to "رسالة صوتية واحدة",
            "two" to "رسالتان صوتيتان",
            "few" to "%1\$s رسائل صوتية",
            "other" to "%1\$s رسالة صوتية"
        ),
        R.plurals.md_pe_pages to mapOf(
            "zero" to "لا صفحات",
            "one" to "صفحة واحدة",
            "two" to "صفحتان",
            "few" to "%1\$s صفحات",
            "other" to "%1\$s صفحة"
        ),
        R.plurals.md_pe_documents to mapOf(
            "zero" to "لا مستندات",
            "one" to "مستند واحد",
            "two" to "مستندان",
            "few" to "%1\$s مستندات",
            "many" to "%1\$s مستندًا",
            "other" to "%1\$s مستند"
        ),
        R.plurals.md_pe_n_agreed to mapOf(
            "zero" to "لا اتفاقات",
            "one" to "اتفاق واحد",
            "two" to "اتفاقان",
            "few" to "%1\$s اتفاقات",
            "many" to "%1\$s اتفاقًا",
            "other" to "%1\$s اتفاق"
        ),
        R.plurals.md_pe_n_open to mapOf(
            "one" to "واحد ما زال مفتوحًا",
            "two" to "اثنان ما زالا مفتوحين",
            "other" to "%1\$s ما زالت مفتوحة"
        ),
        R.plurals.md_pe_loose to mapOf(
            "one" to "مكالمة واحدة ليست في أي ملف بعد",
            "two" to "مكالمتان ليستا في أي ملف بعد",
            "few" to "%1\$s مكالمات ليست في أي ملف بعد",
            "other" to "%1\$s مكالمة ليست في أي ملف بعد"
        ),
        R.plurals.md_pe_times to mapOf(
            "one" to "وُعد به مرة واحدة",
            "two" to "وُعد به مرتين",
            "few" to "وُعد به %1\$s مرات",
            "other" to "وُعد به %1\$s مرة"
        )
    )
}
