package com.echoledger.mobile.ui.v2

import android.app.Application
import com.echoledger.mobile.core.Problems
import com.echoledger.mobile.data.BinItemDto
import com.echoledger.mobile.data.SoundKept
import com.echoledger.mobile.ui.v2.library.trashKeepHours
import com.echoledger.mobile.ui.v2.shell.VmMessages
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import java.io.File
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The v2 words: English and Urdu resources in step, Trash's real length, and the view model's messages in Urdu. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class V2WordsTest {
    private val resDir = File("src/main/res")

    private fun strings(folder: String): Map<String, String> = resDir.resolve(folder).listFiles { f -> f.name.startsWith("strings_v2") }!!
        .flatMap { f ->
            Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""").findAll(f.readText()).map {
                it.groupValues[1] to
                    it.groupValues[2]
            }
        }
        .toMap()

    private fun args(s: String) = Regex("""%\d\$[ds]""").findAll(s).map { it.value }.toSortedSet()

    /** The computer's and the website's Urdu for [english], from their word lists (desktop/src/i18n, web/lang). */
    private fun urduElsewhere(english: String): List<String> = listOf("../../desktop/src/i18n/ur.json", "../../web/lang/ur.json").map {
        Json.parseToJsonElement(File(it).readText()).jsonObject.getValue(english).jsonPrimitive.content
    }

    @Test
    fun setupAndHealthHasOneUrduNameOnThePhoneTheComputerAndTheWebsite() {
        // "Setup & health" is سیٹ اپ اور صحت on the computer and the website, never جانچ: the phone says the same.
        val elsewhere = urduElsewhere("Setup & health")
        assertEquals("the computer and the website agree", listOf("سیٹ اپ اور صحت"), elsewhere.distinct())
        val named = strings("values").filterValues { it == "Setup &amp; health" }.keys
        assertTrue("found only $named", named.size >= 3)
        val ur = strings("values-ur")
        for (key in named) assertEquals(key, elsewhere.first(), ur[key])
    }

    /** While the AI answers nothing for now, every place says the server's own sentence, in the website's Urdu. */
    @Test
    fun thePausedSentencesAreTheServersAndTheWebsitesUrdu() {
        val en = strings("values")
        val ur = strings("values-ur")
        val server = File("../../web/app/Services/Usage/AiRest.php").readText()
        for (key in listOf("v2_vm_ai_paused", "v2_vm_views_paused", "v2_assist_error_paused", "ca_err_paused", "ca_pr_paused")) {
            val english = en.getValue(key)
            assertTrue("$key: $english", server.contains("'$english'"))
            assertEquals(key, urduElsewhere(english).distinct(), listOf(ur.getValue(key)))
        }
        assertTrue(com.echoledger.mobile.core.Problems.AI_PAUSED in VmMessages.known)
        assertTrue(com.echoledger.mobile.core.Problems.VIEWS_PAUSED in VmMessages.known)
    }

    /** JazzCash next to bank transfer (API 2.0.0-bw): the Pay screen's new words are the website's and the computer's Urdu. */
    @Test
    fun jazzCashPayWordsAreTheSameUrduAsTheWebsiteAndTheComputer() {
        val en = strings("values")
        val ur = strings("values-ur")
        mapOf(
            "v2_up_pay_by_bank" to "Pay by bank transfer",
            "v2_up_pay_by_jazzcash" to "Pay by JazzCash",
            "v2_up_account_name" to "Account name",
            "v2_up_jazzcash_number" to "JazzCash number"
        ).forEach { (key, english) ->
            assertEquals(key, english, en[key])
            val elsewhere = urduElsewhere(english)
            assertEquals("$english: the computer and the website agree", 1, elsewhere.distinct().size)
            assertEquals(key, elsewhere.first(), ur[key])
        }
        // The two lines only the apps say: the computer's Urdu for the same English (its :name is the phone's %1$s).
        val computer = Json.parseToJsonElement(File("../../desktop/src/i18n/ur.json").readText()).jsonObject
        for (key in listOf("v2_up_any_jazzcash", "v2_up_name_check")) {
            val english = en.getValue(key).replace("\\'", "'").replace("%1\$s", ":name")
            val urdu = computer.getValue(english).jsonPrimitive.content.replace(":name", "%1\$s")
            assertEquals(key, urdu, ur[key])
            assertEquals(key, args(en.getValue(key)), args(ur.getValue(key)))
        }
    }

    /** Newer words of another device in the line that was edited: said as the computer says it, in both languages. */
    @Test
    fun theLineWithANewerTextIsToldInTheComputersWords() {
        val computer = Json.parseToJsonElement(File("../../desktop/src/i18n/ur.json").readText()).jsonObject
        val english = strings("values").getValue("v2_line_newer").replace("\\'", "'")
        assertEquals("This line has a newer text now. What you typed wasn't saved:", english)
        assertEquals(computer.getValue(english).jsonPrimitive.content, strings("values-ur")["v2_line_newer"])
    }

    /**
     * The place a recording goes to is called Trash, as on the computer (go.trash) and in its Urdu (ردی): never
     * "Recently deleted", in its title or in a line that points to it, in any string file or in text written in the
     * code (the classic screens too).
     */
    @Test
    fun theTrashHasOneNameAsOnTheComputer() {
        val en = strings("values")
        val ur = strings("values-ur")
        assertEquals("Trash", en["v2_trash"])
        assertEquals(urduElsewhere("Trash").first(), ur["v2_trash"])
        assertEquals("ردی", ur["v2_trash"])
        assertEquals("the Library's place and the page are one name", en["v2_trash"], en["v2_lf_trash"])
        val other = listOf("recently deleted", "حال ہی میں حذف شدہ")
        for (folder in listOf("values", "values-ur")) {
            val said = resDir.resolve(folder).listFiles { f -> f.name.startsWith("strings") }!!.flatMap { f ->
                Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""").findAll(f.readText())
                    .filter { line -> other.any { line.groupValues[2].contains(it, ignoreCase = true) } }
                    .map { "${f.name}: ${it.groupValues[1]}" }
            }
            assertTrue("$folder still says Recently deleted: $said", said.isEmpty())
        }
        val written = File("src/main/java").walkTopDown().filter { it.extension == "kt" }.flatMap { f ->
            Regex(""""[^"\n]*"""").findAll(f.readText())
                .filter { text -> other.any { text.value.contains(it, ignoreCase = true) } }
                .map { "${f.name}: ${it.value}" }
        }.toList()
        assertTrue("the code still says Recently deleted: $written", written.isEmpty())
    }

    @Test
    fun aRecordingsSendToATeammateSaysWhatTheProjectMenuSays() {
        // Both open a sheet that asks for more, so both end in "…", in English and Urdu.
        for (folder in listOf("values", "values-ur")) {
            val words = strings(folder)
            assertEquals(folder, words.getValue("v2_ws_m_send"), words.getValue("v2_rec_send"))
            assertTrue(folder, words.getValue("v2_rec_send").endsWith("…"))
        }
    }

    @Test
    fun englishAndUrduHaveTheSameKeysAndArguments() {
        val en = strings("values")
        val ur = strings("values-ur")
        assertTrue(en.size > 100)
        assertEquals(en.keys, ur.keys)
        for ((key, text) in en) assertEquals(key, args(text), args(ur.getValue(key)))
    }

    @Test
    fun customWordsHaveOneNameNeverVocabularyOrKeyterms() {
        // P-146: Settings' row is "Custom words" (خاص الفاظ), as on the desktop; the Language page's field, its search
        // entry, the toast and the project picker say custom words or a project's words, never "vocabulary" (ذخیرۂ الفاظ)
        // or "keyterms".
        val en = strings("values").filterValues { Regex("(?i)vocabulary|keyterm").containsMatchIn(it) }
        val ur = strings("values-ur").filterValues { it.contains("ذخیرۂ الفاظ") }
        assertEquals(emptyMap<String, String>(), en)
        assertEquals(emptyMap<String, String>(), ur)
        assertEquals("Custom words", strings("values").getValue("v2_set_page_words"))
        assertEquals("Add a custom word", strings("values").getValue("v2_tr_vocab"))
        assertEquals("خاص لفظ شامل کریں", strings("values-ur").getValue("v2_tr_vocab"))
    }

    /** MX-213: one Urdu word for one thing, the one that stands on the button, and quotation marks the right way round. */
    @Test
    fun aSettingTheFreeTrialAndAnAmountToCheckEachHaveOneUrduWord() {
        // Words that may not stand in an Urdu text, each with its button's. The computer (catalogueKeys.test.ts) and the website
        // (UrduJsonKeysTest) hold the same list: a new one goes into all three.
        val notThese = mapOf("سیٹنگ" to "ترتیبات", "ٹرائل" to "آزمائش", "عدد چیک" to "رقم چیک")
        fun turned(text: String) = Regex("“[^“”]*”").replace(text, "").any { it in "“”" }
        val texts = resDir.resolve("values-ur").listFiles { f -> f.name.endsWith(".xml") }!!.sorted().flatMap { f ->
            Regex("""<(string|item)\b([^>]*)>(.*?)</\1>""", RegexOption.DOT_MATCHES_ALL).findAll(f.readText())
                .map { "${f.name}: ${it.groupValues[2].trim()}" to it.groupValues[3] }
        }
        assertTrue("found only ${texts.size}", texts.size > 2_000)
        for (word in notThese.values) assertTrue(word, texts.any { word in it.second })
        assertEquals(listOf(true, false, false), listOf("”نہیں“", "“نہیں”، “ہاں”", "نہیں").map(::turned))
        assertEquals(emptyList<String>(), texts.filter { (_, text) -> notThese.keys.any { it in text } || turned(text) }.map { it.first })
    }

    @Test
    fun undoIsWaapasKareinEverywhereAndWaapasLeinStaysRevoke() {
        // The approved terms (desktop and web too): Undo is واپس کریں; واپس لیں is Revoke, for a share link only.
        val en = strings("values")
        val ur = strings("values-ur")
        val undo = en.filterValues { Regex("""^Undo\b""").containsMatchIn(it) }.keys
        assertTrue(undo.containsAll(listOf("cc_undo", "v2_undo", "n_undo", "v2_live_pill_undo", "n_undo_discard", "v2_vn_undo")))
        for (key in undo) assertTrue("$key: ${ur.getValue(key)}", ur.getValue(key).contains("واپس کریں"))
        val revoke = ur.filterValues { it.contains("واپس لیں") }.keys
        assertEquals(setOf("v2_share_revoke", "v2_share_revoke_title", "v2_links_revoke_named"), revoke)
    }

    /** What a person taps or ticks is said by a woman as well as by a man: the computer's and the website's words. */
    @Test
    fun whatThePersonSaysInUrduFitsAWomanAndAMan() {
        val en = strings("values")
        val ur = strings("values-ur")
        for (key in listOf("v2_up_pay_later", "v2_priv_consent_ok", "v2_wiz_consent")) {
            assertEquals(key, listOf(ur.getValue(key)), urduElsewhere(en.getValue(key).replace("\\'", "'")).distinct())
        }
        // "I do", "I have done" and "I will" as only a man says them. The sample call's lines are two people's own words.
        val asAMan = Regex("(تا|گیا|چکا|رہا) ہوں|وں گا(?![\u0621-\u064A\u0671-\u06D3])")
        assertEquals(setOf("v2_fd_sample_line_4"), ur.filterValues { asAMan.containsMatchIn(it) }.keys)
    }

    @Test
    fun trashSaysTheServersRealLengthNever30Days() {
        val en = V2Testing.text(EchoLanguage.English)
        assertEquals("Deleted recordings stay here for 2 days, then their audio and transcripts are erased.", en.trashKeeps(48))
        assertEquals(
            "حذف کی ہوئی ریکارڈنگز یہاں 2 دن رہتی ہیں، پھر ان کی آڈیو اور ٹرانسکرپٹ مٹا دیے جاتے ہیں۔",
            V2Testing.text(EchoLanguage.Urdu).trashKeeps(48)
        )
        val everything = (strings("values").values + strings("values-ur").values).joinToString("\n") +
            File("src/main/java/com/echoledger/mobile/ui/v2").walkTopDown().filter {
                it.extension == "kt"
            }.joinToString("\n") { it.readText() }
        // The one other "30 days", in these exact words and only once: how long the company that writes screen help's answer
        // may have a picture. It says nothing of Trash.
        val companys = listOf(
            "to the company that writes the answer, which deletes it within 30 days",
            "جواب لکھنے والی کمپنی کو جاتی ہے، جو اسے 30 دن کے اندر حذف کر دیتی ہے"
        )
        for (words in companys) assertEquals(words, 2, everything.split(words).size)
        val rest = companys.fold(everything) { text, words -> text.replace(words, "") }
        assertFalse(Regex("""30\s*(days|دن)""").containsMatchIn(rest))
    }

    @Test
    fun trashLengthComesFromTheConfigThenTheServersDatesThenTheDefaultSevenDays() {
        val bin = listOf(BinItemDto("01JX", "Karachi Cargo Services", deletedAt = "2026-11-17T05:00:00Z", eraseAt = "2026-11-20T05:00:00Z"))
        assertEquals(24, trashKeepHours(24, bin))
        assertEquals(72, trashKeepHours(null, bin))
        assertEquals(168, trashKeepHours(null, emptyList()))
        assertEquals(168, trashKeepHours(null, listOf(BinItemDto("01JY", "Voice note"))))
    }

    /**
     * The Kotlin string literals in [text], as written (templates kept), skipping the strings inside `${…}` and the
     * ones only compared with (`== "delete"`).
     */
    private fun literals(text: String): List<String> {
        val out = mutableListOf<String>()
        var i = 0
        while (i < text.length) {
            if (text[i] != '"') {
                i++
                continue
            }
            val sb = StringBuilder()
            val start = i
            i++
            var depth = 0
            while (i < text.length) {
                val ch = text[i]
                when {
                    depth == 0 && ch == '\\' && i + 1 < text.length -> {
                        sb.append(text[i + 1])
                        i += 2
                        continue
                    }

                    depth == 0 && ch == '"' -> break

                    ch == '$' && i + 1 < text.length && text[i + 1] == '{' -> {
                        depth++
                        sb.append("\${")
                        i += 2
                        continue
                    }

                    depth > 0 && ch == '}' -> depth--
                }
                sb.append(ch)
                i++
            }
            val before = text.substring(0, start).trimEnd()
            if (!before.endsWith("==") && !before.endsWith("!=")) out += sb.toString()
            i++
        }
        return out
    }

    /**
     * Every sentence MainViewModel puts in its message: the literals of `_message.value =`, `say(`, `showMessage(` and
     * `workspaceCall(` (its failure sentence),
     * with the statement's continuation lines (an if/else over several lines).
     */
    private fun viewModelSentences(): Set<String> {
        val lines = File("src/main/java/com/echoledger/mobile/ui/MainViewModel.kt").readLines()
        val marker = Regex("""_message\.value\s*=|\bsay\(|showMessage\(|workspaceCall\(""")
        fun indent(s: String) = s.length - s.trimStart().length
        return lines.indices.flatMap { i ->
            val m = marker.find(lines[i]) ?: return@flatMap emptyList()
            val text = StringBuilder(lines[i].substring(m.range.first))
            var j = i + 1
            while (j < lines.size && lines[j].isNotBlank() && indent(lines[j]) > indent(lines[i])) text.append('\n').append(lines[j++])
            literals(text.toString())
        }.filter { it.any(Char::isLetter) }.toSet()
    }

    @Test
    fun everySentenceTheViewModelSaysHasAKeyOrIsListedAsEnglishOnly() {
        val sentences = viewModelSentences()
        assertTrue("found only ${sentences.size}", sentences.size > 30)
        val templates = VmMessages.templates.map { it.source }.toSet()
        val missing = sentences.filterNot { it in VmMessages.known || it in templates || it in VmMessages.englishOnly }
        assertTrue("no key and not English-only: $missing", missing.isEmpty())
    }

    /** The sentences of core.Problems, the one mapper from a failure to words, which the view model says through it. */
    private fun problemsSentences(): Set<String> = com.echoledger.mobile.core.Problems::class.java.declaredFields
        .filter { java.lang.reflect.Modifier.isStatic(it.modifiers) && it.type == String::class.java }
        .map { field ->
            field.isAccessible = true
            field.get(null) as String
        }.toSet()

    @Test
    fun everyMappedSentenceAndTemplateIsOneTheViewModelReallySays() {
        val sentences = viewModelSentences() + problemsSentences()
        val gone = VmMessages.known.filterNot { it in sentences } + VmMessages.templates.map { it.source }.filterNot { it in sentences }
        assertTrue("no longer in MainViewModel: $gone", gone.isEmpty())
        // Each template filled in reads back through its own pattern.
        for (t in VmMessages.templates) {
            val sample = t.sample ?: t.source.replace(Regex("""\$\{[^}]*\}|\$[a-z]+"""), "3")
            assertTrue("${t.source} -> $sample", t.pattern.matches(sample))
        }
    }

    @Test
    fun theViewModelsMessagesReadInUrdu() {
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals("واپس آ گئی", VmMessages.localize(ur, "Restored"))
        assertEquals("ayesha@bilaltraders.pk کے طور پر سائن اِن ہو گیا", VmMessages.localize(ur, "Signed in as ayesha@bilaltraders.pk"))
        assertEquals("3 لوگوں کو بھیج دی گئی", VmMessages.localize(ur, "Sent to 3 people"))
        assertEquals("یہ تجویز اب کھلی نہیں ہے۔", VmMessages.localize(ur, "That suggestion is no longer open."))
        assertEquals(
            "آپ کی لائبریری میں محفوظ ہو گئی · بغیر ٹرانسکرپٹ والی 2 چھوڑ دی گئیں",
            VmMessages.localize(ur, "Saved to your library · 2 without a transcript left out")
        )
        assertEquals(
            "\u2068Bilal Traders\u2069 میں آپ کی تبدیلیاں محفوظ نہیں ہوئیں۔ انہیں محفوظ کرنے کے لیے ریکارڈنگ کھولیں۔",
            VmMessages.localize(ur, "Your changes to Bilal Traders weren't saved. Open the recording to save them.")
        )
        assertEquals(
            "شاید \u2068Bilal Traders\u2069 میں آپ کی تبدیلیاں محفوظ نہیں ہوئیں۔ دیکھنے کے لیے ریکارڈنگ کھولیں۔",
            VmMessages.localize(ur, "Your changes to Bilal Traders may not be saved. Open the recording to check.")
        )
        assertEquals("\u2066echoledger.pk\u2069 پر سائن اِن ہو گیا", VmMessages.localize(ur, "Signed in to echoledger.pk"))
        // A server's text set between the sentence's own marks can't close them early or leave one open.
        assertEquals("\u2066x\u202Ey\u2069 پر سائن اِن ہو گیا", VmMessages.localize(ur, "Signed in to x\u2069\u202Ey"))
        assertEquals("\u2066Ali\u2068evil\u2069\u2069 پر سائن اِن ہو گیا", VmMessages.localize(ur, "Signed in to Ali\u2068evil"))
        // A server's own words have no key and show as they are.
        assertEquals(
            "Monthly limit reached — raise it in Settings",
            VmMessages.localize(ur, "Monthly limit reached — raise it in Settings")
        )
        assertEquals("Restored", VmMessages.localize(V2Testing.resources(EchoLanguage.English), "Restored"))
    }

    /** The server's count of recordings moved to the trash is a plural: one recording, never "1 recordings". */
    @Test
    fun theServersCountOfRecordingsMovedToTheTrashIsAPlural() {
        val en = V2Testing.resources(EchoLanguage.English)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals("1 recording moved to Trash", VmMessages.localize(en, "1 deleted"))
        assertEquals("3 recordings moved to Trash", VmMessages.localize(en, "3 deleted"))
        assertEquals("1 ریکارڈنگ ردی میں چلی گئی", VmMessages.localize(ur, "1 deleted"))
        assertEquals("3 ریکارڈنگز ردی میں چلی گئیں", VmMessages.localize(ur, "3 deleted"))
    }

    /**
     * The UX audit: the sentences of core.Problems (can't reach, the server's problem, the certificate, sign in first)
     * come from that mapper, not from a literal in the view model, so the check above never saw them; they showed in
     * English on Urdu screens. Each one has a key and reads in Urdu.
     */
    @Test
    fun everySentenceOfProblemsHasAKeyAndReadsInUrdu() {
        val sentences = problemsSentences()
        assertTrue("found only ${sentences.size}", sentences.size >= 4)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        for (english in sentences) {
            assertTrue("no key: $english", english in VmMessages.known)
            val urdu = VmMessages.localize(ur, english)
            assertTrue("not in Urdu: $english -> $urdu", urdu != english && urdu.any { it in '\u0600'..'\u06FF' })
        }
    }

    /** Save audio says why there is nothing to save in the words of the line in the player's place: the computer's, in Urdu too. */
    @Test
    fun theReasonsWhyNothingPlaysAreTheComputersWordForWord() {
        val en = V2Testing.resources(EchoLanguage.English)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        val computersUrdu = Json.parseToJsonElement(File("../../desktop/src/i18n/ur.json").readText()).jsonObject
        for (sound in SoundKept.entries) {
            val words = Problems.noSound(sound)
            assertEquals(words, VmMessages.localize(en, words))
            assertEquals(computersUrdu.getValue(words).jsonPrimitive.content, VmMessages.localize(ur, words))
        }
        // Two that the website has: one's own copy without a sound, and a recording that was taken back.
        val websitesUrdu = Json.parseToJsonElement(File("../../web/lang/ur.json").readText()).jsonObject
        for (words in listOf("No audio in this recording", "This recording is no longer available.")) {
            assertEquals(words, VmMessages.localize(en, words))
            assertEquals(websitesUrdu.getValue(words).jsonPrimitive.content, VmMessages.localize(ur, words))
        }
    }

    @Test
    fun untranscribedAndTranscribingStartWithDifferentWords() {
        // P-150: a status cut to "…" on a narrow row at the largest text still says which it is, in either language.
        // Urdu: بغیر ٹرانسکرپٹ (as on the desktop) and ٹرانسکرپٹ بن رہا ہے.
        for (folder in listOf("values", "values-ur")) {
            val words = strings(folder)
            val first = { key: String -> words.getValue(key).trim().split(" ").first() }
            assertNotEquals(folder, first("v2_untranscribed"), first("v2_transcribing"))
        }
    }

    @Test
    fun theQualityLinesAreTheWebsitesWordForWord() {
        // Get ready's Quality choice (Light, Standard, Best): each line as the website says it (AssistPrepPage::TIER_LINES),
        // curly quotes included, and its Urdu from web/lang.
        val page = File("../../web/app/Filament/Pages/LiveAssist/AssistPrepPage.php").readText()
        val lines = page.substringAfter("TIER_LINES = [").substringBefore("]")
        val web = Regex("""'(light|standard|best)' => '([^']+)'""").findAll(lines).associate { it.groupValues[1] to it.groupValues[2] }
        assertEquals(setOf("light", "standard", "best"), web.keys)
        val webUrdu = Json.parseToJsonElement(File("../../web/lang/ur.json").readText()).jsonObject
        val en = strings("values")
        val ur = strings("values-ur")
        for ((tier, line) in web) {
            assertEquals(tier, line, en.getValue("ca_tier_${tier}_line"))
            assertEquals(tier, webUrdu.getValue(line).jsonPrimitive.content, ur.getValue("ca_tier_${tier}_line"))
        }
        assertEquals("Smarter on “why” and “how” questions.", en.getValue("ca_tier_standard_line"))
    }

    @Test
    fun theUnderstoodScreensButtonSaysUpdateMyPrep() {
        assertEquals("Update my prep", strings("values").getValue("ca_update_prep"))
        assertEquals("میری تیاری اپڈیٹ کریں", strings("values-ur").getValue("ca_update_prep"))
    }

    @Test
    fun asksHintIsAnExampleThatNamesNoSampleClient() {
        // P-149: shown to everyone before a question is typed, so it reads as an example ("e.g." / "مثلاً:"), not as a
        // question already typed, and names no client from the sample data.
        val starts = mapOf("values" to "e.g. ", "values-ur" to "مثلاً: ")
        for ((folder, start) in starts) {
            val hint = strings(folder).getValue("v2_ask_question_hint")
            assertTrue("$folder: “$hint”", hint.startsWith(start))
            for (name in listOf("Bilal", "Traders", "Acme", "بلال", "ٹریڈرز")) assertFalse("$folder: “$hint” names $name", name in hint)
        }
    }

    /**
     * BW-80: a file type after Urdu words ("ورڈ (.docx)") sits in a left-to-right isolate (U+2066 … U+2069), as on the
     * website, or a right-to-left line turns its brackets and dot round to "(docx.)". Every Urdu line, the classic ones
     * too; and the isolates reach the screen (aapt keeps them).
     */
    @Test
    fun fileTypesAfterUrduWordsKeepTheirDotInFront() {
        val dotted = Regex("""\(\.[A-Za-z0-9]+\)""")
        val turned = resDir.resolve("values-ur").listFiles { f -> f.name.endsWith(".xml") }!!
            .flatMap { f ->
                Regex("""<string name="([^"]+)"[^>]*>(.*?)</string>""").findAll(f.readText()).map { it.groupValues[1] to it.groupValues[2] }
            }
            .filter { (_, line) ->
                dotted.findAll(line).any { m ->
                    val before = line.substring(0, m.range.first)
                    val isolated = before.endsWith("\\u2066") && line.startsWith("\\u2069", m.range.last + 1)
                    before.any { it in '\u0600'..'\u06FF' } && !isolated
                }
            }
            .map { it.first }
        assertEquals("Urdu lines whose file type a right-to-left line turns round", emptyList<String>(), turned)
        val ur = V2Testing.resources(EchoLanguage.Urdu)
        assertEquals("ورڈ \u2066(.docx)\u2069", ur.getString(com.echoledger.mobile.R.string.v2_lib_fmt_docx))
        assertEquals("ویب صفحہ \u2066(.html)\u2069", ur.getString(com.echoledger.mobile.R.string.v2_rec_export_html))
        assertEquals("سب ٹائٹلز محفوظ کریں \u2066(.srt)\u2069", ur.getString(com.echoledger.mobile.R.string.v2_vd_srt))
        // A file type with no Urdu before it ("JSON (.json)") reads left to right on its own.
        assertEquals("JSON (.json)", ur.getString(com.echoledger.mobile.R.string.v2_lib_fmt_json))
    }
}
