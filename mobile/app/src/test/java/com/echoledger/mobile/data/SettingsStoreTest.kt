package com.echoledger.mobile.data

import android.util.Base64
import androidx.datastore.preferences.core.stringPreferencesKey
import app.cash.turbine.test
import com.echoledger.mobile.account.SignOuts
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.testsupport.AesGcmSecretCipher
import com.echoledger.mobile.testsupport.AppTest
import com.echoledger.mobile.testsupport.rawSettingsValue
import com.echoledger.mobile.testsupport.settingsDataStoreEdit
import com.echoledger.mobile.testsupport.waitFor
import com.echoledger.mobile.util.AppClock
import java.io.File
import java.time.Duration
import java.time.Instant
import java.time.ZoneOffset
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.awaitAll
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/** Non-secret settings in DataStore and the encrypted device token, under Robolectric. */
class SettingsStoreTest : AppTest() {
    private val store get() = app.graph.settings

    private suspend fun plantRaw(name: String, value: String) = app.settingsDataStoreEdit { it[stringPreferencesKey(name)] = value }

    // ---- defaults and persistence -----------------------------------------------------------------------------------

    @Test
    fun `a fresh install has the documented defaults and no token`() = runBlocking {
        val settings = store.current()

        assertEquals(AppSettings(settingsWhole = true), settings)
        assertFalse(settings.paired)
        assertNull(settings.serverUrl)
        assertNull(settings.deviceId)
        assertTrue(settings.pins.isEmpty())
        assertTrue("captions are on by default", settings.captionsEnabled)
        assertFalse("auto-record is never armed by default", settings.autoRecordArmed)
        assertFalse("consent must be given explicitly", settings.consentAcknowledged)
        assertFalse("the app lock is opt-in", settings.appLockEnabled)
        assertEquals("voice_communication", settings.micSource)
        assertNull(store.token())
    }

    /** Who may read the recordings that wait here: before the first sign-in whoever holds the phone, after the last sign-out nobody. */
    @Test
    fun `only a phone that surely never had an account is read by whoever holds it`() = runBlocking {
        assertNull("the defaults that stand in until the settings are read", AppSettings().reader)
        assertEquals("a new phone", Owner.NOBODY_YET, store.current().reader)
        store.update { it.copy(captionsEnabled = false) }
        assertEquals("with settings of its own", Owner.NOBODY_YET, SettingsStore(app, AesGcmSecretCipher()).current().reader)

        store.saveToken("1|eld_first") { it.copy(serverUrl = "https://a.example.com", deviceId = "d", signIns = 1) }
        assertEquals("the account was not read yet", Owner("https://a.example.com"), store.current().reader)
        store.clearPairing()
        assertNull("signed out again", store.current().reader)
    }

    @Test
    fun `what older versions stored tells whether there was an account, and what nobody can read tells nothing`() = runBlocking {
        val signedOut = """{"serverUrl":"https://a.example.com","captionsEnabled":false}"""
        val kept = mapOf(
            """{"captionsEnabled":false,"onboardingDone":true}""" to Owner.NOBODY_YET,
            signedOut to null,
            """{"account":{"server":"https://a.example.com","email":"owner@example.test"}}""" to null,
            """{"signIns":2}""" to null,
            """{"captionsEnabled":"not a switch"}""" to null,
            "no settings at all" to null
        )
        for ((raw, reader) in kept) {
            plantRaw("settings_json", raw)
            assertEquals(raw, reader, store.current().reader)
            store.update { it.copy(quietHours = true) }
            assertEquals("$raw, and after the next change", reader, store.current().reader)
        }
    }

    @Test
    fun `a phone paired before the wizard existed counts as set up and a new one does not`() = runBlocking {
        plantRaw("settings_json", """{"serverUrl":"https://ledger.example.com","deviceId":"01JDEVICE"}""")
        assertTrue(store.current().onboardingDone)

        plantRaw("settings_json", """{"captionsEnabled":false}""")
        assertFalse("not paired: the wizard still has to run", store.current().onboardingDone)
    }

    @Test
    fun `an explicit wizard flag is never overridden by the pairing`() = runBlocking {
        store.update { it.copy(serverUrl = "https://ledger.example.com", deviceId = "01JDEVICE", onboardingDone = false) }
        assertFalse("paired in the middle of the wizard", store.current().onboardingDone)

        store.update { it.copy(onboardingDone = true) }
        assertTrue(store.current().onboardingDone)
        store.clearPairing()
        assertTrue("unpairing never brings the wizard back", store.current().onboardingDone)
    }

    @Test
    fun `updates persist every field and are visible to a second store on the same file`() = runBlocking {
        store.update {
            it.copy(
                serverUrl = "https://ledger.example.com",
                pins = listOf("sha256/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="),
                deviceId = "01JDEVICE",
                deviceName = "Pixel 9",
                autoRecordArmed = true,
                captionsEnabled = false,
                consentAcknowledged = true,
                clientId = "01JCLIENT",
                micSource = "mic",
                appLockEnabled = true
            )
        }

        val again = SettingsStore(app, AesGcmSecretCipher()).current()
        assertEquals("https://ledger.example.com", again.serverUrl)
        assertEquals(listOf("sha256/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="), again.pins)
        assertEquals("01JDEVICE", again.deviceId)
        assertEquals("Pixel 9", again.deviceName)
        assertTrue(again.autoRecordArmed)
        assertFalse(again.captionsEnabled)
        assertTrue(again.consentAcknowledged)
        assertEquals("01JCLIENT", again.clientId)
        assertEquals("mic", again.micSource)
        assertTrue(again.appLockEnabled)
        assertTrue(again.paired)
    }

    @Test
    fun `the app lock flag can be switched on and off and nothing else changes`() = runBlocking {
        store.update { it.copy(captionsEnabled = false) }

        store.update { it.copy(appLockEnabled = true) }
        assertTrue(store.current().appLockEnabled)
        assertFalse(store.current().captionsEnabled)

        store.update { it.copy(appLockEnabled = false) }
        assertFalse(store.current().appLockEnabled)
        assertFalse(store.current().captionsEnabled)
    }

    @Test
    fun `a device counts as paired only with both a server address and a device id`() = runBlocking {
        store.update { it.copy(serverUrl = "https://a.example.com") }
        assertFalse(store.current().paired)
        store.update { it.copy(serverUrl = null, deviceId = "01JDEVICE") }
        assertFalse(store.current().paired)
        store.update { it.copy(serverUrl = "https://a.example.com") }
        assertTrue(store.current().paired)
    }

    @Test
    fun `the settings flow emits the new value after each update`() = runBlocking {
        store.settings.test {
            assertEquals(AppSettings(settingsWhole = true), awaitItem())
            store.update { it.copy(appLockEnabled = true) }
            assertTrue(awaitItem().appLockEnabled)
            store.update { it.copy(micSource = "mic") }
            assertEquals("mic", awaitItem().micSource)
            cancelAndIgnoreRemainingEvents()
        }
    }

    @Test
    fun `concurrent updates are serialized and none is lost`() = runBlocking {
        (1..40).map { n -> async { store.update { it.copy(pins = it.pins + "pin-$n") } } }.awaitAll()

        val pins = store.current().pins
        assertEquals(40, pins.size)
        assertEquals((1..40).map { "pin-$it" }.toSet(), pins.toSet())
    }

    // ---- token ---------------------------------------------------------------------------------------------------------

    @Test
    fun `a token survives a round trip but is never stored as plain text`() = runBlocking {
        val token = "7|eld_0123456789abcdefABCDEF"

        store.saveToken(token)

        assertEquals(token, store.token())
        val raw = app.rawSettingsValue("device_token_enc")
        assertNotNull(raw)
        assertFalse("the stored value must not contain the token", raw!!.contains(token) || raw.contains("eld_"))
        val bytes = Base64.decode(raw, Base64.NO_WRAP)
        assertFalse(String(bytes, Charsets.ISO_8859_1).contains("eld_"))
    }

    @Test
    fun `the stored token is bound to its purpose through the associated data`() = runBlocking {
        val cipher = AesGcmSecretCipher()
        val bound = SettingsStore(app, cipher)
        bound.saveToken("7|eld_secret")

        val raw = Base64.decode(app.rawSettingsValue("device_token_enc"), Base64.NO_WRAP)

        assertEquals("7|eld_secret", String(cipher.decrypt(raw, "echoledger.device_token".toByteArray())))
        val rejected = assertThrows(Exception::class.java) { cipher.decrypt(raw, "echoledger.library".toByteArray()) }
        assertNotNull(rejected)
    }

    @Test
    fun `unusual tokens round trip intact`() = runBlocking {
        listOf("x", "7|" + "e".repeat(100_000), "7|tökén — 🔑", "line1\nline2").forEach {
            store.saveToken(it)
            assertEquals(it, store.token())
        }
    }

    @Test
    fun `saving a new token replaces the old one`() = runBlocking {
        store.saveToken("first")
        store.saveToken("second")
        assertEquals("second", store.token())
    }

    @Test
    fun `a token comes with the server and the account it is for, and goes with its device`() = runBlocking {
        val ana = Owner.of("https://a.example.com", "ana@example.com")
        store.saveToken("1|ana") { it.copy(serverUrl = "https://a.example.com", deviceId = "d", account = ana) }

        val (signedIn, token) = store.withToken()
        assertEquals("1|ana", token)
        assertTrue(signedIn.paired)
        assertEquals(ana, signedIn.account)

        store.dropToken { it.copy(signIns = it.signIns + 1) }

        val (after, none) = store.withToken()
        assertNull(none)
        assertFalse("no token, no device", after.paired)
        assertEquals(1L, after.signIns)
        assertEquals("whose the recordings here are stays known", ana, after.account)
        assertNull("the token entry itself is removed", app.rawSettingsValue("device_token_enc"))
    }

    @Test
    fun `corrupt token data reads as no token rather than crashing`() = runBlocking {
        listOf("", "not base64 at all %%%", "AAAA", Base64.encodeToString(ByteArray(64) { it.toByte() }, Base64.NO_WRAP)).forEach {
            plantRaw("device_token_enc", it)
            assertNull("[$it]", store.token())
        }
    }

    @Test
    fun `a token sealed with a key that no longer exists reads as no token`() = runBlocking {
        store.saveToken("7|eld_secret")

        val rekeyed = SettingsStore(app, AesGcmSecretCipher())

        assertNull("keystore reset or restored backup", rekeyed.token())
    }

    @Test
    fun `clearing the pairing drops the token and device but keeps preferences and the server address`() = runBlocking {
        store.update {
            it.copy(
                serverUrl = "https://a.example.com",
                pins = listOf("p"),
                deviceId = "d",
                deviceName = "n",
                captionsEnabled = false,
                appLockEnabled = true,
                clientId = "c",
                recentSearches = listOf("salary")
            )
        }
        store.saveToken("7|eld_secret")

        store.clearPairing()

        val settings = store.current()
        assertNull(store.token())
        assertFalse(settings.paired)
        assertNull(settings.deviceId)
        assertNull(settings.deviceName)
        assertFalse("preferences survive unpairing", settings.captionsEnabled)
        assertTrue(settings.appLockEnabled)
        assertEquals("the words searched for do not", emptyList<String>(), settings.recentSearches)
        assertEquals("https://a.example.com", settings.serverUrl)
        assertNull("the token entry itself is removed", app.rawSettingsValue("device_token_enc"))
    }

    @Test
    fun `clearing the pairing of an unpaired phone is harmless`() = runBlocking {
        store.clearPairing()
        store.clearPairing()
        // Only the sign-in count moves on, at every sign-out: a read begun before it changes nothing after it.
        assertEquals(AppSettings(signIns = 2, settingsWhole = true), store.current())
    }

    @Test
    fun `an answer about a sign-in that is over signs nobody out`() = runBlocking {
        store.saveToken("1|eld_first") { it.copy(serverUrl = "https://a.example.com", deviceId = "d", signIns = 1) }
        store.saveToken("2|eld_second") { it.copy(signIns = 2, avatarColor = 3) }
        val here = store.current()
        val signOuts = SignOuts.signOuts.value

        assertFalse(store.clearPairing(signIn = 1))

        assertEquals("nothing changed", here, store.current())
        assertEquals("no page forgets what it shows", signOuts, SignOuts.signOuts.value)
        assertEquals("2|eld_second", store.token())
        assertTrue("its own does", store.clearPairing(signIn = 2))
        assertNull(store.token())
        assertEquals(3L, store.current().signIns)
        assertFalse("and once is enough", store.clearPairing(signIn = 2))
    }

    @Test
    fun `a sign-in that is being saved at that very moment stays`() = runBlocking {
        store.saveToken("1|eld_first") { it.copy(serverUrl = "https://a.example.com", deviceId = "d", signIns = 1) }
        val writing = CountDownLatch(1)
        val write = CountDownLatch(1)
        val next = async(Dispatchers.IO) {
            store.saveToken("2|eld_second") {
                writing.countDown()
                write.await(20, TimeUnit.SECONDS)
                it.copy(signIns = it.signIns + 1)
            }
        }
        assertTrue(writing.await(20, TimeUnit.SECONDS))
        val before = SignOuts.signOuts.value
        val over = async(Dispatchers.IO) { store.clearPairing(signIn = 1) }
        // It has looked, and the first sign-in was still the one here: its write waits for the one under way.
        waitFor("the sign-out to begin") { SignOuts.signOuts.value > before }
        write.countDown()
        next.await()

        assertFalse(over.await())
        assertEquals("2|eld_second", store.token())
        assertTrue(store.current().paired)
    }

    // ---- a sign-in that ended here is kept until its server has ended it too --------------------------------------------

    private val pin = "sha256/AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA="
    private val stored = "ended_sign_ins_enc"

    private suspend fun signedIn(key: String) =
        store.saveToken(key) { it.copy(serverUrl = "https://a.example.com", pins = listOf(pin), deviceId = "d") }

    private suspend fun signedOut(key: String) {
        signedIn(key)
        assertTrue(store.clearPairing(tellServer = true))
    }

    private suspend fun keys() = store.endedSignIns().map { it.key }

    /** Typed and the browser's: both end at the same moment, and the second one takes the place of the first. */
    @Test
    fun `a key that takes the place of another one leaves that one to be ended`() = runBlocking {
        signedIn("1|eld_first")
        store.saveToken("2|eld_second") { it.copy(serverUrl = "https://b.example.com", pins = emptyList()) }

        val ended = store.endedSignIns().single()
        assertEquals("with its own server and pins", listOf("https://a.example.com", listOf(pin)), listOf(ended.serverUrl, ended.pins))
        assertEquals("1|eld_first", ended.key)
        assertEquals("2|eld_second", store.token())
        signedIn("2|eld_second")
        assertEquals("the same key is not over", listOf("1|eld_first"), keys())
    }

    @Test
    fun `signing out is over at once, and the sign-in that ended is kept, never in the clear`() = runBlocking {
        val before = System.currentTimeMillis()

        signedOut("7|eld_secret")

        assertNull(store.token())
        assertFalse(store.current().paired)
        val ended = store.endedSignIns().single()
        assertEquals(listOf("https://a.example.com", listOf(pin), "7|eld_secret"), listOf(ended.serverUrl, ended.pins, ended.key))
        assertTrue("${ended.endedAt}", ended.endedAt in before..System.currentTimeMillis())
        val raw = app.rawSettingsValue(stored)!!
        val file = File(app.filesDir, "datastore/echoledger_settings.preferences_pb").readText(Charsets.ISO_8859_1)
        assertTrue("the file is the one it is kept in", file.contains(raw))
        listOf(raw, String(Base64.decode(raw, Base64.NO_WRAP), Charsets.ISO_8859_1), file, "$ended", "${listOf(ended)}").forEach {
            assertFalse(it, it.contains("eld_"))
        }
    }

    @Test
    fun `what is kept is bound to its purpose as the token is`() = runBlocking {
        val cipher = AesGcmSecretCipher()
        val bound = SettingsStore(app, cipher)
        bound.saveToken("7|eld_secret") { it.copy(serverUrl = "https://a.example.com", deviceId = "d") }
        bound.clearPairing(tellServer = true)

        val raw = Base64.decode(app.rawSettingsValue(stored), Base64.NO_WRAP)

        assertTrue(String(cipher.decrypt(raw, "echoledger.ended_sign_ins".toByteArray())).contains("7|eld_secret"))
        val rejected = assertThrows(Exception::class.java) { cipher.decrypt(raw, "echoledger.device_token".toByteArray()) }
        assertNotNull(rejected)
    }

    @Test
    fun `a sign-in its server has ended itself is not kept`() = runBlocking {
        signedIn("7|eld_secret")
        store.clearPairing()
        signedIn("8|eld_secret")
        store.clearPairing(signIn = store.current().signIns)

        assertNull(store.token())
        assertEquals(emptyList<EndedSignIn>(), store.endedSignIns())
        assertNull(app.rawSettingsValue(stored))
    }

    @Test
    fun `a sign-in in the place of another keeps the one before, with the server and the pins it had`() = runBlocking {
        signedIn("1|eld_first")

        // As the view model does it: the token goes, the recordings are marked, then the new one is saved.
        store.dropToken { it.copy(signIns = it.signIns + 1, serverUrl = "https://b.example.com", pins = emptyList()) }
        store.dropToken { it.copy(account = Owner.of("https://b.example.com", "other@example.test")) }
        store.saveToken("2|eld_second") { it.copy(deviceId = "e") }

        val ended = store.endedSignIns().single()
        assertEquals(listOf("https://a.example.com", listOf(pin), "1|eld_first"), listOf(ended.serverUrl, ended.pins, ended.key))
        assertEquals("2|eld_second", store.token())
    }

    @Test
    fun `the newest five are kept, and each key once`() = runBlocking {
        (1..7).forEach { signedOut("$it|eld_key") }
        assertEquals((3..7).map { "$it|eld_key" }, keys())

        signedOut("5|eld_key")
        assertEquals(listOf(3, 4, 6, 7, 5).map { "$it|eld_key" }, keys())
    }

    @Test
    fun `after ninety days a sign-in is forgotten, on the phone's storage too`() = runBlocking {
        val day = Instant.parse("2027-01-01T08:00:00Z")
        fun on(days: Long, ms: Long = 0) = AppClock.fix(day.plus(Duration.ofDays(days)).plusMillis(ms), ZoneOffset.UTC)
        try {
            on(0)
            signedOut("1|eld_first")
            on(30)
            signedOut("2|eld_second")
            on(90)
            assertEquals(listOf("1|eld_first", "2|eld_second"), keys())

            on(90, ms = 1)
            assertEquals(listOf("2|eld_second"), keys())
            on(0)
            assertEquals("it is gone, not only left out", listOf("2|eld_second"), keys())

            on(121)
            assertEquals(emptyList<String>(), keys())
            assertNull(app.rawSettingsValue(stored))
        } finally {
            AppClock.reset()
        }
    }

    @Test
    fun `signing out never fails for a key, a list or a keystore that can't be read`() = runBlocking {
        signedIn("1|eld_first")
        plantRaw("device_token_enc", "AAAA")
        assertTrue(store.clearPairing(tellServer = true))
        assertFalse(store.current().paired)
        assertNull(app.rawSettingsValue("device_token_enc"))
        assertEquals("an unreadable key is not kept", emptyList<String>(), keys())

        plantRaw(stored, "not base64 at all %%%")
        assertEquals(emptyList<String>(), keys())
        signedOut("2|eld_second")
        assertEquals("an unreadable list gives way", listOf("2|eld_second"), keys())

        val refusing = SettingsStore(app, AesGcmSecretCipher(onEncrypt = { check(String(it) == "echoledger.device_token") }))
        refusing.saveToken("3|eld_third") { it.copy(deviceId = "d") }
        assertTrue(refusing.clearPairing(tellServer = true))
        assertNull(refusing.token())
        assertFalse(refusing.current().paired)
    }

    @Test
    fun `what its server has ended goes alone, whatever ended meanwhile`() = runBlocking {
        signedOut("1|eld_first")
        val first = store.endedSignIns().single()
        signedOut("2|eld_second")

        store.forgetEnded(first)
        store.forgetEnded(first)
        assertEquals(listOf("2|eld_second"), keys())

        store.forgetEnded(store.endedSignIns().single())
        assertEquals(emptyList<String>(), keys())
        assertNull("nothing stays behind", app.rawSettingsValue(stored))
    }

    // ---- corrupt and foreign data --------------------------------------------------------------------------------------

    @Test
    fun `corrupt settings JSON falls back to the defaults and the next update repairs it`() = runBlocking {
        listOf("{not json", "", "[]", "null", "\"string\"", "{\"serverUrl\": 5}", "{\"pins\": \"x\"}").forEach {
            plantRaw("settings_json", it)
            assertEquals("[$it]", AppSettings(), store.current())
        }

        store.update { it.copy(captionsEnabled = false) }

        assertFalse(store.current().captionsEnabled)
        assertEquals(
            "the repaired value is valid JSON again",
            false,
            ApiJson.decodeFromString(AppSettings.serializer(), app.rawSettingsValue("settings_json")!!).captionsEnabled
        )
    }

    @Test
    fun `settings written by a newer version with extra fields are still read`() = runBlocking {
        plantRaw(
            "settings_json",
            """{"serverUrl":"https://a.example.com","deviceId":"d","futureFlag":true,"nested":{"a":[1]},"appLockEnabled":true}"""
        )

        val settings = store.current()

        assertEquals("https://a.example.com", settings.serverUrl)
        assertTrue(settings.appLockEnabled)
        assertTrue(settings.paired)
    }

    @Test
    fun `settings written by an older version without the newer fields use their defaults`() = runBlocking {
        plantRaw("settings_json", """{"serverUrl":"https://a.example.com","deviceId":"d"}""")

        val settings = store.current()

        assertTrue(settings.paired)
        assertFalse(settings.appLockEnabled)
        assertTrue(settings.captionsEnabled)
        assertEquals("voice_communication", settings.micSource)
    }

    @Test
    fun `a stored token is not disturbed by settings updates`() = runBlocking {
        store.saveToken("7|eld_secret")
        store.update { it.copy(micSource = "mic") }
        store.update { it.copy(appLockEnabled = true) }
        assertEquals("7|eld_secret", store.token())
    }

    @Test
    fun `screenshots are allowed by default and an older stored hide-content default is reset once`() = runBlocking {
        assertEquals(false, AppSettings().secureScreen)

        plantRaw("settings_json", """{"serverUrl":"https://x.example","deviceId":"d1","secureScreen":true,"onboardingDone":true}""")
        assertEquals(false, store.current().secureScreen)

        store.update { it.copy(secureScreen = true) }
        assertEquals("a choice made afterwards is kept", true, store.current().secureScreen)
    }

    // ---- 2.0.5: the app lock's "hide content" became Block screenshots of EchoLedger -----------------------------------

    private val before205 = """{"serverUrl":"https://x.example","deviceId":"d1","onboardingDone":true,"settingsVersion":2"""

    @Test
    fun `Block screenshots is off by default`() = runBlocking {
        assertEquals(false, AppSettings().blockScreens)
        assertEquals(false, store.current().blockScreens)
    }

    @Test
    fun `a phone whose lock hid content keeps screenshots blocked after the update`() = runBlocking {
        plantRaw("settings_json", "$before205,\"appLockEnabled\":true,\"secureScreen\":true}")
        assertEquals(true, store.current().blockScreens)
        assertEquals("the lock itself is untouched", true, store.current().appLockEnabled)

        // The choice is written with the next change, so turning it off later stays off.
        store.update { it.copy(blockScreens = false) }
        assertEquals(false, store.current().blockScreens)
        store.update { it.copy(micSource = "mic") }
        assertEquals("turned off stays off though the old switch is still on", false, store.current().blockScreens)
    }

    @Test
    fun `hide content without the lock blocked nothing, so it blocks nothing after the update`() = runBlocking {
        plantRaw("settings_json", "$before205,\"appLockEnabled\":false,\"secureScreen\":true}")
        assertEquals(false, store.current().blockScreens)

        plantRaw("settings_json", "$before205,\"appLockEnabled\":true,\"secureScreen\":false}")
        assertEquals("the lock alone blocked nothing", false, store.current().blockScreens)
    }

    @Test
    fun `a Block screenshots choice already stored wins over the old switch`() = runBlocking {
        plantRaw("settings_json", "$before205,\"appLockEnabled\":true,\"secureScreen\":true,\"blockScreens\":false}")
        assertEquals(false, store.current().blockScreens)

        plantRaw("settings_json", "$before205,\"appLockEnabled\":false,\"secureScreen\":false,\"blockScreens\":true}")
        assertEquals(true, store.current().blockScreens)
    }

    // ---- 2.0.5, the owner's decision: During screen sharing became Hide EchoLedger's live words --------------------

    @Test
    @Config(sdk = [35])
    fun `Hide live words is on on a new phone`() = runBlocking {
        assertEquals(true, AppSettings().hideLiveWords)
        assertEquals(true, store.current().hideLiveWords)
    }

    @Test
    @Config(sdk = [35])
    fun `each old During screen sharing value becomes the switch, and a later choice stays`() = runBlocking {
        listOf("show" to false, "hide" to true, "black_box" to true).forEach { (mode, hide) ->
            plantRaw("settings_json", "$before205,\"screenShareMode\":\"$mode\"}")
            assertEquals(mode, hide, store.current().hideLiveWords)
        }
        plantRaw("settings_json", "$before205}")
        assertEquals("nothing chosen: on", true, store.current().hideLiveWords)

        plantRaw("settings_json", "$before205,\"screenShareMode\":\"hide\"}")
        store.update { it.copy(hideLiveWords = false) }
        store.update { it.copy(micSource = "mic") }
        assertEquals("written with the next change, so it stays off", false, store.current().hideLiveWords)
    }

    // ---- 2.1 (MOM-02): on Android 14 and older Hide live words starts off, so screenshots work during calls ---------

    @Test
    fun `on Android 14 Hide live words is off on a new phone`() = runBlocking {
        assertEquals(false, AppSettings().hideLiveWords)
        assertEquals(false, store.current().hideLiveWords)
    }

    @Test
    fun `on Android 14 a switch stored on before 2_1 reads as off once, and a later choice stays`() = runBlocking {
        plantRaw("settings_json", "$before205,\"hideLiveWords\":true}")
        assertEquals("on only by the old default", false, store.current().hideLiveWords)
        plantRaw("settings_json", "$before205,\"screenShareMode\":\"hide\"}")
        assertEquals(false, store.current().hideLiveWords)

        store.update { it.copy(hideLiveWords = true) }
        store.update { it.copy(micSource = "mic") }
        assertEquals("chosen after 2.1: kept", true, store.current().hideLiveWords)
        assertTrue(app.rawSettingsValue("settings_json").orEmpty().contains("\"liveWordsRule\":2"))
    }

    @Test
    fun `on Android 14 a switch the update turned off is said once, and nothing is said where it was off`() = runBlocking {
        plantRaw("settings_json", "$before205,\"hideLiveWords\":true}")
        assertEquals(true, store.current().liveWordsTurnedOff)
        plantRaw("settings_json", "$before205,\"screenShareMode\":\"hide\"}")
        assertEquals("Private before 2.0.5 was on too", true, store.current().liveWordsTurnedOff)
        plantRaw("settings_json", "$before205,\"hideLiveWords\":false}")
        assertEquals("it was off: nothing changed", false, store.current().liveWordsTurnedOff)

        plantRaw("settings_json", "$before205,\"hideLiveWords\":true}")
        store.update { it.copy(liveWordsTurnedOff = false) }
        store.update { it.copy(micSource = "mic") }
        assertEquals("put away: it stays away", false, store.current().liveWordsTurnedOff)
    }

    /** Review of MOM-02: the line stays through saves of anything else, until it is put away or the switch changes. */
    @Test
    fun `on Android 14 the line about the update survives an unrelated save`() = runBlocking {
        plantRaw("settings_json", "$before205,\"hideLiveWords\":true}")
        assertEquals(true, store.current().liveWordsTurnedOff)
        store.update { it.copy(micSource = "mic") }
        store.update { it.copy(widgetHideTitles = true) }
        assertEquals("still said", true, store.current().liveWordsTurnedOff)
        assertEquals("and still off", false, store.current().hideLiveWords)
    }

    @Test
    @Config(sdk = [35])
    fun `from Android 15 nothing is turned off, so nothing is said`() = runBlocking {
        plantRaw("settings_json", "$before205,\"hideLiveWords\":true}")
        assertEquals(false, store.current().liveWordsTurnedOff)
    }

    @Test
    @Config(sdk = [35])
    fun `from Android 15 a switch stored before 2_1 stays as it was`() = runBlocking {
        plantRaw("settings_json", "$before205,\"hideLiveWords\":true}")
        assertEquals(true, store.current().hideLiveWords)
        plantRaw("settings_json", "$before205,\"hideLiveWords\":false}")
        assertEquals(false, store.current().hideLiveWords)
    }

    // ---- Card v2 (CA-A2): the card's saved choices go back to Natural once ------------------------------------------

    @Test
    fun `the card's saved style goes back to Natural once, and a choice made since stays`() = runBlocking {
        plantRaw("settings_json", "$before205,\"assistHintLevel\":\"outline\",\"assistThinking\":\"more\"}")
        assertEquals("natural", store.current().assistHintLevel)
        assertNull(store.current().assistThinking)
        store.update { it.copy(assistHintLevel = "keywords") }
        store.update { it.copy(micSource = "mic") }
        assertEquals("chosen since: kept", "keywords", store.current().assistHintLevel)
        assertEquals("a new phone has nothing to reset", null, AppSettings().assistHintLevel)
    }

    // ---- 2.0.5: "After a call" became After each call ------------------------------------------------------------

    @Test
    fun `After each call is Ask me after the call on a new phone`() = runBlocking {
        assertEquals("ask", store.current().afterEachCall)
        assertEquals("after", store.current().whenToAsk)
    }

    @Test
    fun `Keep automatically and Ask me both become Ask me`() = runBlocking {
        plantRaw("settings_json", "$before205,\"afterCall\":\"keep\"}")
        assertEquals("ask", store.current().afterEachCall)
        plantRaw("settings_json", "$before205}")
        assertEquals("the old default, never written, too", "ask", store.current().afterEachCall)
        plantRaw("settings_json", "$before205,\"afterCall\":\"ask\",\"decisionTimeout\":\"discard\",\"decisionTimeoutChosen\":true}")
        assertEquals("ask", store.current().afterEachCall)
        assertEquals("the old timeout is kept as it was", "discard", store.current().decisionTimeout)

        // Written with the next change, so a choice made afterwards stays.
        store.update { it.copy(afterEachCall = "off") }
        store.update { it.copy(micSource = "mic") }
        assertEquals("off", store.current().afterEachCall)
    }

    @Test
    fun `settings from before v1_1_1 still have screenshots allowed`() = runBlocking {
        // Then hide content was on by default and was reset once; it never becomes a block.
        plantRaw("settings_json", """{"serverUrl":"https://x.example","deviceId":"d1","appLockEnabled":true,"secureScreen":true}""")
        assertEquals(false, store.current().blockScreens)
    }

    // ---- the hot copy for windows outside the app (latest) ----------------------------------------------------------

    @Test
    fun `signing out reaches the hot copy at once`() = runBlocking {
        store.update { it.copy(serverUrl = "https://ledger.example.com", deviceId = "01JDEVICE", deviceName = "Galaxy S25") }
        assertEquals("01JDEVICE", store.latest.value?.deviceId)
        store.clearPairing()
        assertNull(store.latest.value?.deviceId)
        assertNull(store.latest.value?.deviceName)
        assertEquals("the server address stays", "https://ledger.example.com", store.latest.value?.serverUrl)
    }

    @Test
    fun `a read that comes late never puts an older value over a save`() = runBlocking {
        // Before any save, a read fills the hot copy.
        store.current()
        assertEquals("system", store.latest.value?.textSize)
        store.update { it.copy(textSize = "larger") }
        assertEquals("larger", store.latest.value?.textSize)
        // A value the store's flow emits after the save (here planted behind the store's back, as an old read would
        // arrive) is not published: saves are the authority.
        plantRaw("settings_json", """{"textSize":"smaller","settingsVersion":2}""")
        assertEquals("smaller", store.current().textSize)
        assertEquals("larger", store.latest.value?.textSize)
        // The next save is published again.
        store.update { it.copy(textSize = "largest") }
        assertEquals("largest", store.latest.value?.textSize)
    }

    @Test
    fun `concurrent saves leave the hot copy on the last one the store applied`() = runBlocking {
        (1..40).map { n -> async(kotlinx.coroutines.Dispatchers.IO) { store.update { it.copy(lockAfterMs = n.toLong()) } } }.awaitAll()
        assertEquals(store.current().lockAfterMs, store.latest.value?.lockAfterMs)
    }
}
