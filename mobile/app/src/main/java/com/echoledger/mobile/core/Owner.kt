package com.echoledger.mobile.core

import com.echoledger.mobile.data.LocalRecording
import kotlinx.serialization.Serializable

/**
 * Whose waiting recordings these are (since v1.5, docs/API.md "Workspaces, roles and privacy": a recording belongs to
 * the person who made it; the desktop app's rule, `owner.rs`). The phone remembers the account it signs in as
 * ([com.echoledger.mobile.data.AppSettings.account], kept after signing out). A recording made while that account is
 * the one here carries no owner of its own; when someone else signs in, every such recording is first stamped with the
 * account it was made under, so it never uploads into another person's library or to another server, and waits for
 * that account to sign in again.
 */
@Serializable
data class Owner(val server: String, val email: String? = null) {
    /**
     * What was made under this account may upload while [current] is signed in: the same server, and the same account
     * when this one's is known. A known account never uploads while the signed-in one is unknown.
     */
    fun mayUploadAs(current: Owner): Boolean = server.equals(current.server, ignoreCase = true) &&
        when {
            email == null -> true
            current.email == null -> false
            else -> email == current.email
        }

    /** The account as the app names it: the email, else the server's address. */
    fun label(): String = email ?: server.removePrefix("https://").removePrefix("http://")

    companion object {
        /**
         * Whoever holds a phone on which nobody has ever been signed in ([com.echoledger.mobile.data.AppSettings.reader]): what has
         * no account there is theirs, for nobody else can have made it ([mayRead]). No account of anybody, and never stored.
         */
        val NOBODY_YET = Owner("")

        fun of(server: String, email: String?): Owner =
            Owner(server.trim().trimEnd('/'), email?.trim()?.lowercase()?.takeIf { it.isNotEmpty() })

        /**
         * Whether [now] is surely the person of [before]: both accounts were read, and they are one (the desktop's rule,
         * `same_person`). For what only that person may read on this phone.
         */
        fun samePerson(before: Owner?, now: Owner?): Boolean = before?.email != null && now?.email != null && before.mayUploadAs(now)

        /** Whether a waiting recording (its [owner], null = the current account's) may upload while [current] is signed in. */
        fun mayUpload(owner: Owner?, current: Owner?): Boolean = owner == null || (current != null && owner.mayUploadAs(current))

        /**
         * Whether [reader], the person signed in on this phone (null: nobody is; before the first sign-in [NOBODY_YET]), may read the
         * words of a recording that waits on it (its [owner], as in [mayUpload]): only of their own. Of one known by its server alone
         * nobody can tell whose it is. The computer's rule (`may_read`); it shows nothing but the sign-in page before the first one.
         */
        fun mayRead(owner: Owner?, reader: Owner?): Boolean = reader != null && sure(owner) && mayUpload(owner, reader)

        /** The Record tab's line for recordings that wait for another account. */
        fun waitingLine(count: Int, owner: Owner): String {
            val what = if (count == 1) "1 recording waits" else "$count recordings wait"
            return "$what for ${owner.label()}: sign in as that account to send them. They stay on this phone until then."
        }

        /** The question before discarding recordings that wait for another account. */
        fun discardTitle(count: Int): String = if (count == 1) "Discard this recording?" else "Discard these $count recordings?"

        fun discardLine(owner: Owner): String =
            "They were made under ${owner.label()} and were never sent. Discarded, they are deleted from this phone for good."

        /** The account a waiting recording waits for, when it is not the one signed in now; null when it may upload. */
        fun heldFor(owner: Owner?, current: Owner?): Owner? = owner?.takeUnless { mayUpload(it, current) }

        /**
         * A sign-in as [next] after [previous]: when it is someone else, the recordings without an owner are stamped
         * with [previous] (they were made under it). Returns only the recordings that changed.
         */
        fun stamp(recordings: List<LocalRecording>, previous: Owner?, next: Owner): List<LocalRecording> {
            if (previous == null || previous.mayUploadAs(next)) return emptyList()
            return recordings.filter { it.owner == null }.map { it.copy(owner = previous) }
        }

        /**
         * The same sign-in when [previous] is known by its server alone, so that nobody can say whether [next] is someone
         * else: a recording that has a project is stamped with [previous] and goes only with that project ([sure]). One
         * without goes on as before, and so does one with only a file picked for its call: that file is looked at again
         * with each try. Returns only the recordings that changed.
         */
        fun stampUnsure(recordings: List<LocalRecording>, previous: Owner?, next: Owner): List<LocalRecording> {
            if (previous == null || sure(previous) || !previous.mayUploadAs(next)) return emptyList()
            return recordings.filter { it.owner == null && it.clientId != null }.map { it.copy(owner = previous) }
        }

        /**
         * The owner of a recording no sign-in could stamp (it was running, being saved, or left by a closed app): the
         * account it was [made] under, when it waits for that one ([heldFor]). One known by its server alone stays as well
         * when the recording is [inProject] and there may have been a [newSignIn] since, by the rule of [stampUnsure].
         */
        fun keptFor(made: Owner?, current: Owner?, inProject: Boolean, newSignIn: Boolean): Owner? =
            heldFor(made, current) ?: made?.takeIf { newSignIn && inProject && !sure(it) }

        /** Whether it is known whose a recording is: the current account's (no [owner]), or one known by its email. */
        fun sure(owner: Owner?): Boolean = owner == null || owner.email != null
    }
}
