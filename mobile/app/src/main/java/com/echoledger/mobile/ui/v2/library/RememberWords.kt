package com.echoledger.mobile.ui.v2.library

import android.content.res.Resources
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.SpanStyle
import androidx.compose.ui.text.buildAnnotatedString
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.withStyle
import androidx.core.text.BidiFormatter
import com.echoledger.mobile.R
import com.echoledger.mobile.data.LearnOfferDto
import com.echoledger.mobile.data.ReplacementSavedDto
import java.util.Locale

/** A corrected name is remembered for the person (behind md_people): the words of the two offers after an edit and of their answers. */

private val PLACE = Regex("%(\\d)\\\$s")

/** A name in its own direction: an English one does not turn an Urdu sentence round, nor an Arabic one an English. */
private fun own(res: Resources, name: String): String =
    BidiFormatter.getInstance(res.configuration.locales[0] ?: Locale.ROOT).unicodeWrap(name)

/** "Remember this for Khalid? From now on “Fara” is written “Farah”.", the two writings in bold. */
fun askToRemember(res: Resources, offer: LearnOfferDto): AnnotatedString = buildAnnotatedString {
    val sentence = res.getString(R.string.md_remember_ask)
    var done = 0
    for (place in PLACE.findAll(sentence)) {
        append(sentence.substring(done, place.range.first))
        when (place.groupValues[1]) {
            "1" -> append(own(res, offer.clientName.orEmpty()))
            "2" -> withStyle(SpanStyle(fontWeight = FontWeight.SemiBold)) { append(own(res, offer.from)) }
            else -> withStyle(SpanStyle(fontWeight = FontWeight.SemiBold)) { append(own(res, offer.to)) }
        }
        done = place.range.last + 1
    }
    append(sentence.substring(done))
}

/** Over the new words: "Remember for Khalid:", without a person "Remember for next time:". */
fun newWordsLine(res: Resources, person: String?): String =
    person?.let { res.getString(R.string.md_remember_line_person, own(res, it)) } ?: res.getString(R.string.md_remember_line)

/** What a screen reader says for a new word's button. */
fun newWordButton(res: Resources, term: String, person: String?): String =
    person?.let { res.getString(R.string.md_remember_add_person, own(res, term), own(res, it)) }
        ?: res.getString(R.string.md_remember_add, own(res, term))

/** After a new word was added: "“Farah” is remembered for Khalid". */
fun keptLine(res: Resources, term: String, person: String?): String =
    person?.let { res.getString(R.string.md_remembered_person, own(res, term), own(res, it)) }
        ?: res.getString(R.string.md_remembered, own(res, term))

/** After a Yes to [offer], by what the server did ([saved]); today's words while md_people is off. */
fun learnedLine(res: Resources, offer: LearnOfferDto, saved: ReplacementSavedDto, people: Boolean): String {
    val person = offer.clientName.orEmpty()
    return when {
        !people -> res.getString(R.string.v2_line_learned, person, offer.to)
        saved.remembered == "full" -> res.getString(R.string.md_remembered_full, own(res, offer.to), own(res, person))
        else -> keptLine(res, offer.to, person)
    }
}
