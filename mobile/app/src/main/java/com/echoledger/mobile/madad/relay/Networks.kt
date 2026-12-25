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
            private var last: Network? = null

            // Android names the network of now right after the start: that is no change. One that comes back after a hole
            // is a new one to it.
            override fun onAvailable(network: Network) {
                val changed = last != null && last != network
                last = network
                if (changed) onNew()
            }
        }
        // Without it the connection still comes back by itself, only later.
        val watching = runCatching { manager.registerDefaultNetworkCallback(callback) }.isSuccess
        return AutoCloseable { if (watching) runCatching { manager.unregisterNetworkCallback(callback) } }
    }
}
