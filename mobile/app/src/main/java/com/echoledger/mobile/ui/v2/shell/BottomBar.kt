package com.echoledger.mobile.ui.v2.shell

import com.echoledger.mobile.data.ServerConfig
import com.echoledger.mobile.data.SettingsStore
import com.echoledger.mobile.data.SidebarDto
import com.echoledger.mobile.net.ApiClient
import kotlinx.coroutines.CancellationException

/**
 * The phone's bottom bar as the person arranges it (docs/API.md "Customizing the sidebar", contract 2.0.0-cg, behind
 * `sidebar_custom`): 1 to 4 tabs in their order, from the ids the phone has a tab for, then More for the rest; the
 * Record button stays in the middle. It is kept for the person on the server (`phone_tabs`), so it follows them to a
 * new phone, and it never changes the computer's sidebar. With the flag off the bar is as before.
 */
object BottomBar {
    const val FLAG = "sidebar_custom"

    /** The most tabs on the bar; More comes after them. */
    const val MAX = 4

    /** More's key among the bar's destinations. */
    const val MORE = "more"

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
     * Whether More carries Activity's number (pure): while neither Activity nor Library (whose header has the bell) is
     * on the bar, so the number is never shown twice and never lost.
     */
    fun moreCounts(tabs: List<String>): Boolean = "activity" !in tabs && "library" !in tabs
}

/**
 * Keeps the bar's tabs in step with the account's: read after each config whose sidebar `version` the phone doesn't
 * hold, kept here at once when the person changes them and sent as one `PUT` (sent again after the next config read
 * when it failed). The flag off forgets them, so the bar is the default one again.
 */
object BottomBarSync {
    /** After `GET /api/config`. */
    suspend fun follow(store: SettingsStore, api: ApiClient, config: ServerConfig) {
        val local = store.current()
        val signIn = local.signIns
        if (config.uiFlags[BottomBar.FLAG] != true) {
            if (local.phoneTabs != null || local.phoneTabsPending != null || local.sidebarVersion != null) {
                store.update { it.copy(phoneTabs = null, phoneTabsPending = null, sidebarVersion = null) }
            }
            return
        }
        val pending = local.phoneTabsPending
        if (pending != null) {
            send(store, api, pending, signIn)
        } else if (local.phoneTabs == null || config.sidebar?.version != local.sidebarVersion) {
            read(api)?.let { keep(store, it, signIn) }
        }
    }

    /** The person chose [tabs] (Settings › Bottom bar): drawn at once, then sent. */
    suspend fun choose(store: SettingsStore, api: ApiClient?, tabs: List<String>) {
        var signIn = 0L
        store.update {
            signIn = it.signIns
            it.copy(phoneTabs = tabs, phoneTabsPending = tabs)
        }
        if (api != null) send(store, api, tabs, signIn)
    }

    private suspend fun read(api: ApiClient): SidebarDto? = try {
        api.sidebar()
    } catch (e: CancellationException) {
        throw e
    } catch (e: Exception) {
        null
    }

    /**
     * The server's answer to [tabs]: kept unless the person chose again meanwhile (that choice is sent next), and only
     * for the sign-in it was sent for ([signIn]: an answer that lands after another sign-in is dropped).
     */
    private suspend fun send(store: SettingsStore, api: ApiClient, tabs: List<String>, signIn: Long) {
        val answer = try {
            api.setPhoneTabs(tabs)
        } catch (e: CancellationException) {
            throw e
        } catch (e: Exception) {
            return
        }
        store.update { if (it.signIns == signIn && it.phoneTabsPending == tabs) kept(it, answer) else it }
    }

    private suspend fun keep(store: SettingsStore, answer: SidebarDto, signIn: Long) {
        store.update { if (it.signIns == signIn && it.phoneTabsPending == null) kept(it, answer) else it }
    }

    private fun kept(settings: com.echoledger.mobile.data.AppSettings, answer: SidebarDto) =
        settings.copy(phoneTabs = answer.phoneTabs.ifEmpty { null }, phoneTabsPending = null, sidebarVersion = answer.version)
}
