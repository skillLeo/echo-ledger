package com.echoledger.mobile.madad.call

import android.content.Context
import android.content.Intent
import android.os.Bundle
import androidx.fragment.app.FragmentActivity
import com.echoledger.mobile.ui.promptUnlock
import kotlinx.coroutines.CompletableDeferred

/**
 * The app lock in front of what the call's window shows of the app. A window over another app can't ask for a finger, so a
 * page of its own does: it is nothing but the question, and the call's app is there again behind it.
 */
internal object CallUnlock {
    @Volatile
    private var waits: CompletableDeferred<Boolean>? = null

    /** False: our user did not unlock. */
    suspend fun ask(context: Context): Boolean {
        val answer = CompletableDeferred<Boolean>()
        waits?.complete(false)
        waits = answer
        try {
            val page = Intent(context, CallUnlockActivity::class.java)
            runCatching { context.startActivity(page.addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_NO_ANIMATION)) }
                .onFailure { return false }
            return answer.await()
        } finally {
            if (waits === answer) waits = null
        }
    }

    fun answers(unlocked: Boolean) {
        waits?.complete(unlocked)
    }

    val isAsked: Boolean get() = waits?.isActive == true
}

class CallUnlockActivity : FragmentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Made again by the system after the question is over: nobody waits for an answer.
        if (savedInstanceState != null || !CallUnlock.isAsked) return finish()
        prompt(this) { unlocked ->
            CallUnlock.answers(unlocked)
            finish()
        }
    }

    override fun onDestroy() {
        super.onDestroy()
        CallUnlock.answers(false)
    }

    internal companion object {
        /** Tests answer it themselves. */
        var prompt: (FragmentActivity, (Boolean) -> Unit) -> Unit = { activity, done -> promptUnlock(activity, onResult = done) }
    }
}
