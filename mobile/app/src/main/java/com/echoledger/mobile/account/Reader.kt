package com.echoledger.mobile.account

import android.content.Context
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.core.Owner
import com.echoledger.mobile.data.LocalRecording
import com.echoledger.mobile.data.asSeenBy
import com.echoledger.mobile.data.isReadableBy
import kotlinx.coroutines.runBlocking

/**
 * Who is signed in on this phone ([com.echoledger.mobile.data.AppSettings.reader]), for what is drawn outside the app's pages
 * (notices, the card after a call); null while nobody is. A process that has not read the settings yet reads them here: the
 * person's own call must not lose its name then.
 */
internal fun readerHere(context: Context): Owner? {
    val graph = (context.applicationContext as? EchoLedgerApp)?.graph ?: return null
    return (graph.liveSettings.value ?: runBlocking { graph.settings.current() }).reader
}

/** Whether whoever is signed in here may read what this recording says of itself. */
internal fun LocalRecording.isReadableHere(context: Context): Boolean = isReadableBy(readerHere(context))

/** This recording as whoever is signed in here may see it ([asSeenBy]). */
internal fun LocalRecording.asSeenHere(context: Context): LocalRecording = asSeenBy(readerHere(context))
