package com.echoledger.mobile.testsupport

import android.app.Application
import androidx.test.core.app.ApplicationProvider
import com.echoledger.mobile.EchoLedgerApp
import kotlinx.coroutines.cancel
import org.junit.rules.ExternalResource

/**
 * For a Robolectric test outside [AppTest] that runs in the real app: the app ends with the test, as it does there. One that
 * goes on follows the next tests' calls and sign-ins in the same process and writes what it thinks of them, last.
 * EveryAppEndsTest looks that each such class has it.
 */
class EndsTheApp : ExternalResource() {
    override fun after() {
        val app = ApplicationProvider.getApplicationContext<Application>() as? EchoLedgerApp ?: return
        app.graph.scope.cancel()
        awaitAppIdle()
    }
}
