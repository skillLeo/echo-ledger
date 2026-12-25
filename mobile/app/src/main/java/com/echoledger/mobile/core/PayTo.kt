package com.echoledger.mobile.core

import com.echoledger.mobile.data.PaymentAccountDto

/**
 * The accounts a Pay screen lists (docs/API.md "Payment receipts"; JazzCash since 2.0.0-bw): a bank account as its
 * title, IBAN, number and bank, as before; a JazzCash account as its name and its number only. Both designs' Pay screens
 * and their Share details text read it, each with its own words for the labels. Pure; unit-tested.
 */
object PayTo {
    enum class Label { AccountTitle, Iban, AccountNumber, Bank, AccountName, JazzCashNumber }

    /** An account's section: "Pay to" when it is the only one, else how it is paid. */
    enum class Heading { PayTo, BankTransfer, JazzCash }

    /** One detail: its label, the value as shown, what Copy copies and what Share details writes. */
    data class Row(val label: Label, val shown: String, val copied: String, val shared: String)

    data class Account(val jazzCash: Boolean, val title: String?, val heading: Heading, val rows: List<Row>)

    /** The accounts with something to show, in the server's order (the bank first); a JazzCash one needs its number. */
    fun accounts(list: List<PaymentAccountDto>): List<Account> {
        val shown = list.mapNotNull { a -> rows(a).takeIf { it.isNotEmpty() }?.let { a to it } }
        return shown.map { (a, rows) ->
            val heading = when {
                shown.size == 1 -> Heading.PayTo
                a.isJazzCash -> Heading.JazzCash
                else -> Heading.BankTransfer
            }
            Account(a.isJazzCash, a.title.clean(), heading, rows)
        }
    }

    /** Whether there is only JazzCash to pay into (then "Pay from any bank app…" isn't said). */
    fun onlyJazzCash(accounts: List<Account>): Boolean = accounts.isNotEmpty() && accounts.all { it.jazzCash }

    /** The bank's account title to check before confirming, if it has one. */
    fun bankTitle(accounts: List<Account>): String? = accounts.firstOrNull { !it.jazzCash && it.title != null }?.title

    /** The JazzCash account's name to check, when it has one the bank's title doesn't already say. */
    fun jazzCashName(accounts: List<Account>): String? {
        val bank = bankTitle(accounts)
        return accounts.firstOrNull { it.jazzCash && it.title != null }?.title?.takeUnless { it.equals(bank, ignoreCase = true) }
    }

    /** Share details' lines for every account: its heading when there are more than one, then "Label: value" each. */
    fun shareLines(accounts: List<Account>, label: (Label) -> String, heading: (Heading) -> String): List<String> = accounts.flatMap { a ->
        listOfNotNull(a.heading.takeIf { it != Heading.PayTo }?.let(heading)) + a.rows.map { "${label(it.label)}: ${it.shared}" }
    }

    private fun String?.clean(): String? = this?.trim()?.takeIf { it.isNotEmpty() }

    private fun rows(a: PaymentAccountDto): List<Row> {
        val title = a.title.clean()
        if (a.isJazzCash) {
            val number = a.accountNumber.clean() ?: return emptyList()
            val digits = number.filter(Char::isDigit)
            return listOfNotNull(
                title?.let { Row(Label.AccountName, it, it, it) },
                Row(Label.JazzCashNumber, PlanFormat.groupJazzCash(number), digits, digits)
            )
        }
        return listOfNotNull(
            title?.let { Row(Label.AccountTitle, it, it, it) },
            a.iban.clean()?.let { Row(Label.Iban, PlanFormat.groupIban(it), it.replace(" ", ""), it.replace(" ", "")) },
            a.accountNumber.clean()?.let { Row(Label.AccountNumber, it, it.filter(Char::isDigit), it) },
            a.bank.clean()?.let { Row(Label.Bank, listOfNotNull(it, a.branch.clean()).joinToString(", "), it, it) }
        )
    }
}
