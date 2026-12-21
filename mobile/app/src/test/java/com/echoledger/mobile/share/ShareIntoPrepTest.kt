package com.echoledger.mobile.share

import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.ui.v2.assistant.Attachment
import com.echoledger.mobile.ui.v2.assistant.Attachments
import com.echoledger.mobile.ui.v2.assistant.CallKind
import com.echoledger.mobile.ui.v2.assistant.FakeGetReady
import com.echoledger.mobile.ui.v2.assistant.Prep
import java.io.File
import java.nio.file.Files
import kotlinx.coroutines.test.runTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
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
    private val res = ApplicationProvider.getApplicationContext<Context>().resources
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

    @Test
    fun `text comes as words`() {
        val shared = ShareIntake.parse(send("text/plain").putExtra(Intent.EXTRA_TEXT, "  Senior designer, Karachi  "))
        assertEquals(ShareIntake.Shared.Words("Senior designer, Karachi"), shared)
        assertNull(ShareIntake.parse(send("text/plain").putExtra(Intent.EXTRA_TEXT, "   ")))
    }

    @Test
    fun `a PDF, a Word file and photos come as files`() {
        assertEquals(
            ShareIntake.Shared.Files(listOf(ShareIntake.SharedFile(pdf, "application/pdf"))),
            ShareIntake.parse(send("application/pdf", pdf))
        )
        assertTrue(ShareIntake.parse(send(Attachments.DOCX, Uri.parse("content://docs/cv.docx"))) is ShareIntake.Shared.Files)
        val photos = Intent(Intent.ACTION_SEND_MULTIPLE).apply {
            type = "image/*"
            putParcelableArrayListExtra(Intent.EXTRA_STREAM, arrayListOf(Uri.parse("content://p/1.jpg"), Uri.parse("content://p/2.png")))
        }
        assertEquals(2, (ShareIntake.parse(photos) as ShareIntake.Shared.Files).files.size)
        // A text file shared as a file is a file.
        assertTrue(ShareIntake.parse(send("text/plain", Uri.parse("content://docs/notes.txt"))) is ShareIntake.Shared.Files)
    }

    @Test
    fun `nothing a box can't take, and never a file path`() {
        assertNull(ShareIntake.parse(send("application/pdf", Uri.parse("file:///data/data/com.echoledger.mobile/files/secret.pdf"))))
        assertNull(ShareIntake.parse(send("audio/ogg", Uri.parse("content://wa/voice.ogg"))))
        assertNull(ShareIntake.parse(send("application/zip", Uri.parse("content://docs/a.zip"))))
        assertNull(ShareIntake.parse(Intent(Intent.ACTION_VIEW).apply { type = "application/pdf" }))
        assertNull(ShareIntake.parse(null))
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
