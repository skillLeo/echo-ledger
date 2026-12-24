package com.echoledger.mobile.reports

import io.sentry.Hint
import io.sentry.SentryEvent
import io.sentry.protocol.App
import io.sentry.protocol.Device
import io.sentry.protocol.OperatingSystem
import io.sentry.protocol.SentryStackTrace

/**
 * What an error report keeps (docs/runbooks/MONITORING.md, the relay's rules): the kind of error and where in our code
 * (types and stacks), the release, the phone's maker, model and Android version, and the app's version. Never an
 * error's text (it can quote a transcript, a name, an address or a number), a message, the user, a request, breadcrumbs,
 * tags, extra data, the device's name or ids, the time zone or language, nor any attachment (screenshot, view hierarchy,
 * thread dump, tombstone). What little text stays (thread names) loses emails, phone numbers, addresses and links.
 */
object ErrorScrub {
    /** Strips an event to what may leave the phone; the same event, changed. */
    fun event(event: SentryEvent, hint: Hint? = null): SentryEvent {
        hint?.let(::attachments)
        event.message = null
        event.user = null
        event.request = null
        event.serverName = null
        event.setBreadcrumbs(null)
        event.setExtras(null)
        event.setTags(null)
        event.setModules(null)
        event.setUnknown(null)
        event.transaction = event.transaction?.let(::text)
        event.exceptions?.forEach { e ->
            // A Throwable's message is free text ("Unexpected char in 'Ali Khan'…"): its type and stack say enough.
            e.value = null
            e.setUnknown(null)
            e.mechanism?.let { m ->
                m.description = null
                m.helpLink = null
                m.setData(null)
                m.setMeta(null)
                m.setUnknown(null)
            }
            e.stacktrace?.let(::stack)
        }
        event.threads?.forEach { t ->
            t.name = t.name?.let(::text)
            t.setHeldLocks(null)
            t.setUnknown(null)
            t.stacktrace?.let(::stack)
        }
        contexts(event)
        return event
    }

    /** No screenshot, view hierarchy, thread dump, tombstone or other file goes with a report. */
    fun attachments(hint: Hint) {
        hint.clearAttachments()
        hint.setScreenshot(null)
        hint.setViewHierarchy(null)
        hint.setThreadDump(null)
        hint.setTombstone(null)
    }

    /** A frame keeps where it is (function, module, file, line), never values, source lines or addresses. */
    private fun stack(trace: SentryStackTrace) {
        trace.setRegisters(null)
        trace.setUnknown(null)
        trace.frames?.forEach { f ->
            f.setVars(null)
            f.setPreContext(null)
            f.setPostContext(null)
            f.setContextLine(null)
            f.setLock(null)
            f.setUnknown(null)
        }
    }

    /** Only the app, device, OS and runtime contexts, each with only the fields named here. */
    private fun contexts(event: SentryEvent) {
        val contexts = event.contexts
        val app = contexts.app
        val device = contexts.device
        val os = contexts.operatingSystem
        val runtime = contexts.runtime
        contexts.clear()
        app?.let {
            contexts.setApp(
                App().apply {
                    appIdentifier = it.appIdentifier
                    appName = it.appName
                    appVersion = it.appVersion
                    appBuild = it.appBuild
                    buildType = it.buildType
                    inForeground = it.inForeground
                    startType = it.startType
                }
            )
        }
        device?.let {
            contexts.setDevice(
                Device().apply {
                    manufacturer = it.manufacturer
                    brand = it.brand
                    family = it.family
                    model = it.model
                    modelId = it.modelId
                    archs = it.archs
                    setSimulator(it.isSimulator())
                    setLowMemory(it.isLowMemory())
                    memorySize = it.memorySize
                    orientation = it.orientation
                }
            )
        }
        os?.let {
            contexts.setOperatingSystem(
                OperatingSystem().apply {
                    name = it.name
                    version = it.version
                    build = it.build
                    setRooted(it.isRooted())
                }
            )
        }
        runtime?.let { contexts.setRuntime(it) }
    }

    private val email = Regex("[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\\.[A-Za-z]{2,}")
    private val link = Regex("(?i)\\b(?:https?|wss?)://[^\\s\"'<>]+")
    private val ipv4 = Regex("\\b(?:\\d{1,3}\\.){3}\\d{1,3}\\b")

    /** IPv6, full or with "::"; a clock time ("12:30:45") has too few colons and no "::". */
    private val ipv6 = Regex("(?<![0-9A-Za-z:])[0-9A-Fa-f]{0,4}(?::[0-9A-Fa-f]{0,4}){2,7}(?![0-9A-Za-z:])")

    /** A link's scheme and host, without a user or password before the host. */
    private val origin = Regex("(?i)^((?:https?|wss?)://)(?:[^/?#\\s@]*@)?([^/?#\\s]+)")

    /** A phone number: 7 or more characters of digits, spaces, dots, dashes or brackets, maybe after + or "(". */
    private val phone = Regex("(?:\\+|\\()?\\d[\\d\\s().-]{5,}\\d")

    /**
     * Text that stays (thread names) without emails, links (a link keeps its scheme and host only), internet addresses
     * or phone numbers.
     */
    fun text(value: String): String = value
        // Links first, so a user and password before the host go with the rest of the link.
        .replace(link) { m -> origin.find(m.value)?.let { "${it.groupValues[1]}${it.groupValues[2]}/…" } ?: "[link]" }
        .replace(email, "[email]")
        .replace(ipv4, "[ip]")
        .replace(ipv6) { m -> if (m.value.count { it == ':' } >= 3 || "::" in m.value) "[ip]" else m.value }
        .replace(phone, "[number]")
}
