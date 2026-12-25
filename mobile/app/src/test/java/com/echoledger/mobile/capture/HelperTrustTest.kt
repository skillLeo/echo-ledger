package com.echoledger.mobile.capture

import android.content.pm.ApplicationInfo
import android.content.pm.PackageInfo
import android.content.pm.ProviderInfo
import android.content.pm.Signature
import android.content.pm.SigningInfo
import android.net.Uri
import android.os.Bundle
import android.os.Parcel
import android.os.ParcelFileDescriptor
import com.echoledger.mobile.BuildConfig
import com.echoledger.mobile.testsupport.AppTest
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.robolectric.Robolectric
import org.robolectric.Shadows.shadowOf
import org.robolectric.shadow.api.Shadow
import org.robolectric.shadows.ShadowBinder
import org.robolectric.shadows.ShadowSigningInfo

/**
 * The ADB helper hands its binder (the shell user's audio capture) only to this app signed with the helper's own
 * certificate, and answers no other app: a wrong-signature owner of the hand-off gets no binder, another app's
 * authority gets nothing, and a foreign UID is refused by every method of the helper, Shizuku's destroy included.
 */
class HelperTrustTest : AppTest() {
    private val authority = "${BuildConfig.APPLICATION_ID}.handoff"

    /** The helper's certificate, and someone else's. */
    private val ours = Signature(ByteArray(96) { 7 })
    private val theirs = Signature(ByteArray(96) { 9 })

    private val packages get() = app.packageManager

    @Before
    fun registerHandoff() {
        Robolectric.setupContentProvider(BinderHandoffProvider::class.java, authority)
    }

    /**
     * A helper watches for calls on a thread of its own that only its process's exit ends. Here it is stopped (its sleep
     * gives way to the interrupt), so it neither runs into later tests nor keeps the app looking busy at the end of each.
     */
    @After
    fun stopHelperThreads() {
        Thread.getAllStackTraces().keys.filter { it.name == "el-helper-calls" }.forEach { thread ->
            thread.setUncaughtExceptionHandler { _, _ -> }
            thread.interrupt()
            thread.join(2_000)
        }
    }

    private fun signedWith(vararg signatures: Signature): SigningInfo =
        Shadow.newInstanceOf(SigningInfo::class.java).also { Shadow.extract<ShadowSigningInfo>(it).setSignatures(arrayOf(*signatures)) }

    /** This app as installed, signed with [signatures]. */
    private fun appSignedWith(vararg signatures: Signature) {
        shadowOf(packages).getInternalMutablePackageInfo(app.packageName).signingInfo = signedWith(*signatures)
    }

    private fun digests(vararg signatures: Signature) = HelperHandoff.digests(arrayOf(*signatures))

    /** A capture helper that does nothing: what the hand-off carries. */
    private class FakeHelper : ICaptureHelper.Stub() {
        override fun version() = 1

        override fun uid() = CallerPolicy.SHELL_UID

        override fun capabilities() = ""

        override fun startCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = false

        override fun stopCapture() = Unit

        override fun setCallListener(listener: ICallListener?) = Unit

        override fun startPhoneCapture(sink: ParcelFileDescriptor?, sampleRate: Int, micSource: Int) = false

        override fun arm(on: Boolean) = "disarmed"

        override fun setCallApps(packages: Array<out String>?) = Unit

        override fun selfTest() = "ok"

        override fun captureChannels() = 2

        override fun players() = "[]"

        override fun armApps(uids: IntArray?, voiceChat: Boolean) = "armed"

        override fun startAppCapture(sink: ParcelFileDescriptor?, uid: Int, usage: Int, voiceChat: Boolean) = false

        override fun stopAppCapture() = Unit

        override fun destroy() = Unit
    }

    /** What the helper's [HelperMain] does once the owner checks out: the binder to the app's hand-off, as the shell. */
    private var sent = 0
    private fun sendAsShell(to: String = authority): () -> Unit = {
        sent++
        ShadowBinder.setCallingUid(CallerPolicy.SHELL_UID)
        val extras = Bundle().apply { putBinder(BinderHandoffProvider.EXTRA_BINDER, FakeHelper()) }
        app.contentResolver.call(Uri.parse("content://$to"), BinderHandoffProvider.METHOD_ATTACH, null, extras)
    }

    @Test
    fun `this app signed with the helper's own certificate gets the binder, and is the app the helper answers`() {
        appSignedWith(ours)
        val handoff = HelperHandoff(packages, authority, ownSigners = digests(ours))

        assertNull(handoff.offer(sendAsShell()))

        assertEquals(1, sent)
        assertTrue(app.graph.helper.state.value.connected)
        assertEquals(packages.resolveContentProvider(authority, 0)!!.applicationInfo.uid, handoff.appUid)
    }

    @Test
    fun `an owner of the hand-off signed with another certificate gets no binder`() {
        appSignedWith(theirs)
        val handoff = HelperHandoff(packages, authority, ownSigners = digests(ours))

        val why = handoff.offer(sendAsShell())

        assertEquals("${BuildConfig.APPLICATION_ID} is signed with another certificate than the helper", why)
        assertEquals("nothing was handed over", 0, sent)
        assertFalse(app.graph.helper.state.value.connected)
        assertNull(app.graph.helper.helper)
        assertNull("the helper answers no app", handoff.appUid)
    }

    @Test
    fun `a certificate that can't be read, on either side, is a refusal`() {
        appSignedWith(ours)
        assertEquals(
            "the helper's own certificate could not be read",
            HelperHandoff(packages, authority, ownSigners = null).offer(sendAsShell())
        )
        shadowOf(packages).getInternalMutablePackageInfo(app.packageName).signingInfo = null
        assertEquals(
            "the certificate of ${BuildConfig.APPLICATION_ID} could not be read",
            HelperHandoff(packages, authority, ownSigners = digests(ours)).offer(sendAsShell())
        )
        assertEquals(0, sent)
        assertFalse(app.graph.helper.state.value.connected)
    }

    /** An authority another app owns (named on the command line, or taken before this app was installed): never. */
    @Test
    fun `an authority another app owns gets nothing, even signed with the same certificate`() {
        val other = "com.example.recorder"
        val info = ApplicationInfo().apply {
            packageName = other
            uid = 10_999
        }
        shadowOf(packages).installPackage(
            PackageInfo().apply {
                packageName = other
                applicationInfo = info
                signingInfo = signedWith(ours)
            }
        )
        shadowOf(packages).addOrUpdateProvider(
            ProviderInfo().apply {
                authority = "$other.handoff"
                packageName = other
                name = "$other.Handoff"
                applicationInfo = info
            }
        )
        val handoff = HelperHandoff(packages, "$other.handoff", ownSigners = digests(ours))

        assertEquals("the hand-off belongs to $other, not ${BuildConfig.APPLICATION_ID}", handoff.offer(sendAsShell("$other.handoff")))
        assertEquals(0, sent)
        assertNull(handoff.appUid)
        assertEquals("no app answers the hand-off", HelperHandoff(packages, "nobody.handoff", digests(ours)).offer(sendAsShell()))
    }

    @Test
    fun `a later check that refuses the owner leaves the helper answering no app`() {
        appSignedWith(ours)
        val handoff = HelperHandoff(packages, authority, ownSigners = digests(ours))
        assertNull(handoff.offer(sendAsShell()))
        assertNotNull(handoff.appUid)

        appSignedWith(theirs)
        assertNotNull(handoff.offer(sendAsShell()))
        assertNull(handoff.appUid)
        assertEquals(1, sent)
    }

    @Test
    fun `the helper's own certificate is read from the APK it runs from`() {
        val apk = "/data/app/~~x/${BuildConfig.APPLICATION_ID}-y/base.apk"
        shadowOf(packages).setPackageArchiveInfo(apk, PackageInfo().apply { signingInfo = signedWith(ours) })

        assertEquals(digests(ours), HelperHandoff.archiveSigners(packages, apk))
        assertEquals(digests(ours), HelperHandoff.archiveSigners(packages, "/system/framework/x.jar:$apk\n"))
        assertNull(HelperHandoff.archiveSigners(packages, null))
        assertNull(HelperHandoff.archiveSigners(packages, "/data/local/tmp/none.apk"))
        assertEquals(64, digests(ours)!!.single().length)
        assertFalse(digests(ours) == digests(theirs))
    }

    // ---- The helper answers this app alone -------------------------------------------------------------------------

    private val appUid = 10_123
    private var installedUid = appUid
    private val helper by lazy { CaptureHelperService(app, HelperCallers(helperUid = CallerPolicy.SHELL_UID) { installedUid }) }

    /** Every transaction of the helper's interface, by name: each method, and Shizuku's destroy last. */
    private val transactions: List<Pair<String, Int>> = ICaptureHelper.Stub::class.java.declaredFields
        .filter { it.name.startsWith("TRANSACTION_") }
        .map { field ->
            field.isAccessible = true
            field.name.removePrefix("TRANSACTION_") to field.getInt(null)
        }
        .sortedBy { it.second }

    /** Calls the helper as [uid] would over binder: the reply carries what it answered, or the exception it threw. */
    private fun call(code: Int, uid: Int): Parcel {
        ShadowBinder.setCallingUid(uid)
        val data = Parcel.obtain().apply { writeInterfaceToken(ICaptureHelper.DESCRIPTOR) }
        val reply = Parcel.obtain()
        helper.transact(code, data, reply, 0)
        data.recycle()
        return reply
    }

    private val version get() = transactions.first { it.first == "version" }.second

    @Test
    fun `a foreign UID is refused by every method of the helper before anything runs`() {
        assertTrue("every method of the interface: ${transactions.map { it.first }}", transactions.size >= 16)
        assertEquals("destroy", transactions.last().first)
        listOf(10_999, appUid + 1, CallerPolicy.ROOT_UID, 1000).forEach { uid ->
            transactions.forEach { (name, code) ->
                val refused = assertThrows("$name as uid $uid", SecurityException::class.java) { call(code, uid).readException() }
                assertEquals("uid $uid may not use the capture helper", refused.message)
            }
        }
    }

    @Test
    fun `the app and the helper's own user are answered`() {
        val asApp = call(version, appUid)
        asApp.readException()
        assertEquals(BuildConfig.HELPER_BUILD, asApp.readInt())
        val asShizuku = call(version, CallerPolicy.SHELL_UID)
        asShizuku.readException()
        assertEquals(BuildConfig.HELPER_BUILD, asShizuku.readInt())
        // Anyone may ask what the binder is; nothing more.
        val what = call(android.os.IBinder.INTERFACE_TRANSACTION, 10_999)
        assertEquals(ICaptureHelper.DESCRIPTOR, what.readString())
    }

    @Test
    fun `the app installed again is answered under its new UID, and its old UID no more`() {
        call(version, appUid).readException()
        installedUid = 10_456
        call(version, 10_456).readException()
        assertThrows(SecurityException::class.java) { call(version, appUid).readException() }
    }

    @Test
    fun `a call that clears the caller's identity checks it first, also in the helper's own process`() {
        ShadowBinder.setCallingUid(10_999)
        assertThrows(SecurityException::class.java) { helper.arm(true) }
        assertThrows(SecurityException::class.java) { helper.selfTest() }
        assertThrows(SecurityException::class.java) { helper.players() }
    }

    @Test
    fun `whom the helper serves`() {
        assertTrue(CallerPolicy.helperServes(10_123, helperUid = 2000, appUid = 10_123))
        assertTrue(CallerPolicy.helperServes(2000, helperUid = 2000, appUid = 10_123))
        assertTrue(CallerPolicy.helperServes(0, helperUid = 0, appUid = null))
        assertFalse(CallerPolicy.helperServes(10_999, helperUid = 2000, appUid = 10_123))
        assertFalse("root is not the helper's user here", CallerPolicy.helperServes(0, helperUid = 2000, appUid = 10_123))
        assertFalse("no app known: only the helper's user", CallerPolicy.helperServes(10_123, helperUid = 2000, appUid = null))
    }
}
