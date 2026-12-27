package com.echoledger.mobile.madad

import android.os.Bundle
import android.view.WindowManager
import android.widget.Toast
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableLongStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.lifecycle.lifecycleScope
import java.io.File
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/**
 * Debug builds only: plays a saved call on the call screens, with the times it was made with.
 *
 * ```
 * adb push tools/madad-pretend-call/calls/story-ar.jsonl /sdcard/Android/data/com.echoledger.mobile.debug/files/
 * adb shell am start -n com.echoledger.mobile.debug/com.echoledger.mobile.madad.StoryActivity --es story story-ar --es reads ur --ef speed 1
 * ```
 *
 * A tap that would go to the part that records is only shown. It is hidden from screen shares, as the real screen is;
 * `--ez seen true` shows what stands there when it is not.
 */
class StoryActivity : ComponentActivity() {
    private val feed = CallFeed(needs = { })
    private var clock by mutableLongStateOf(0L)

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        enableEdgeToEdge()
        val seen = intent.getBooleanExtra("seen", false)
        if (!seen) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE)
        val reads = intent.getStringExtra("reads") ?: "ur"
        val actions = CallActions(
            send = { said(it.name) },
            back = ::finish,
            languages = { said("languages") },
            mark = { said("mark") },
            pause = { said("pause") },
            resume = { said("resume") },
            stop = ::finish,
            openAndCall = { said("open") },
            hear = { said("hear ${it.kind}") }
        )
        setContent {
            CallTheme(reads, dark = isSystemInDarkTheme()) {
                val now by feed.now.collectAsState()
                // Read back, never assumed: the same question the real screen asks.
                val hidden = window.attributes.flags and WindowManager.LayoutParams.FLAG_SECURE != 0
                Box(Modifier.fillMaxSize().background(CallLook.colors.panel).safeDrawingPadding()) {
                    CallScreen(now, CallAround(hidden, "Madad", { clock }, myVoice = true, theirVoice = false), actions)
                }
            }
        }
        lifecycleScope.launch { play(intent.getStringExtra("story") ?: "story-ar", intent.getFloatExtra("speed", 1f)) }
    }

    private suspend fun play(story: String, speed: Float) {
        // Only from this app's own folder: a name is a name, never a way to another place.
        val file = File(getExternalFilesDir(null), "${File(story).name}.jsonl")
        val messages = withContext(Dispatchers.IO) { if (file.isFile) file.readLines().filter { "\"seq\"" in it } else emptyList() }
        if (messages.isEmpty()) said("No saved call: $file")
        for (message in messages) {
            val at = CallJson.decodeFromString<CallMessage>(message).atMs
            while (clock < at) {
                val step = minOf(at - clock, SECOND)
                delay((step / speed).toLong())
                clock += step
            }
            feed.take(message)
        }
    }

    private fun said(what: String) = Toast.makeText(this, what, Toast.LENGTH_SHORT).show()

    override fun onDestroy() {
        feed.close()
        super.onDestroy()
    }

    private companion object {
        const val SECOND = 1_000L
    }
}
