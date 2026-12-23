package com.echoledger.mobile.capture

import android.content.Context
import android.content.pm.PackageManager
import android.content.pm.ProviderInfo
import android.content.pm.Signature
import android.os.Process
import com.echoledger.mobile.BuildConfig

/**
 * The ADB helper's hand-off: its binder (the shell user's audio capture) goes only to the owner of [authority] when
 * that owner is this app ([ownPackage]) signed with the helper's own certificate ([ownSigners]: the APK the helper runs
 * from). The owner's UID is then the one app the helper answers ([appUid], [HelperCallers]). Any other owner (another
 * app that took the authority, a copy of this app signed by someone else) gets nothing, and the reason is said.
 */
internal class HelperHandoff(
    private val packages: PackageManager,
    val authority: String,
    private val ownSigners: Set<String>?,
    private val ownPackage: String = BuildConfig.APPLICATION_ID
) {
    /** The UID of the app the binder was last handed to; null before that, and once a later check refuses the owner. */
    @Volatile var appUid: Int? = null
        private set

    /**
     * Checks who owns [authority] now and hands the binder over through [send] only when it may have it. Null when it
     * went; else why not (nothing was sent, and the app the helper answers is none).
     */
    fun offer(send: () -> Unit): String? {
        val owner = runCatching { packages.resolveContentProvider(authority, 0) }.getOrNull()
        val why = refusal(owner, owner?.packageName?.let { signersOf(packages, it) }, ownSigners, ownPackage)
        // Set before the hand-off: the app calls the helper back while it takes the binder.
        appUid = if (why == null) owner?.applicationInfo?.uid else null
        if (why == null) send()
        return why
    }

    companion object {
        /**
         * Why the owner of the hand-off may not have the binder (pure), or null when it may: it is [ownPackage], and
         * the certificates it is signed with ([ownerSigners]) are the helper's own ([ownSigners]). A certificate that
         * can't be read is a refusal, never a pass.
         */
        fun refusal(owner: ProviderInfo?, ownerSigners: Set<String>?, ownSigners: Set<String>?, ownPackage: String): String? = when {
            owner == null -> "no app answers the hand-off"
            owner.packageName != ownPackage -> "the hand-off belongs to ${owner.packageName}, not $ownPackage"
            ownSigners.isNullOrEmpty() -> "the helper's own certificate could not be read"
            ownerSigners.isNullOrEmpty() -> "the certificate of $ownPackage could not be read"
            ownerSigners != ownSigners -> "$ownPackage is signed with another certificate than the helper"
            else -> null
        }

        /** The SHA-256 of each certificate installed package [pkg] is signed with; null when they can't be read. */
        fun signersOf(packages: PackageManager, pkg: String): Set<String>? = runCatching {
            digests(packages.getPackageInfo(pkg, PackageManager.GET_SIGNING_CERTIFICATES).signingInfo?.apkContentsSigners)
        }.getOrNull()

        /**
         * The same for the APK the helper runs from: the first readable `.apk` of [classPath] (`CLASSPATH`, what
         * `pm path` printed). GET_SIGNATURES too: Android 10 reads an archive's certificates only for that flag.
         */
        fun archiveSigners(packages: PackageManager, classPath: String?): Set<String>? = classPath.orEmpty()
            .split(':', '\n')
            .map(String::trim)
            .filter { it.endsWith(".apk") }
            .firstNotNullOfOrNull { apk ->
                runCatching {
                    @Suppress("DEPRECATION")
                    val flags = PackageManager.GET_SIGNING_CERTIFICATES or PackageManager.GET_SIGNATURES
                    digests(packages.getPackageArchiveInfo(apk, flags)?.signingInfo?.apkContentsSigners)
                }.getOrNull()
            }

        /** Each certificate's SHA-256 as hex; null for none. */
        fun digests(signers: Array<Signature>?): Set<String>? = signers?.takeIf { it.isNotEmpty() }?.map { signature ->
            java.security.MessageDigest.getInstance("SHA-256").digest(signature.toByteArray()).joinToString("") { "%02x".format(it) }
        }?.toSet()
    }
}

/**
 * Who the helper answers ([CallerPolicy.helperServes]): the app ([appUid], looked up again when a caller doesn't match,
 * so an app installed again is known) and the helper's own user ([helperUid]: the shell or root that runs it, such as
 * Shizuku ending its service). Checked for every call before anything runs ([CaptureHelperService]).
 */
internal class HelperCallers(private val helperUid: Int = Process.myUid(), private val appUid: () -> Int?) {
    @Volatile private var known: Int? = null

    /** Throws [SecurityException] unless [caller] may use the helper. */
    fun check(caller: Int) {
        if (CallerPolicy.helperServes(caller, helperUid, known)) return
        known = appUid()
        if (!CallerPolicy.helperServes(caller, helperUid, known)) throw SecurityException("uid $caller may not use the capture helper")
    }

    companion object {
        /** Shizuku runs the helper for this app: its package's UID as installed. */
        fun ofPackage(context: Context) = HelperCallers {
            runCatching { context.packageManager.getPackageUid(BuildConfig.APPLICATION_ID, 0) }.getOrNull()
        }
    }
}
