package com.echoledger.mobile.madad.after

import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.net.Uri
import androidx.core.content.FileProvider
import com.echoledger.mobile.madad.agreed.OldCardsWorker
import com.echoledger.mobile.madad.agreed.ShareDoor
import com.echoledger.mobile.share.WhatsAppShare
import java.io.File
import java.util.UUID

/** Where a message leaves the app. Nothing goes out here: our user presses Send there. Each says whether something opened. */
interface AfterDoor {
    /** WhatsApp is on this phone. */
    val hasWhatsApp: Boolean

    /** [chat] is the chat with the message in it; without one our user picks the chat in WhatsApp. */
    fun whatsApp(chat: String?, text: String): Boolean

    fun share(text: String): Boolean

    /** An empty folder for a file that is handed to another app. */
    fun folder(): File

    fun paper(file: File): Boolean
}

/** WhatsApp and the share sheet of this phone. */
internal class PhoneDoor(private val context: Context) : AfterDoor {
    private val app: String? get() = WhatsAppShare.target(WhatsAppShare.installed(context))

    override val hasWhatsApp: Boolean get() = app != null

    override fun whatsApp(chat: String?, text: String): Boolean {
        val to = app
        if (to != null && chat != null && chat.startsWith(CHAT)) {
            try {
                context.startActivity(
                    Intent(Intent.ACTION_VIEW, Uri.parse(chat)).setPackage(to).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK)
                )
                return true
            } catch (_: ActivityNotFoundException) {
                // This WhatsApp does not open chats by their address: the message goes to it as a text.
            } catch (_: SecurityException) {
            }
        }
        return WhatsAppShare.start(context, WhatsAppShare.textIntent(text, to))
    }

    override fun share(text: String): Boolean = WhatsAppShare.start(context, WhatsAppShare.textIntent(text, null))

    /** Behind the FileProvider beside the pictures of agreements, and deleted after a day as they are. */
    override fun folder(): File {
        ShareDoor.clearOld(context)
        OldCardsWorker.later(context)
        return File(ShareDoor.root(context), "${UUID.randomUUID()}").apply { mkdirs() }
    }

    override fun paper(file: File): Boolean {
        val uri = FileProvider.getUriForFile(context, "${context.packageName}.exports", file)
        val send = Intent(Intent.ACTION_SEND).setType("application/pdf").putExtra(Intent.EXTRA_STREAM, uri)
            .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
        send.clipData = ClipData.newRawUri("", uri)
        return WhatsAppShare.start(context, send)
    }

    private companion object {
        const val CHAT = "https://wa.me/"
    }
}
