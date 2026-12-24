package com.echoledger.mobile.core

import com.echoledger.mobile.core.PayTo.Heading
import com.echoledger.mobile.core.PayTo.Label
import com.echoledger.mobile.data.ApiJson
import com.echoledger.mobile.data.PaymentAccountDto
import com.echoledger.mobile.data.PaymentDto
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/**
 * JazzCash next to bank transfer (API 2.0.0-bw): a JazzCash account is its name and number, a bank account is as before,
 * each section says how it is paid when there are both, and Share details lists every account.
 */
class PayToTest {
    private val bank = PaymentAccountDto(
        "Example Bank",
        "Main Branch (0001)",
        "EXAMPLE PRIVATE LIMITED",
        "0123456789",
        "PK00XXXX0000000123456789",
        method = PaymentAccountDto.BANK
    )
    private val jazzCash = PaymentAccountDto("JazzCash", null, "EXAMPLE PRIVATE LIMITED", "03001234567", null, PaymentAccountDto.JAZZCASH)

    @Test
    fun `a JazzCash number reads in two groups as the website shows it`() {
        assertEquals("0300 1234567", PlanFormat.groupJazzCash("03001234567"))
        assertEquals("0300 1234567", PlanFormat.groupJazzCash("0300 1234567"))
        // Not a JazzCash number: as given.
        assertEquals("+92 300 1234567", PlanFormat.groupJazzCash("+92 300 1234567"))
        assertEquals("12345", PlanFormat.groupJazzCash("12345"))
    }

    @Test
    fun `the server's method is read, and a missing one is a bank`() {
        val payment = ApiJson.decodeFromString(
            PaymentDto.serializer(),
            """{"accounts":[{"bank":"Example Bank","title":"EXAMPLE PRIVATE LIMITED","iban":"PK00XXXX0000000123456789"},""" +
                """{"method":"jazzcash","bank":"JazzCash","branch":null,"title":"EXAMPLE PRIVATE LIMITED",""" +
                """"account_number":"03001234567","iban":null},""" +
                """{"method":"bank","bank":"Other Bank"}]}"""
        )
        assertEquals(listOf(false, true, false), payment.accounts.map { it.isJazzCash })
        assertNull(payment.accounts[0].method)
    }

    @Test
    fun `a JazzCash account alone is its name and its number, under Pay to`() {
        val accounts = PayTo.accounts(listOf(jazzCash))
        val only = accounts.single()
        assertEquals(Heading.PayTo, only.heading)
        assertEquals(
            listOf(
                PayTo.Row(Label.AccountName, "EXAMPLE PRIVATE LIMITED", "EXAMPLE PRIVATE LIMITED", "EXAMPLE PRIVATE LIMITED"),
                PayTo.Row(Label.JazzCashNumber, "0300 1234567", "03001234567", "03001234567")
            ),
            only.rows
        )
        assertTrue(PayTo.onlyJazzCash(accounts))
        assertNull(PayTo.bankTitle(accounts))
        assertEquals("EXAMPLE PRIVATE LIMITED", PayTo.jazzCashName(accounts))
    }

    @Test
    fun `the bank account shows as before, its number copied as digits`() {
        val only = PayTo.accounts(listOf(bank.copy(method = null, accountNumber = "0123-456789"))).single()
        assertEquals(Heading.PayTo, only.heading)
        assertEquals(listOf(Label.AccountTitle, Label.Iban, Label.AccountNumber, Label.Bank), only.rows.map { it.label })
        assertEquals("PK00 XXXX 0000 0001 2345 6789", only.rows[1].shown)
        assertEquals("PK00XXXX0000000123456789", only.rows[1].copied)
        assertEquals("0123456789", only.rows[2].copied)
        assertEquals("Example Bank, Main Branch (0001)", only.rows[3].shown)
        assertEquals("Example Bank", only.rows[3].copied)
    }

    @Test
    fun `with both, each section says how it is paid and the bank's title is the one to check`() {
        val accounts = PayTo.accounts(listOf(bank, jazzCash))
        assertEquals(listOf(Heading.BankTransfer, Heading.JazzCash), accounts.map { it.heading })
        assertFalse(PayTo.onlyJazzCash(accounts))
        assertEquals("EXAMPLE PRIVATE LIMITED", PayTo.bankTitle(accounts))
        // The same name twice is checked once.
        assertNull(PayTo.jazzCashName(accounts))
        // A JazzCash name the bank's title doesn't say is checked too.
        assertEquals("AYESHA KHAN", PayTo.jazzCashName(PayTo.accounts(listOf(bank, jazzCash.copy(title = "AYESHA KHAN")))))
    }

    @Test
    fun `a JazzCash entry without a number, or an empty one, is left out`() {
        val accounts = PayTo.accounts(listOf(bank, jazzCash.copy(accountNumber = " "), PaymentAccountDto()))
        assertEquals(Heading.PayTo, accounts.single().heading)
        assertTrue(PayTo.accounts(listOf(jazzCash.copy(accountNumber = null))).isEmpty())
    }

    @Test
    fun `Share details lists every account with its own labels, each under its heading`() {
        val lines = PayTo.shareLines(PayTo.accounts(listOf(bank, jazzCash)), { it.name }, { it.name })
        assertEquals(
            listOf(
                "BankTransfer",
                "AccountTitle: EXAMPLE PRIVATE LIMITED",
                "Iban: PK00XXXX0000000123456789",
                "AccountNumber: 0123456789",
                "Bank: Example Bank",
                "JazzCash",
                "AccountName: EXAMPLE PRIVATE LIMITED",
                "JazzCashNumber: 03001234567"
            ),
            lines
        )
        // One account: no heading, as before.
        val one = PayTo.shareLines(PayTo.accounts(listOf(jazzCash)), { it.name }, { it.name })
        assertEquals(listOf("AccountName: EXAMPLE PRIVATE LIMITED", "JazzCashNumber: 03001234567"), one)
    }
}
