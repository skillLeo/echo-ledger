package com.echoledger.mobile.ui.v2.shell

import com.echoledger.mobile.data.AppSettings
import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.data.SettingsStore
import com.echoledger.mobile.data.SidebarDto
import com.echoledger.mobile.net.ApiClient
import com.echoledger.mobile.net.ApiException
import java.util.concurrent.atomic.AtomicLong
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/**
 * The phone's bottom bar as the person arranges it (docs/API.md "Customizing the sidebar", contract 2.0.0-cg, behind
 * `sidebar_custom`): 1 to 4 tabs in their order, from the ids the phone has a tab for, then More for the rest; the
 * Record button stays in the middle. It is kept for the person on the server (`phone_tabs`), so it follows them to a
 * new phone, and it never changes the computer's sidebar. With the flag off the bar is as before.
 */
object BottomBar {
    const val FLAG = "sidebar_custom"

    /** The most tabs on the bar, two at each side of Record; the rest are under More (the top bars' dots). */
    const val MAX = 4

    /** Settings › Bottom bar's page id (opened from Appearance and from More's Edit bottom bar). */
    const val PAGE = "bottom_bar"

    /**
     * The ids this phone has a tab for, in the order More lists them. The contract's `coach` has no page of its own
     * here (Call Assistant is on the Assistant tab), so it is skipped like any id the phone doesn't know.
     */
    val IDS = listOf("library", "projects", "live", "ask", "activity")

    /** The bar as it is today, and the server's default tabs. */
    val DEFAULT = listOf("library", "projects", "live", "ask")

    /** Whether the person arranges the bar (the flag on for them). */
    fun on(flags: UiFlags): Boolean = flags.isOn(FLAG)

    /** The tabs to draw (pure): [kept]'s ids that the phone has, each once, at most [MAX]; none of them: the default. */
    fun tabs(kept: List<String>?): List<String> = kept.orEmpty().filter { it in IDS }.distinct().take(MAX).ifEmpty { DEFAULT }

    /** What More lists (pure): the ids not on the bar, in [IDS]' order. */
    fun more(tabs: List<String>): List<String> = IDS.filter { it !in tabs }

    /** [tabs] with the tab at [from] moved to [to] (pure); an index out of range changes nothing. */
    fun moved(tabs: List<String>, from: Int, to: Int): List<String> {
        if (from !in tabs.indices || to !in tabs.indices || from == to) return tabs
        return tabs.toMutableList().apply { add(to, removeAt(from)) }
    }

    /** [tabs] with [id] added at the end (pure): never past [MAX], never twice, only an id the phone has. */
    fun added(tabs: List<String>, id: String): List<String> = if (id in tabs || tabs.size >= MAX || id !in IDS) tabs else tabs + id

    /** [tabs] without [id] (pure): the last tab stays, so the bar always has one. */
    fun removed(tabs: List<String>, id: String): List<String> = if (tabs.size <= 1) tabs else tabs - id

    /** Whether Reset to default has anything to do. */
    fun isDefault(tabs: List<String>): Boolean = tabs == DEFAULT

    /**
     * [chosen] with the ids of [kept] (the account's tabs) this phone has no tab for, a later app's, each back in its
     * place while there is room (pure): an older phone never takes them off the account. The person's own tabs come
     * first, so with four of them none is kept.
     */
    fun withUnknown(chosen: List<String>, kept: List<String>?): List<String> {
        val out = chosen.toMutableList()
        kept.orEmpty().forEachIndexed { at, id ->
            if (id !in IDS && id !in out && out.size < MAX) out.add(minOf(at, out.size), id)
        }
        return out
    }
}

/**
 * Keeps the bar's tabs in step with the account's: read after each config whose sidebar `version` the phone doesn't
 * hold, kept here at once when the person changes them and sent as one `PUT` (sent again after the next config read
 * when it failed). The flag off forgets them, so the bar is the default one again.
 *
 * One exchange with the server at a time ([lock]), and always the latest choice: the server keeps the last `PUT` it
 * gets, so a choice is sent only after the answer to the one before, and no answer lands after a later one's. A
 * `version` is only compared for being another one, never for being higher: a server put back from a backup counts anew.
 */
object BottomBarSync {
    private val lock = Mutex()
    private val tickets = AtomicLong(0)

    /** The last choice drawn ([nextTicket]'s number); only read and written inside the store's update, one at a time. */
    private var drawn = 0L

    /**
     * A number for a choice, taken where the person makes it (on the main thread), so that of two quick choices the
     * later one wins even when the earlier one reaches the store last.
     */
    fun nextTicket(): Long = tickets.incrementAndGet()

    /**
     * After `GET /api/config`. [readFor] is the sign-in the config was read for ([AppSettings.signIns]): one that lands
     * after another sign-in (or a sign-out) is the last account's, and is left alone.
     */
    suspend fun follow(store: SettingsStore, api: ApiClient, config: ServerConfig, readFor: Long? = null) {
        val local = store.current()
        val signIn = local.signIns
        if (readFor != null && signIn != readFor) return
        if (config.uiFlags[BottomBar.FLAG] != true) {
            if (local.phoneTabs != null || local.phoneTabsPending != null || local.sidebarVersion != null) {
                store.update {
                    if (it.signIns == signIn) it.copy(phoneTabs = null, phoneTabsPending = null, sidebarVersion = null) else it
                }
            }
            return
        }
        lock.withLock {
            val now = store.current()
            if (now.signIns != signIn) return
            if (now.phoneTabsPending != null) {
                sendLatest(store, api, signIn)
            } else if (now.phoneTabs == null || config.sidebar?.version != now.sidebarVersion) {
                read(api)?.let { keep(store, it, signIn) }
            }
        }
    }

    /**
     * The person chose [tabs] (Settings › Bottom bar): drawn at once, then sent. Ids of the account's tabs this phone has
     * no tab for (a later app's) stay, each in its place while there is room ([BottomBar.withUnknown]).
     */
    suspend fun choose(store: SettingsStore, api: ApiClient?, tabs: List<String>, ticket: Long = nextTicket()) {
        var signIn: Long? = null
        store.update {
            if (ticket < drawn) return@update it
            drawn = ticket
            signIn = it.signIns
            val kept = BottomBar.withUnknown(tabs, it.phoneTabs)
            it.copy(phoneTabs = kept, phoneTabsPending = kept)
        }
        val chosenFor = signIn ?: return
        if (api != null) lock.withLock { sendLatest(store, api, chosenFor) }
    }

    private suspend fun read(api: ApiClient): SidebarDto? = try {
        api.sidebar()
    } catch (e: CancellationException) {
        throw e
    } catch (e: Exception) {
        null
    }

    /**
     * Sends the choice waiting now (none: it went with an earlier send), for [signIn] only. The answer is kept unless the
     * person chose again meanwhile (that choice is sent next). A choice the server refuses (a 4xx other than 401, 408
     * and 429) never goes again: it stops waiting and the account's tabs are read again.
     */
    private suspend fun sendLatest(store: SettingsStore, api: ApiClient, signIn: Long) {
        val now = store.current()
        val tabs = now.phoneTabsPending ?: return
        if (now.signIns != signIn) return
        val answer = try {
            api.setPhoneTabs(tabs)
        } catch (e: CancellationException) {
            throw e
        } catch (e: ApiException) {
            if (e.status in 400..499 && e.status !in RETRIED) refused(store, api, tabs, signIn)
            return
        } catch (e: Exception) {
            return
        }
        store.update { if (it.signIns == signIn && it.phoneTabsPending == tabs) kept(it, answer) else it }
    }

    private suspend fun refused(store: SettingsStore, api: ApiClient, tabs: List<String>, signIn: Long) {
        store.update {
            if (it.signIns == signIn && it.phoneTabsPending == tabs) it.copy(phoneTabsPending = null, sidebarVersion = null) else it
        }
        read(api)?.let { keep(store, it, signIn) }
    }

    private suspend fun keep(store: SettingsStore, answer: SidebarDto, signIn: Long) {
        store.update { if (it.signIns == signIn && it.phoneTabsPending == null) kept(it, answer) else it }
    }

    private fun kept(settings: AppSettings, answer: SidebarDto) =
        settings.copy(phoneTabs = answer.phoneTabs.ifEmpty { null }, phoneTabsPending = null, sidebarVersion = answer.version)

    /** Answers worth sending again: not signed in (sign-in follows), timed out, too many at once. */
    private val RETRIED = setOf(401, 408, 429)
}
