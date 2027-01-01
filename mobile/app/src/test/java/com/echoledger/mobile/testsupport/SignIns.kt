package com.echoledger.mobile.testsupport

import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.calls.MissedRecordingStore
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.core.PairingPayload
import com.echoledger.mobile.data.SecretCipher
import com.echoledger.mobile.data.SettingsStore
import com.echoledger.mobile.recording.UnfinishedRecordings
import com.echoledger.mobile.ui.MainViewModel
import kotlinx.coroutines.runBlocking

/**
 * Signs in as [email] with [token], in the order of the sign-in screens (`MainViewModel.finishSignIn`): counted as the key
 * before it goes, the stored recordings of the account before it marked as that account's, known by its email, and only
 * then its key saved, and counted again. Returns the account.
 */
suspend fun EchoLedgerApp.signInLocally(server: FakeServer, email: String, token: String = "7|eld_testtoken"): Owner {
    val previous = UnfinishedRecordings.account(graph.settings.current())
    val next = Owner.of(server.baseUrl, email)
    fun mark() = Owner.stamp(graph.recordings.all(), previous, next).forEach { graph.recordings.save(it) }
    graph.settings.dropToken { it.copy(signIns = it.signIns + 1) }
    graph.invalidateApi()
    mark()
    MissedRecordingStore.stamp(this, previous, next)
    graph.settings.dropToken { it.copy(account = next) }
    mark()
    pairLocally(server, token)
    graph.settings.update { it.copy(signIns = it.signIns + 1) }
    return next
}

/**
 * While [act] runs, [before] hears what the phone's key store is asked to encrypt, and may refuse it (throw), as a broken key
 * store does.
 */
fun EchoLedgerApp.whileItKeeps(before: (String) -> Unit, act: () -> Unit) {
    val field = SettingsStore::class.java.getDeclaredField("cipher").apply { isAccessible = true }
    val whole = field.get(graph.settings) as SecretCipher
    val watched = object : SecretCipher by whole {
        override fun encrypt(plain: ByteArray, context: ByteArray): ByteArray {
            before(String(plain))
            return whole.encrypt(plain, context)
        }
    }
    field.set(graph.settings, watched)
    try {
        act()
    } finally {
        field.set(graph.settings, whole)
    }
}

/** While [act] runs, [before] hears that the phone's key store is asked for something it keeps, such as the key. */
fun EchoLedgerApp.whileItReads(before: () -> Unit, act: () -> Unit) {
    val field = SettingsStore::class.java.getDeclaredField("cipher").apply { isAccessible = true }
    val whole = field.get(graph.settings) as SecretCipher
    val watched = object : SecretCipher by whole {
        override fun decrypt(cipher: ByteArray, context: ByteArray): ByteArray {
            before()
            return whole.decrypt(cipher, context)
        }
    }
    field.set(graph.settings, watched)
    try {
        act()
    } finally {
        field.set(graph.settings, whole)
    }
}

/** Somebody is signed in, and what is drawn outside the app's pages (the card after a call, notices) knows it. */
fun EchoLedgerApp.somebodyIsHere(server: FakeServer) {
    runBlocking { pairLocally(server) }
    pumpUntil("somebody to be signed in") { graph.liveSettings.value?.paired != false }
}

/** Signs out, as the account page does. The recordings on the phone stay. */
suspend fun EchoLedgerApp.signOutLocally() {
    graph.settings.clearPairing()
    graph.invalidateApi()
}

/**
 * A sign-in from the app's own screens with [token], up to the moment the server is asked whose account it is. [email] is
 * typed, or ([typed] false, a pairing) only in the server's answer, which waits for [answer].
 */
fun MainViewModel.signInUntilRead(server: FakeServer, answer: FakeServer.Hold, email: String, token: String, typed: Boolean = true) {
    val registered = FakeServer.json(201, ServerFixtures.registerResponse(token = token))
    server.on("POST", "/api/auth/password|/api/devices/register", registered)
    server.on("GET", "/api/account") {
        answer.await(20)
        FakeServer.json(200, """{"email":"$email"}""")
    }
    if (typed) {
        signIn(server.baseUrl, email, "pw", null, "Phone")
    } else {
        pairWith(PairingPayload(server.baseUrl, "TEST2345", emptyList()), "Phone")
    }
    pumpUntil("the server to be asked whose account it is") { server.requestsTo("GET", "/api/account").isNotEmpty() }
}
