package com.echoledger.mobile.core

import com.echoledger.mobile.core.FiledBy.Reason
import com.echoledger.mobile.data.FilingRuleDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

class FiledByTest {
    private val rules = listOf(
        FilingRuleDto(1, "app", "zoom"),
        FilingRuleDto(2, "title", "  "),
        FilingRuleDto(3, "title", " Acme ")
    )

    private fun reason(
        filedBy: String?,
        title: String = "Call with ACME today",
        app: String = "whatsapp",
        list: List<FilingRuleDto>? = rules
    ) = FiledBy.reason(filedBy, "Acme Holdings", title, app, "WhatsApp", list)

    @Test
    fun aContactSaysWhichProject() {
        assertEquals(Reason.Contact("Acme Holdings"), reason("contact"))
    }

    @Test
    fun aRuleSaysTheTitleWordsFirstThenTheApp() {
        assertEquals(Reason.TitleRule("Acme"), reason("rule"))
        assertEquals(Reason.AppRule("WhatsApp"), reason("rule", title = "Weekly call", list = rules + FilingRuleDto(4, "app", "whatsapp")))
    }

    @Test
    fun aRuleThatNoLongerMatchesOrRulesNotReadSayOnlyARule() {
        assertEquals(Reason.Rule, reason("rule", title = "Weekly call"))
        assertEquals(Reason.Rule, reason("rule", list = null))
    }

    @Test
    fun byHandOrWithoutAProjectSaysNothing() {
        assertNull(reason("user"))
        assertNull(reason(null))
        assertNull(FiledBy.reason("contact", null, "Call", "zoom", "Zoom", rules))
    }
}
