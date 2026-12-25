package com.echoledger.mobile.ui.v2

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.LinearGradient
import android.graphics.Paint
import android.graphics.Shader
import androidx.compose.material3.Text
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.Density
import com.echoledger.mobile.R
import com.echoledger.mobile.account.AvatarCache
import com.echoledger.mobile.testsupport.FakeServer
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.ServerFixtures
import com.echoledger.mobile.testsupport.pairLocally
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.shell.ClassicScreens
import com.echoledger.mobile.ui.v2.shell.EchoV2Shell
import com.echoledger.mobile.ui.v2.shell.UiFlags
import com.echoledger.mobile.ui.v2.theme.EchoLanguage
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.io.ByteArrayOutputStream
import java.io.File
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.annotation.Config
import org.robolectric.annotation.GraphicsMode

/**
 * DES-08 / UX-18 on the phone, drawn: the account sheet the header avatar opens over the Library, light and dark,
 * English and Urdu, for an account with no picture (initials on its colour, Add photo), with a picture (in the header
 * and the sheet, Edit profile) and with a picture that fails to load (a 403: the initials, never a broken image, and the
 * picture asked for once, not on each open); and at the largest text. Written to docs/design/screens/phone/ux-18 when
 * recording, otherwise only drawn.
 */
@GraphicsMode(GraphicsMode.Mode.NATIVE)
@Config(sdk = [34], qualifiers = "w360dp-h780dp-xhdpi")
class AccountSheetShotsTest : ScreenTest() {
    private val out = File(File(System.getProperty("screenshots.dir") ?: "build/screenshots"), "phone/ux-18")
    private val record = System.getProperty("roborazzi.test.record") == "true"

    private var dark by mutableStateOf(false)
    private var language by mutableStateOf(EchoLanguage.English)
    private var round by mutableIntStateOf(0)
    private var scale by mutableFloatStateOf(1f)

    private val classic = ClassicScreens(
        home = { Text("") },
        library = { Text("") },
        live = { Text("") },
        ask = { Text("") },
        settings = { Text("") },
        upgrade = {}
    )

    private val v2 = UiFlags(
        mapOf("ui_v2.shell" to true, "ui_v2.library" to true, "ui_v2.live" to true, "ui_v2.ask" to true, "ui_v2.settings" to true)
    )

    private lateinit var origin: String

    @Before
    fun seed() {
        runBlocking { app.pairLocally(server) }
        server.on("*", ".*", FakeServer.json(404, """{"message":"Not found","code":"not_found"}"""))
        server.on(
            "GET",
            "/api/library",
            FakeServer.json(200, ServerFixtures.libraryPage(listOf(ServerFixtures.libraryItem("01JA", title = "Bilal Traders"))))
        )
        server.on("GET", "/api/activity", FakeServer.json(200, """{"data": [], "unread_count": 0}"""))
        // Person 8's picture is gone (a 403); person 7's is kept on the phone.
        server.on("GET", "/api/avatars/.*", FakeServer.json(403, """{"message":"Forbidden","code":"forbidden"}"""))
        origin = runBlocking { app.graph.api()!!.origin }
        AvatarCache.of(app, origin).put("7", 3, picture())
        runBlocking {
            app.graph.library.refresh()
            app.graph.settings.update {
                val plan = it.plan.copy(name = "Free", usedMinutes = 12, monthlyMinutes = 30)
                it.copy(setupCardHidden = true, recordHintDone = true, avatarTipDone = true, plan = plan)
            }
        }
    }

    /** A portrait-like square picture: a warm background, a head and shoulders. */
    private fun picture(): ByteArray {
        val bitmap = Bitmap.createBitmap(256, 256, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(bitmap)
        val paint = Paint(Paint.ANTI_ALIAS_FLAG)
        paint.shader = LinearGradient(0f, 0f, 256f, 256f, 0xFFB98E62.toInt(), 0xFF5E7C8A.toInt(), Shader.TileMode.CLAMP)
        canvas.drawRect(0f, 0f, 256f, 256f, paint)
        paint.shader = null
        paint.color = 0xFF2F3A45.toInt()
        canvas.drawOval(48f, 176f, 208f, 320f, paint)
        paint.color = 0xFFD9A983.toInt()
        canvas.drawCircle(128f, 112f, 52f, paint)
        paint.color = 0xFF3B2A20.toInt()
        canvas.drawArc(72f, 54f, 184f, 126f, 180f, 180f, true, paint)
        return ByteArrayOutputStream().also { bitmap.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
    }

    private enum class Look(val file: String) { NoPhoto("no-photo"), Photo("photo"), Broken("broken-photo") }

    private fun account(look: Look): String {
        val photo = when (look) {
            Look.NoPhoto -> ""
            Look.Photo -> """, "avatar_url": "$origin/api/avatars/7/3?expires=1&signature=x", "avatar_version": 3"""
            Look.Broken -> """, "avatar_url": "$origin/api/avatars/8/5?expires=1&signature=x", "avatar_version": 5"""
        }
        return """{"name": "Saif Hassam", "email": "saif@example.com", "avatar_color": 2$photo}"""
    }

    private val variants = listOf(
        false to EchoLanguage.English,
        true to EchoLanguage.English,
        false to EchoLanguage.Urdu,
        true to EchoLanguage.Urdu
    )

    private fun words(id: Int) = V2Testing.resources(language).getString(id)

    /** Whether the phone knows person 8's picture is refused: a load then answers at once, without asking for it. */
    private fun refusalKept(): Boolean =
        runCatching { runBlocking { AvatarCache.of(app, origin).load("8", 5) { error("asked for again") } } }.isSuccess

    private fun shoot(look: Look, largest: Boolean = false): List<String> {
        server.on("GET", "/api/account", FakeServer.json(200, account(look)))
        scale = if (largest) LARGEST_TEXT else 1f
        show {
            val density = LocalDensity.current
            CompositionLocalProvider(LocalDensity provides Density(density.density, fontScale = scale)) {
                key(round) { EchoV2Shell(vm, v2, darkTheme = dark, classic = classic, onSwitchToClassic = {}, language = language) }
            }
        }
        // The answer first: a page that closes with the request still out has not been refused yet, and its next opening
        // rightly asks again.
        if (look == Look.Broken) pumpUntil("the refusal") { refusalKept() }
        val drawn = mutableListOf<String>()
        for ((d, l) in if (largest) variants.filter { !it.first } else variants) {
            dark = d
            language = l
            speak(l)
            round++
            compose.waitForIdle()
            val named = V2Testing.resources(l).getString(R.string.v2_account_named, "Saif Hassam")
            val avatar = hasContentDescription(named) and hasClickAction()
            pumpUntil("the account's name") { compose.onAllNodes(avatar).fetchSemanticsNodes().isNotEmpty() }
            compose.onNode(avatar).performClick()
            val theme = hasText(words(R.string.v2_set_theme))
            pumpUntil("the sheet") { compose.onAllNodes(theme).fetchSemanticsNodes().isNotEmpty() }
            val initials = { compose.onAllNodes(hasText("SH"), useUnmergedTree = true).fetchSemanticsNodes().size }
            when (look) {
                // The header's circle and the sheet's: both initials.
                Look.NoPhoto -> pumpUntil("both circles") { initials() == 2 }

                // The header's circle and the sheet's are the picture.
                Look.Photo -> pumpUntil("the picture") { initials() == 0 }

                // The picture was asked for and refused: both keep the initials.
                Look.Broken -> assertTrue("asked for", server.requestsTo("GET", "/api/avatars/8/5").isNotEmpty())
            }
            compose.waitForIdle()
            if (look == Look.Broken) assertEquals("initials, never a broken image", 2, initials())
            // The account has a picture even while it fails to load: Edit profile, not Add photo.
            val first = if (look == Look.NoPhoto) R.string.v2_acct_sheet_add_photo else R.string.v2_acct_sheet_edit_profile
            assertEquals(1, compose.onAllNodes(hasText(words(first))).fetchSemanticsNodes().size)
            val variant = "${if (largest) "largest-" else ""}${if (d) "dark" else "light"}-${if (l == EchoLanguage.Urdu) "ur" else "en"}"
            if (record) captureScreenRoboImage(File(out, "sheet-${look.file}-$variant.png").path)
            drawn += variant
        }
        if (look == Look.Broken) {
            // Four opens, the header's circle and the sheet's: the refused picture is asked for once (twice at most, when
            // both circles ask at the same moment), never again on each open.
            val asked = server.requestsTo("GET", "/api/avatars/8/5").size
            assertTrue("asked $asked times", asked in 1..2)
        }
        return drawn
    }

    private val all = listOf("light-en", "dark-en", "light-ur", "dark-ur")

    @Test
    fun withNoPhoto() = assertEquals(all, shoot(Look.NoPhoto))

    @Test
    fun withAPhoto() = assertEquals(all, shoot(Look.Photo))

    @Test
    fun withABrokenPhoto() = assertEquals(all, shoot(Look.Broken))

    /** The largest text: the rows scroll and keep their words whole. */
    @Test
    fun atTheLargestText() = assertEquals(listOf("largest-light-en", "largest-light-ur"), shoot(Look.NoPhoto, largest = true))

    private companion object {
        /** Android's largest text size. */
        const val LARGEST_TEXT = 2f
    }
}
