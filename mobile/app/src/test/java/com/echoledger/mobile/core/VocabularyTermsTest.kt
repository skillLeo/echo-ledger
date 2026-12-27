package com.echoledger.mobile.core

import org.junit.Assert.assertEquals
import org.junit.Test

/** The words offered for the vocabulary after an edit, as the computer's newTerms picks them. */
class VocabularyTermsTest {
    @Test
    fun onlyNewCapitalisedOrNumberedWordsAreOffered() {
        assertEquals(listOf("Laravel"), VocabularyTerms.newTerms("we build on la ravel here", "we build on Laravel here"))
        assertEquals(listOf("V2", "Q4"), VocabularyTerms.newTerms("version two in queue four", "version V2 in Q4."))
        val again = VocabularyTerms.newTerms("Call omar", "Call Omar")
        assertEquals("a word already there is not new, whatever its case", emptyList<String>(), again)
    }

    @Test
    fun punctuationIsStrippedRepeatsCountOnceAndAtMostThree() {
        assertEquals(listOf("Acme"), VocabularyTerms.newTerms("thanks", "thanks, (Acme)! Acme."))
        assertEquals(listOf("Ali", "Sana", "Bilal"), VocabularyTerms.newTerms("", "Ali Sana Bilal Omar Farah"))
        assertEquals("one letter is never a word for the vocabulary", emptyList<String>(), VocabularyTerms.newTerms("", "I A"))
    }

    @Test
    fun aCorrectedNumberIsNeverOffered() {
        fun offered(before: String, after: String) = VocabularyTerms.newTerms(before, after)
        assertEquals(listOf("Farah"), offered("the price is 4,000 for you", "the price is 5,000 for Farah"))
        val plain = listOf("5,000", "15%", "3:30", "2027", "12/01/2027")
        val withUnit = listOf("5pm", "10k", "3rd", "50kg", "Rs5,000", "Rs.5,000", "5,000SAR", "$5,000")
        for (number in plain + withUnit) {
            assertEquals("$number is a number", emptyList<String>(), offered("it was wrong", "it is $number"))
        }
        assertEquals("digits of any script", emptyList<String>(), offered("قیمت ٤٠٠٠", "قیمت ٥٠٠٠ یا ۶٬۰۰۰"))
    }

    @Test
    fun aNameWithADigitIsStillOffered() {
        for (name in listOf("Q3", "PO-4471", "COVID-19", "5G", "3D", "B2B", "M3", "iPhone17")) {
            assertEquals(listOf(name), VocabularyTerms.newTerms("we use it", "we use $name."))
        }
    }

    /** "Remember for Khalid:" (behind md_people): a word with a digit is not offered, as no engine is ever given one. */
    @Test
    fun aRememberedWordNeverHasANumber() {
        fun offered(after: String) = VocabularyTerms.newTerms("we use it", after, neverNumbers = true)
        assertEquals(listOf("Farah"), offered("we use V2 with Farah in Q4 for 5,000"))
        assertEquals(emptyList<String>(), offered("we use ٥G and PO-4471"))
    }
}
