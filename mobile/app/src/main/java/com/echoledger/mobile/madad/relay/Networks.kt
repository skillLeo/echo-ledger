package com.echoledger.mobile.madad.relay

import android.content.Context
import android.net.ConnectivityManager
import android.net.Network

/** Tells when the phone has changed to another network, from Wi-Fi to mobile data for example. */
fun interface Networks {
    /** [onNew] comes on a thread of the system and must not wait. Closing it ends the watch. */
    fun watch(onNew: () -> Unit): AutoCloseable
}

class PhoneNetworks(context: Context) : Networks {
    private val manager = context.applicationContext.getSystemService(ConnectivityManager::class.java)

    override fun watch(onNew: () -> Unit): AutoCloseable {
        val callback = object : ConnectivityManager.NetworkCallback() {
            // The one of now, or none: Android names it right after the start, and that is no change. The first network of a
            // call that began without one is a new one, and so is one that comes back after a hole.
            private var last: Network? = runCatching { manager.activeNetwork }.getOrNull()

            override fun onAvailable(network: Network) {
                val changed = last != network
                last = network
                if (changed) onNew()
            }
        }
        // Without it the connection still comes back by itself, only later.
        val watching = runCatching { manager.registerDefaultNetworkCallback(callback) }.isSuccess
        return AutoCloseable { if (watching) runCatching { manager.unregisterNetworkCallback(callback) } }
    }
}
