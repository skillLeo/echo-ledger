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
}
