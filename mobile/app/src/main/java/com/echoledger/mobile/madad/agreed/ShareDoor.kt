package com.echoledger.mobile.madad.agreed

import android.content.ClipData
import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.net.Uri
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.core.content.FileProvider
import androidx.work.CoroutineWorker
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import com.echoledger.mobile.share.WhatsAppShare
import java.io.File
import java.util.UUID
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext

/**
 * The phone's share sheet, with the picture of the card in the app's cache behind the FileProvider. The picture's file is
 * named by its day alone, and is deleted after a day ([OldCardsWorker]).
 */
internal class ShareDoor(private val context: Context) : CardDoor {
    override suspend fun picture(card: AgreementCard): Uri? = withContext(Dispatchers.IO) {
        try {
            clearOld(context)
            // A folder of its own: a share sheet that is still open finds its own picture or none, never another person's.
            val file = File(File(root(context), "${UUID.randomUUID()}").apply { mkdirs() }, "agreement-${card.day}.png")
            OldCardsWorker.later(context)
            val drawn = drawCard(context, card).asAndroidBitmap()
            check(file.outputStream().use { drawn.compress(Bitmap.CompressFormat.PNG, 100, it) })
            FileProvider.getUriForFile(context, "${context.packageName}.exports", file)
        } catch (e: CancellationException) {
            throw e
        } catch (_: Exception) {
            null
        }
    }

    override fun open(picture: Uri?, text: String): Boolean {
        val send = Intent(Intent.ACTION_SEND).putExtra(Intent.EXTRA_TEXT, text)
        if (picture == null) {
            send.setType("text/plain")
        } else {
            send.setType("image/png").putExtra(Intent.EXTRA_STREAM, picture).addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION)
            send.clipData = ClipData.newRawUri("", picture)
        }
        return WhatsAppShare.start(context, send)
    }

    companion object {
        /** The folder in res/xml/export_paths.xml. */
        const val DIR = "agreed"
        const val KEEP_MS = 24 * 60 * 60_000L

        fun root(context: Context) = File(context.cacheDir, DIR)

        fun clearOld(context: Context): Int = WhatsAppShare.clearCopies(root(context), KEEP_MS)
    }
}

/** Deletes the pictures of the cards a day after they were made, also when nobody opens the app. */
internal class OldCardsWorker(context: Context, params: WorkerParameters) : CoroutineWorker(context, params) {
    override suspend fun doWork(): Result = withContext(Dispatchers.IO) {
        ShareDoor.clearOld(applicationContext)
        Result.success()
    }

    companion object {
        fun later(context: Context) {
            val request = OneTimeWorkRequestBuilder<OldCardsWorker>().setInitialDelay(ShareDoor.KEEP_MS, TimeUnit.MILLISECONDS).build()
            WorkManager.getInstance(context).enqueue(request)
        }
    }
}
