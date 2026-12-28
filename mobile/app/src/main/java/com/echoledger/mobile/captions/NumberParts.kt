package com.echoledger.mobile.captions

/**
 * An Arabic number that an engine wrote in parts, as it is spoken: "5 و70,000" (five and seventy thousand) is 75,000 and
 * "2,000 و800" is 2,800. Only what a caption shows is joined; what the engine wrote stays in the record.
 *
 * Nobody listens again, so the rule is careful: the whole row of parts has to make one number, and nothing around it may
 * say that there are two of them ("between 5 and 70", "clauses 5 and 70"), a time, a date or a list. Else the line stays
 * as it was heard, which is never wrong. The desktop has the same rule (`madad_core::number_parts`), and both pass the
 * same table (`services/madad-core/data/number_parts.json`), whose words are here.
 */
object NumberParts {
    /** The words that say what a number beside them is, as the shared table has them. */
    internal val WORDS: Map<String, List<String>> = mapOf(
        "near" to listOf("بين", "مابين", "هما", "ساعة", "اثنين", "اثنتين", "كلتا"),
        "owns_its_number" to listOf("مادة", "فقرة", "فاتورة", "طلب", "عقد", "جدول", "ملحق", "نقطة", "حلقة", "فصل", "درس"),
        "priced" to "شقة غرفة فيلا محل مكتب قاعة طاولة موقف باقة رحلة قطعة نسخة وحدة دفعة قسط يوم شهر سنة عام".split(" "),
        "money" to "ريال ريالات درهم دراهم دينار دنانير دولار دولارات جنيه ليرة روبية يورو".split(" "),
        "two_of" to listOf("سعر", "مبلغ", "قيمة", "راتب", "خصم", "نسبة", "كمية", "عرض", "عدد", "حساب"),
        "several" to (
            "بنود مواد فقرات صفحات أرقام فواتير غرف شقق طلبات أقسام مراحل طوابق أدوار أبواب باقات أيام سنوات أعوام أشهر شهور " +
                "فروع عقود نقاط أسعار مبالغ قيم دفعات أقساط خيارات رواتب خصومات نسب كميات أعمار أعمارهم أعداد حسابات عروض"
            ).split(" "),
        "in_order" to listOf("التوالي", "الترتيب", "كلاهما", "كليهما", "الاثنان", "الرقمين", "الرقمان"),
        "months" to (
            "يناير فبراير مارس أبريل إبريل مايو يونيو يوليو أغسطس سبتمبر أكتوبر نوفمبر ديسمبر محرم صفر ربيع جمادى رجب شعبان " +
                "رمضان شوال كانون شباط آذار نيسان أيار حزيران تموز آب أيلول تشرين"
            ).split(" "),
        "scales" to listOf("ألف", "آلاف", "مليون", "ملايين", "مليار"),
        "half_of" to listOf("ساعة", "دقيقة", "يوم", "شهر", "سنة", "أسبوع", "كيلو", "متر")
    )

    /** `own_number` of `number_words.json`: a number behind such a word belongs to it. */
    internal val OWN_NUMBER: List<String> = (
        "رقم غرفة شقة طابق دور باقة خيار طاولة موقف بوابة باب مبنى بناية برج فيلا صفحة بند مرحلة قسم مخرج نسخة فئة نموذج موديل " +
            "قاعة بلوك شارع رحلة فرع مستوى مكتب محل خط لوحة يوم تاريخ شهر سنة عام قطعة وحدة دفعة قسط"
        ).split(" ")

    /** How many words before a number may say that there are two of them. */
    private const val NEAR = 3

    private fun words(name: String): Set<String> = WORDS.getValue(name).map(::plain).toSet()

    private val near by lazy { words("near") }
    private val owns by lazy { words("owns_its_number") + OWN_NUMBER.map(::plain) }
    private val priced by lazy { words("priced") }
    private val money by lazy { words("money") }

    /** What there can be two of, each with a number. */
    private val twice by lazy { owns + words("two_of") }
    private val several by lazy { words("several") }
    private val inOrder by lazy { words("in_order") }
    private val months by lazy { words("months") }
    private val scales by lazy { words("scales") }
    private val halfOf by lazy { words("half_of") }

    /**
     * [line] with its numbers in one piece, as a caption shows it; [line] itself when nothing is joined. [closed]: nothing
     * more comes behind it. Of a line that goes on, a number at its end stays in parts: "5 و70" may still become "5 و70,000".
     */
    fun joined(line: String, closed: Boolean): String {
        // Most lines have none.
        if (" و" !in line && ". 000" !in line) return line
        val words = line.split(' ').toMutableList()
        var changed = wholeThousands(words, closed)
        // Up to here a word behind says "one after the other": looked for once, and only in a line with a number in parts.
        val inOrderTo by lazy { words.indexOfLast { isIn(bare(it), inOrder) } }
        val out = ArrayList<String>(words.size)
        var at = 0
        while (at < words.size) {
            val run = runOf(words, at)
            val number = if (run.size > 1 && inOrderTo < at + run.size) oneNumber(words, at, run, closed) else null
            val took = maxOf(run.size, 1)
            if (number != null) {
                out += number
                changed = true
            } else {
                out += words.subList(at, at + took)
            }
            at += took
        }
        return if (changed) out.joinToString(" ") else line
    }

    /** "48. 000" is one number that was cut by a full stop: 48,000. */
    private fun wholeThousands(words: MutableList<String>, closed: Boolean): Boolean {
        var changed = false
        var at = 0
        while (at + 1 < words.size) {
            val rest = words[at + 1].takeIf { it.startsWith("000") }?.drop(3)?.takeIf { rest -> rest.none(Char::isDigit) && !percent(rest) }
            val first = words[at].takeIf { it.endsWith('.') }?.dropLast(1)?.let(::partOf)
                ?.takeIf { !it.thousand && it.behind.isEmpty() && it.opens() }
            if (rest != null && first != null && (closed || at + 2 < words.size)) {
                words[at] = words[at].dropLast(1) + ",000" + rest
                words.removeAt(at + 1)
                changed = true
            }
            at++
        }
        return changed
    }

    /** One word with a number in it: "بـ5", "و70,000". [value] is 1 to 999. */
    private class Part(val before: String, val value: Int, val thousand: Boolean, val behind: String) {
        /** It may begin a number: only letters (بـ, و) or a bracket stand before it. */
        fun opens(): Boolean = before.all { it in '\u0621'..'\u064a' || it in "(«“\"'[" }
    }

    private fun ascii(c: Char) = c in '0'..'9'

    private fun percent(text: String) = '%' in text || '٪' in text

    private fun partOf(word: String): Part? {
        val from = word.indexOfFirst(::ascii)
        if (from < 0) return null
        var to = from
        while (to < word.length && (ascii(word[to]) || (word[to] == ',' && to + 1 < word.length && ascii(word[to + 1])))) to++
        val number = word.substring(from, to)
        val before = word.substring(0, from)
        val behind = word.substring(to)
        val thousand = number.endsWith(",000")
        val small = number.removeSuffix(",000")
        val plain = small.length in 1..3 && small[0] != '0' && small.all(::ascii)
        if (!plain || percent(behind) || before.any(Char::isDigit) || behind.any(Char::isDigit)) return null
        return Part(before, small.toInt(), thousand, behind)
    }

    /** The parts in a row from word [from] on, each behind the first with its "and". Empty: no number there. */
    private fun runOf(words: List<String>, from: Int): List<Part> {
        val run = ArrayList<Part>()
        for (at in from until words.size) {
            val last = run.lastOrNull()
            val next = when {
                last == null -> partOf(words[at])?.takeIf { it.opens() }
                last.behind.isEmpty() -> partOf(words[at])?.takeIf { it.before == "و" } ?: half(words[at], last)
                else -> null
            } ?: break
            run += next
        }
        return run
    }

    /** "14,000 ونص": and a half (thousand). */
    private fun half(word: String, last: Part): Part? {
        if (!last.thousand || !word.startsWith(AND_A_HALF)) return null
        val behind = word.removePrefix(AND_A_HALF)
        return if (behind.any(Char::isLetterOrDigit)) null else Part(AND_A_HALF, 500, false, behind)
    }

    /** The word that stands for the parts [run] at [at]; null when they stay. */
    private fun oneNumber(words: List<String>, at: Int, run: List<Part>, closed: Boolean): String? {
        val behind = words.subList(at + run.size, words.size)
        if ((!closed && behind.isEmpty()) || twoBehind(run, behind)) return null
        if (twoBefore(words.subList(0, at), isPrice(run, behind))) return null
        val sum = sumOf(run) ?: return null
        val number = if (sum >= 1_000) "${sum / 1_000},${(sum % 1_000).toString().padStart(3, '0')}" else sum.toString()
        return run.first().before + number + run.last().behind
    }

    /**
     * The one number that all parts make together, in the order in which Arabic says it: the thousands (hundreds, ones,
     * tens), then the rest the same way.
     */
    private fun sumOf(run: List<Part>): Int? {
        val thousands = run.indexOfFirst { it.thousand } + 1
        val big = run.subList(0, thousands)
        val small = run.subList(thousands, run.size)
        if (small.any { it.thousand }) return null
        val rest = when {
            small.isEmpty() -> 0

            // "2,000 and 5" stays: too short to be sure.
            small.size == 1 && thousands > 0 -> small[0].value.takeIf { it >= 10 } ?: return null

            else -> belowThousand(small) ?: return null
        }
        val high = when (big.size) {
            0 -> 0
            1 -> big[0].value
            else -> belowThousand(big) ?: return null
        }
        return high * 1_000 + rest
    }

    /** "300 و5 و70", "300 و75", "5 و70": 375, 375, 75. */
    private fun belowThousand(parts: List<Part>): Int? {
        fun ones(n: Int) = n in 1..9
        fun tens(n: Int) = n in 20..90 && n % 10 == 0
        fun hundreds(n: Int) = n >= 100 && n % 100 == 0
        val n = parts.map { it.value }
        val one = when (n.size) {
            2 -> (ones(n[0]) && tens(n[1])) || (hundreds(n[0]) && n[1] < 100)
            3 -> hundreds(n[0]) && ones(n[1]) && tens(n[2])
            else -> false
        }
        return if (one) n.sum() else null
    }

    /** A word without its marks and signs, its letters in one form. */
    private fun plain(word: String): String = buildString {
        for (c in word) {
            if (!c.isLetter() || c == '\u0640') continue
            append(
                when (c) {
                    'أ', 'إ', 'آ', 'ٱ' -> 'ا'
                    'ة' -> 'ه'
                    'ى' -> 'ي'
                    else -> c
                }
            )
        }
    }

    private val FRONTS = listOf(listOf("و", "ف"), listOf("ب", "ك", "ل"), listOf("ال", "ل"))

    /** The word, and what is left of it without "and", "with", "to" and "the" in front. */
    private fun bare(word: String): List<String> {
        val forms = mutableListOf(plain(word))
        for (fronts in FRONTS) {
            for (form in forms.toList()) {
                for (front in fronts) if (form.startsWith(front) && form.length > front.length + 1) forms += form.removePrefix(front)
            }
        }
        return forms
    }

    private fun isIn(forms: List<String>, list: Set<String>) = forms.any { it in list }

    /** Two of a thing that has a number: بندين, المادتان, رقمي (the two clauses, articles, numbers …). */
    private fun twoOf(forms: List<String>, list: Set<String>): Boolean = forms.any { form ->
        TWO.any { end ->
            val one = form.removeSuffix(end)
            form.endsWith(end) && (one in list || (one.endsWith('ت') && one.dropLast(1) + "ه" in list))
        }
    }

    /** Whether a number is a price for sure: it begins with a hundred or more, and money stands behind it. */
    private fun isPrice(run: List<Part>, behind: List<String>): Boolean {
        val big = run.first().thousand || run.first().value >= 100
        return big && run.last().behind.isEmpty() && behind.isNotEmpty() && isIn(bare(behind.first()), money)
    }

    /**
     * Whether the words before a number say that its parts are two numbers, or that its first part belongs to one of them.
     * [price]: the number is a price ([isPrice]).
     */
    private fun twoBefore(before: List<String>, price: Boolean): Boolean {
        val last = before.lastOrNull() ?: return false
        if (last.any(Char::isDigit)) return true
        if (!ends(last)) {
            val forms = bare(last)
            val eachOf = forms[0] == "من" && before.size > 1 && bare(before[before.size - 2]).any { it == "كل" || it == "كلا" }
            if (eachOf || (isIn(forms, owns) && !(price && isIn(forms, priced)))) return true
        }
        return before.takeLast(NEAR).asReversed().takeWhile { !ends(it) }.any { word ->
            val forms = bare(word)
            val two = (forms[0].length >= 5 && forms[0].endsWith("تين")) || twoOf(forms, twice)
            two || isIn(forms, near) || isIn(forms, several)
        }
    }

    /** Whether the words behind a number say so. */
    private fun twoBehind(run: List<Part>, behind: List<String>): Boolean {
        val next = behind.firstOrNull() ?: return false
        val last = run.last()
        val forms = bare(next)
        val paused = last.behind.any { !it.isLetter() }
        // "5 و70 و12.5", "5 و70، 90": a list.
        if (next.trimStart('و').firstOrNull()?.isDigit() == true && (next.startsWith('و') || paused)) return true
        if (paused) return false
        val scale = isIn(forms, scales)
        return isIn(forms, months) || (scale && run.any { it.thousand }) ||
            (last.before == AND_A_HALF && (scale || forms[0].startsWith("ال") || isIn(forms, halfOf)))
    }

    /** A part of the sentence ends with this word. */
    private fun ends(word: String): Boolean = word.lastOrNull()?.let { it in ".،؛؟!?;" } == true

    private const val AND_A_HALF = "ونص"
    private val TWO = listOf("ين", "ان", "ي", "ا")
}
