package com.echoledger.mobile.madad.relay

import android.app.Application
import android.net.ConnectivityManager
import android.net.Network
import androidx.test.core.app.ApplicationProvider
import org.junit.Assert.assertEquals
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadows.ShadowNetwork

/** What the phone calls another network, by what Android tells it. */
@RunWith(RobolectricTestRunner::class)
@Config(sdk = [34], application = Application::class)
class PhoneNetworksTest {
    private val app = ApplicationProvider.getApplicationContext<Application>()
    private val manager = app.getSystemService(ConnectivityManager::class.java)
    private var told = 0

    private fun watch(): (Network) -> Unit {
        PhoneNetworks(app).watch { told++ }
        val callback = shadowOf(manager).networkCallbacks.single()
        return callback::onAvailable
    }

    @Test
    fun `the network of now is no change, and the next one is`() {
        val android = watch()
        android(manager.activeNetwork!!)
        assertEquals(0, told)
        android(ShadowNetwork.newInstance(77))
        android(ShadowNetwork.newInstance(77))
        assertEquals(1, told)
    }

    @Test
    fun `the first network of a call that began without one is a new one`() {
        shadowOf(manager).setActiveNetworkInfo(null)
        assertEquals(null, manager.activeNetwork)
        watch()(ShadowNetwork.newInstance(77))
        assertEquals(1, told)
    }
}
