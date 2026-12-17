package com.echoledger.mobile.ui.v2.home

import android.content.Context
import org.json.JSONObject

/** What EchoLedger is for, asked once on the first day (PR-H06). */
enum class UseCase { Calls, Meetings, Interviews }

/**
 * The first day of one account on this phone, as on the desktop: whether it is one at all ([eligible], decided once after
 * the server's list has come: nothing set up and nothing recorded), what EchoLedger is for (or Not now), and the steps only
 * the app can see done: the sample recording opened, Live Assist's coach opened.
 */
data class FirstDayState(
    val eligible: Boolean? = null,
    val useCase: UseCase? = null,
    val skipped: Boolean = false,
    val sample: Boolean = false,
    val coach: Boolean = false
) {
    /** The question shows: a first day, not answered and not put off. */
    val asks: Boolean get() = eligible == true && useCase == null && !skipped
}

/** What the checklist adds on a first day: the answer, the steps the app saw done, and whether Live Assist is there. */
data class FirstDayInput(val useCase: UseCase?, val sample: Boolean, val coach: Boolean, val coachAvailable: Boolean)

object FirstDay {
    /** The account's key: its server and email (the same person on another server is another account); null until known. */
    fun account(server: String?, email: String?): String? {
        val s = server?.trim()?.trimEnd('/')?.lowercase()?.takeIf { it.isNotEmpty() }
        val e = email?.trim()?.lowercase()?.takeIf { it.isNotEmpty() }
        return if (s != null && e != null) "$s|$e" else null
    }

    /** Nothing set up and nothing recorded: no permission, no call recording, no recording here or on the server. */
    fun fresh(f: HomeFacts): Boolean =
        !(f.micAllowed && f.notificationsAllowed) && !f.captureReady && f.library.none { !it.deleted } && f.pending.isEmpty()

    /** Decided once, and only after the server's list has come (a new phone's own list is empty until then). */
    fun decide(state: FirstDayState, synced: Boolean, fresh: Boolean): FirstDayState =
        if (state.eligible != null || !synced) state else state.copy(eligible = fresh)

    /** The checklist's additions for [state], or none when it isn't a first day. */
    fun input(state: FirstDayState, coachAvailable: Boolean): FirstDayInput? =
        if (state.eligible == true) FirstDayInput(state.useCase, state.sample, state.coach, coachAvailable) else null
}

/** Kept on this phone for each account (its own preferences file, one JSON entry per account). */
class FirstDayStore(context: Context) {
    private val prefs = context.applicationContext.getSharedPreferences("first_day", Context.MODE_PRIVATE)

    fun get(account: String?): FirstDayState {
        account ?: return FirstDayState()
        val o = runCatching { JSONObject(prefs.getString(account, null) ?: return FirstDayState()) }.getOrNull() ?: return FirstDayState()
        return FirstDayState(
            eligible = if (o.has("eligible") && !o.isNull("eligible")) o.optBoolean("eligible") else null,
            useCase = UseCase.entries.firstOrNull { it.name == o.optString("useCase") },
            skipped = o.optBoolean("skipped"),
            sample = o.optBoolean("sample"),
            coach = o.optBoolean("coach")
        )
    }

    fun save(account: String?, state: FirstDayState) {
        account ?: return
        val o = JSONObject()
            .put("eligible", state.eligible ?: JSONObject.NULL)
            .put("useCase", state.useCase?.name ?: JSONObject.NULL)
            .put("skipped", state.skipped)
            .put("sample", state.sample)
            .put("coach", state.coach)
        prefs.edit().putString(account, o.toString()).apply()
    }
}
