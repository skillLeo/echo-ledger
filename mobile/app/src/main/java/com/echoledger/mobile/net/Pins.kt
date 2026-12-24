package com.echoledger.mobile.net

import okhttp3.CertificatePinner
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull

/**
 * SPKI pin handling (pure parsing unit-tested). Pins arrive at pairing as "sha256/<base64>" (current + backup) and
 * apply only to the EchoLedger server host; provider WebSockets use normal certificate validation.
 */
object Pins {
    private val PIN = Regex("^sha256/[A-Za-z0-9+/]{43}=$")

    fun normalize(pins: List<String>): List<String> = pins.map { it.trim() }.filter { PIN.matches(it) }.distinct()

    /**
     * The pins to keep once the server's config named [server] (`pins`, the list the console keeps and the pairing QR
     * carries), read over the pinned connection: an empty list ends pinning (the server stopped pinning, before a move
     * behind a CDN), a set with a readable pin replaces [current] (a rotation), and a list with no readable pin keeps
     * [current] (a mistyped list never drops the protection), as does an answer with no list at all (absent or null).
     */
    fun fromServer(current: List<String>, server: List<String>?): List<String> = when {
        server == null -> current
        server.isEmpty() -> emptyList()
        normalize(server).isEmpty() -> current
        else -> server
    }

    fun pinnerFor(baseUrl: String, pins: List<String>): CertificatePinner? {
        val host = baseUrl.toHttpUrlOrNull()?.host ?: return null
        val valid = normalize(pins)
        if (valid.isEmpty()) return null
        return CertificatePinner.Builder().apply { valid.forEach { add(host, it) } }.build()
    }

    /** A plain-http address on this computer or the emulator's host: debug builds only (release builds drop it). */
    fun isLocalDev(baseUrl: String): Boolean {
        if (!com.echoledger.mobile.BuildConfig.DEBUG) return false
        val url = baseUrl.toHttpUrlOrNull() ?: return false
        return !url.isHttps && url.host in setOf("10.0.2.2", "localhost", "127.0.0.1")
    }
}
