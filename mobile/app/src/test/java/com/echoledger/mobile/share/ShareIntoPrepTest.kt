package com.echoledger.mobile.share

import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.testsupport.EndsTheApp
import com.echoledger.mobile.ui.v2.assistant.Attachment
import com.echoledger.mobile.ui.v2.assistant.Attachments
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.FakeGetReady
import com.echoledger.mobile.ui.v2.assistant.Prep
import com.echoledger.mobile.ui.v2.assistant.PrepLimits
import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/**
 * "Share to EchoLedger" into Get ready (V23-24): what is taken from another app's share, and where it goes (only the
 * person's own preps, or a new interview or client meeting), each copy deleted afterwards.
 */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34])
class ShareIntoPrepTest {
    @get:Rule(order = Int.MIN_VALUE)
    val endsTheApp = EndsTheApp()

    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val res = context.resources
    private lateinit var dir: File

    @Before
    fun setUp() {
        dir = Files.createTempDirectory("share").toFile()
    }

    @After
    fun tearDown() {
        dir.deleteRecursively()
    }

    private fun send(type: String, vararg streams: Uri) = Intent(Intent.ACTION_SEND).apply {
        this.type = type
        streams.firstOrNull()?.let { putExtra(Intent.EXTRA_STREAM, it) }
    }

    private val pdf = Uri.parse("content://docs/cv.pdf")

    private fun parse(intent: Intent?) = ShareIntake.parse(intent, context)

    @Test
    fun `text comes as words`() {
        val shared = parse(send("text/plain").putExtra(Intent.EXTRA_TEXT, "  Senior designer, Karachi  "))
        assertEquals(ShareIntake.Shared.Words("Senior designer, Karachi"), shared)
        assertNull(parse(send("text/plain").putExtra(Intent.EXTRA_TEXT, "   ")))
    }

    @Test
    fun `a PDF, a Word file and photos come as files`() {
        assertEquals(
            ShareIntake.Shared.Files(listOf(ShareIntake.SharedFile(pdf, "application/pdf"))),
            parse(send("application/pdf", pdf))
        )
        assertTrue(parse(send(Attachments.DOCX, Uri.parse("content://docs/cv.docx"))) is ShareIntake.Shared.Files)
        val photos = Intent(Intent.ACTION_SEND_MULTIPLE).apply {
            type = "image/*"
            putParcelableArrayListExtra(Intent.EXTRA_STREAM, arrayListOf(Uri.parse("content://p/1.jpg"), Uri.parse("content://p/2.png")))
        }
        assertEquals(2, (parse(photos) as ShareIntake.Shared.Files).files.size)
        // A text file shared as a file is a file.
        assertTrue(parse(send("text/plain", Uri.parse("content://docs/notes.txt"))) is ShareIntake.Shared.Files)
    }

    @Test
    fun `nothing a box can't take`() {
        assertNull(parse(send("audio/ogg", Uri.parse("content://wa/voice.ogg"))))
        assertNull(parse(send("application/zip", Uri.parse("content://docs/a.zip"))))
        assertNull(parse(Intent(Intent.ACTION_VIEW).apply { type = "application/pdf" }))
        assertNull(parse(null))
    }

    @Test
    fun `a file from one of our own providers or a file path is refused and never read`() {
        val own = context.packageName
        val exports = Uri.parse("content://$own.exports/shared/notes.pdf")
        // Another app hands us our own file: read with our permission, it would go up into its prep.
        assertEquals(ShareIntake.Shared.Refused(1), parse(send("application/pdf", exports)))
        assertEquals(ShareIntake.Shared.Refused(1), parse(send("application/pdf", Uri.parse("content://$own.handoff/recording.m4a"))))
        assertEquals(ShareIntake.Shared.Refused(1), parse(send("image/*", Uri.parse("content://0@$own.exports/camera/p.jpg"))))
        assertEquals(ShareIntake.Shared.Refused(1), parse(send("application/pdf", Uri.parse("file:///data/data/$own/files/secret.pdf"))))
        // With another app's file, only that one is added; ours is left out (and the person is told).
        val both = Intent(Intent.ACTION_SEND_MULTIPLE).apply {
            type = "application/pdf"
            putParcelableArrayListExtra(Intent.EXTRA_STREAM, arrayListOf(exports, pdf))
        }
        assertEquals(ShareIntake.Shared.Files(listOf(ShareIntake.SharedFile(pdf, "application/pdf")), dropped = 1), parse(both))
        // The copy itself refuses it too (the pickers go through it), before anything is opened.
        assertEquals(Attachments.Copy.Unreadable, Attachments.copy(context, exports, null))
        assertFalse(Attachments.dir(context).listFiles().orEmpty().any())
        // The manifest's providers are ours, whatever their names; another app's are not.
        assertTrue("$own.exports" in Attachments.ownAuthorities(context))
        assertTrue(Attachments.own(Uri.parse("content://androidx.library.files/x"), own, setOf("androidx.library.files")))
        assertFalse(Attachments.own(pdf, own, Attachments.ownAuthorities(context)))
    }

    @Test
    fun `a picked type is what the server reads, by the name when the sender only says a file`() {
        assertEquals("application/pdf", Attachments.typeOf("application/octet-stream", "CV.PDF"))
        assertEquals(Attachments.DOCX, Attachments.typeOf(null, "cv.docx"))
        assertEquals("image/jpeg", Attachments.typeOf("image/jpg", "x"))
        assertNull("an old Word file isn't read", Attachments.typeOf("application/msword", "cv.doc"))
        assertNull(Attachments.typeOf("image/heic", "photo.heic"))
    }

    @Test
    fun `the chooser lists only the person's upcoming preps, and adds to the one chosen`() = runTest {
        val data = FakeGetReady()
        val mine = Prep("p9", meetingType = "existing_client", title = "Acme weekly", status = "scheduled")
        data.preps[mine.id] = mine
        data.upcoming += mine
        val work = ShareIntoPrep(data, res)
        work.load()
        assertEquals(ShareStep.Choose(listOf(mine)), work.step.value)
        val target = ShareTarget(mine, CallKind.ofMeeting(mine.meetingType))
        work.choose(target)
        assertEquals(listOf("client_asked", "my_work"), (work.step.value as ShareStep.Part).target.boxes.map { it.section })
        work.add(target, "client_asked", "They need the dashboard by Friday.", emptyList())
        assertEquals(ShareStep.Added, work.step.value)
        assertTrue(data.calls.contains("text p9 client_asked"))
        assertTrue("no new prep", data.calls.none { it.startsWith("create") })
    }

    @Test
    fun `the chooser lists Coming up as the Assistant page does, and the plan's file sizes`() = runTest {
        val data = FakeGetReady(limits = PrepLimits(fileMb = 5, photoMb = 2))
        data.upcoming += listOf(
            Prep("s", status = "scheduled"),
            Prep("a", status = "armed"),
            Prep("d", status = "draft", title = "Acme"),
            Prep("e", status = "draft")
        )
        val work = ShareIntoPrep(data, res)
        work.load()
        assertEquals(listOf("s", "a", "d"), (work.step.value as ShareStep.Choose).preps.map { it.id })
        val new = ShareTarget(null, CallKind.Interview)
        assertEquals(5L * 1024 * 1024, work.maxBytes(new, photo = false))
        assertEquals(2L * 1024 * 1024, work.maxBytes(new, photo = true))
        assertEquals(
            "a prep's own limits",
            9L * 1024 * 1024,
            work.maxBytes(ShareTarget(Prep("x", limits = PrepLimits(fileMb = 9)), CallKind.Client), photo = false)
        )
    }

    @Test
    fun `with no limits read, a shared file is still copied only up to a fixed size`() = runTest {
        val data = FakeGetReady(limits = null)
        data.refuse["plan"] = IllegalStateException("offline")
        val work = ShareIntoPrep(data, res)
        work.load()
        val new = ShareTarget(null, CallKind.Client)
        assertEquals(ShareIntoPrep.MAX_MB_UNKNOWN * 1024 * 1024, work.maxBytes(new, photo = false))
        assertEquals(ShareIntoPrep.MAX_MB_UNKNOWN * 1024 * 1024, work.maxBytes(new, photo = true))
    }

    @Test
    fun `a new interview is made only once its box is chosen, and every copy is deleted`() = runTest {
        val data = FakeGetReady()
        val work = ShareIntoPrep(data, res)
        work.load()
        assertTrue(data.calls.none { it.startsWith("create") })
        val copies = listOf(
            Attachment(File(dir, "a").apply { writeText("pdf") }, "cv.pdf", "application/pdf"),
            Attachment(File(dir, "b").apply { writeText("pdf") }, "job.pdf", "application/pdf")
        )
        work.add(ShareTarget(null, CallKind.Interview), "cv", null, copies)
        assertEquals(ShareStep.Added, work.step.value)
        assertEquals(1, data.calls.count { it.startsWith("create") })
        assertTrue(data.calls.contains("file p1 cv application/pdf"))
        assertTrue("each existed while sent", data.sentFiles.all { it.second })
        assertTrue(copies.none { it.file.exists() })
    }

    @Test
    fun `a refusal is said, and the copies not sent are deleted too`() = runTest {
        val data = FakeGetReady()
        data.preps["p9"] = Prep("p9", meetingType = "interview")
        data.refuse["file p9 cv application/pdf"] = FakeGetReady.refusal(403, """{"code":"limit_reached","limit":"files","value":3}""")
        val work = ShareIntoPrep(data, res)
        val copies = listOf(
            Attachment(File(dir, "a").apply { writeText("pdf") }, "cv.pdf", "application/pdf"),
            Attachment(File(dir, "b").apply { writeText("pdf") }, "job.pdf", "application/pdf")
        )
        work.add(ShareTarget(data.preps["p9"], CallKind.Interview), "cv", null, copies)
        val failed = work.step.value as ShareStep.Failed
        assertEquals(res.getString(com.echoledger.mobile.R.string.ca_limit_files, 3), failed.words)
        assertFalse(copies.any { it.file.exists() })
    }
}
