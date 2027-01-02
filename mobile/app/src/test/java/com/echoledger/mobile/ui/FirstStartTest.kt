package com.echoledger.mobile.ui

import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import com.echoledger.mobile.core.SignInFlow
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.bodyText
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.account.V2SignInScreen
import com.echoledger.mobile.ui.v2.shell.AppLook
import com.echoledger.mobile.ui.v2.shell.EchoV2Frame
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.robolectric.annotation.Config

/**
 * The first start on a phone that is not in English: in Urdu every step speaks Urdu from the first one, and on a phone in
 * Arabic (the app has no Arabic outside a call) the English words stand left to right, not mirrored.
 */
class FirstStartTest : ScreenTest() {
    private fun seen(words: String) = compose.onAllNodesWithText(words, substring = true).fetchSemanticsNodes().isNotEmpty()

    private fun press(words: String) {
        compose.onAllNodes(hasText(words) and hasClickAction()).onFirst().performClick()
        compose.waitForIdle()
    }

    private fun left(words: String) = compose.onAllNodes(hasText(words)).onFirst().fetchSemanticsNode().boundsInRoot.left

    /** The sentences of classic's first steps, none of which a person who reads Urdu should meet. */
    private val english = listOf(
        "Step ", "Welcome to", "Setup takes a minute", "Skip", "Get started", "Allow", "Only the microphone", "Microphone",
        "Notifications", "Continue", "What works on this phone", "Sign in", "Email"
    )

    private fun noEnglish(step: String) = english.forEach { assertFalse("$step says \"$it\" in English", seen(it)) }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun aPhoneInUrduStartsInUrdu() {
        show { OnboardingScreen(vm) }
        assertTrue("the welcome", seen("EchoLedger میں خوش آمدید"))
        assertTrue("the first step's number", seen("مرحلہ 1 از 5"))
        noEnglish("the welcome")
        press("شروع کریں")
        assertTrue("the permissions", seen("EchoLedger کو ضروری اجازتیں دیں"))
        assertTrue("what works", seen("اس فون پر کیا کیا چلتا ہے"))
        val allow = compose.onAllNodes(hasText("اجازت دیں") and hasClickAction()).fetchSemanticsNodes()
        assertTrue("a permission can be given", allow.isNotEmpty())
        noEnglish("the permissions")
        press("جاری رکھیں")
        assertTrue("the sign-in", seen("سائن اِن کریں یا اپنا اکاؤنٹ بنائیں"))
        assertTrue("its step's number", seen("مرحلہ 3 از 5"))
        noEnglish("the sign-in")
        press("ابھی کے لیے چھوڑیں")
        assertTrue("the test, after skipping the sign-in", seen("10 سیکنڈ کا ٹیسٹ آزمائیں"))
        noEnglish("the test")
        press("ٹیسٹ چھوڑیں")
        assertTrue("the last step", seen("آپ تیار ہیں"))
        noEnglish("the last step")
        assertFalse("not finished before the last button", vm.settings.value.onboardingDone)
        // The button waits for the tick: a press before it ends nothing.
        press("EchoLedger استعمال کرنا شروع کریں")
        assertFalse("not finished without the tick", vm.settings.value.onboardingDone)
        compose.onNode(isToggleable()).performClick()
        press("EchoLedger استعمال کرنا شروع کریں")
        pumpUntil("the first start is over") { vm.settings.value.onboardingDone }
    }

    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun skippingTheSetupInUrduEndsItAtOnce() {
        show { OnboardingScreen(vm) }
        press("سیٹ اپ چھوڑیں")
        pumpUntil("the first start is over") { vm.settings.value.onboardingDone }
    }

    @Test
    @Config(qualifiers = "ar-ldrtl-w411dp-h2400dp-mdpi")
    fun onAPhoneInArabicTheEnglishWordsAreNotMirrored() {
        show { OnboardingScreen(vm) }
        assertTrue(seen("Welcome to EchoLedger"))
        assertTrue("Skip setup stands left of Get started", left("Skip setup") < left("Get started"))
        press("Get started")
        assertTrue(seen("Allow what EchoLedger needs"))
        assertTrue("a permission's name stands left of its button", left("Microphone") < left("Allow"))
        press("Continue")
        assertTrue(seen("Sign in or create your account"))
    }

    @Test
    fun aPhoneInEnglishKeepsItsFirstStart() {
        show { OnboardingScreen(vm) }
        assertTrue(seen("Step 1 of 5") && seen("Welcome to EchoLedger"))
        press("Get started")
        assertTrue(seen("Allow what EchoLedger needs") && seen("What works on this phone"))
    }

    /**
     * The server starts every account in English: one made in Urdu goes on in Urdu, on this phone and on the others, with
     * no English in between while the account is still being read.
     */
    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun anAccountMadeInUrduStaysInUrdu() {
        val saved = java.util.concurrent.atomic.AtomicReference("en")
        val slow = server.hold()
        server.on("GET", "/api/account") {
            // What the account said when it was asked, in English perhaps, reaches the phone after the change.
            val then = saved.get()
            slow.await()
            FakeServer.json(200, account(then, colour = 3))
        }
        server.on("PATCH", "/api/account") {
            saved.set("ur")
            FakeServer.json(200, account("ur"))
        }
        createAccount(email = "ای میل", next = "جاری رکھیں", code = "6 ہندسوں کا کوڈ", name = "آپ کا نام", create = "اکاؤنٹ بنائیں")
        pumpUntil("signed in on the screen") { vm.settings.value.paired }
        assertEquals("before the account is read", "ur", AppLook.choice(vm.settings.value))
        pumpUntil("the account is asked for") { server.requestsTo("GET", "/api/account").isNotEmpty() }
        assertEquals("while the account is read", "ur", AppLook.choice(vm.settings.value))
        pumpUntil("the account is told") { server.requestsTo("PATCH", "/api/account").isNotEmpty() }
        assertEquals("""{"language":"ur"}""", server.requestsTo("PATCH", "/api/account").single().bodyText())
        slow.open()
        pumpUntil("the account is read") { vm.settings.value.avatarColor == 3 }
        assertEquals("after the account is read", "ur", AppLook.choice(vm.settings.value))
    }

    /**
     * When the server does not take the language, the sign-up is over all the same, and from the next read on the phone
     * speaks what the account holds, English, as after every language change that was refused.
     */
    @Test
    @Config(qualifiers = "ur-ldrtl-w411dp-h2400dp-mdpi")
    fun aRefusedLanguageDoesNotStopTheSignUpAndTheAccountsOwnComesBack() {
        server.on("GET", "/api/account", FakeServer.json(200, account("en", colour = 3)))
        server.on("PATCH", "/api/account", FakeServer.json(500, """{"message":"x"}"""))
        createAccount(email = "ای میل", next = "جاری رکھیں", code = "6 ہندسوں کا کوڈ", name = "آپ کا نام", create = "اکاؤنٹ بنائیں")
        pumpUntil("the account is read") { vm.settings.value.avatarColor == 3 }
        pumpUntil("the account refused it") {
            server.requestsTo("PATCH", "/api/account").isNotEmpty() && vm.languageChangesInFlight() == 0
        }
        vm.refresh()
        pumpUntil("the account's own language") { AppLook.choice(vm.settings.value) == "en" }
        assertTrue(vm.settings.value.paired)
    }

    /** The account's answer. [colour]: its avatar's, only where a test waits until the phone has kept that answer. */
    private fun account(language: String, colour: Int? = null) =
        """{"email":"new@example.com","language":"$language","avatar_color":$colour}"""

    @Test
    fun anAccountMadeInEnglishAsksForNoLanguage() {
        createAccount(email = "Email", next = "Continue", code = "6-digit code", name = "Your name", create = "Create account")
        pumpUntil("the greeting") { vm.message.value != null || seen("Welcome to EchoLedger") }
        assertTrue(server.requestsTo("PATCH", "/api/account").isEmpty())
    }

    private fun createAccount(email: String, next: String, code: String, name: String, create: String) {
        server.on("POST", "/api/auth/start", FakeServer.json(200, """{"account":"new","methods":["code"],"sign_up":true}"""))
        server.on("POST", "/api/auth/code", FakeServer.json(202, """{"resend_after":60,"expires_in":600}"""))
        server.on("POST", "/api/auth/code/verify", FakeServer.json(200, """{"next":"profile","sign_up_token":"st_123"}"""))
        server.on(
            "POST",
            "/api/auth/sign-up",
            MockResponse.Builder().code(201).addHeader("Content-Type", "application/json").body(ServerFixtures.registerResponse()).build()
        )
        server.on("GET", "/api/library", FakeServer.json(200, ServerFixtures.libraryPage(emptyList())))
        server.on("GET", "/api/clients", FakeServer.json(200, ServerFixtures.clients()))
        show { EchoV2Frame(vm, darkTheme = false) { V2SignInScreen(vm) } }
        field(email).performTextInput("new@example.com")
        press(next)
        pumpUntil("the code") { server.requestsTo("POST", "/api/auth/code").isNotEmpty() }
        field(code).performTextInput("123456")
        press(next)
        pumpUntil("the profile") { vm.signInState.value.step == SignInFlow.Step.PROFILE }
        field(name).performTextInput("Hassan")
        val ticks = compose.onAllNodes(isToggleable())
        repeat(ticks.fetchSemanticsNodes().size) { ticks[it].performClick() }
        press(create)
        pumpUntil("signed in") { runBlocking { app.graph.settings.current().paired } }
    }

    private fun field(label: String) = compose.onAllNodes((hasText(label) or hasContentDescription(label)) and hasSetTextAction()).onFirst()
}
