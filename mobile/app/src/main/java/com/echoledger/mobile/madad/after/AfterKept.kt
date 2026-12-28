package com.echoledger.mobile.madad.after

import androidx.compose.foundation.ScrollState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel

/** Things that are made once and stay, by their name. */
open class Kept {
    private val all = mutableMapOf<String, Any>()

    @Suppress("UNCHECKED_CAST")
    fun <T : Any> keep(name: String, make: () -> T): T = all.getOrPut(name, make) as T

    fun drop(name: String) {
        all.remove(name)
    }
}

/**
 * What our user chose and typed on the page of one call. It lives as long as that page is open, also while they listen to a
 * place in the recording: Back leads to where they were. When the page closes, so do its presses.
 */
class AfterKept internal constructor(outer: CoroutineScope) : Kept() {
    internal val scope = CoroutineScope(outer.coroutineContext + SupervisorJob(outer.coroutineContext[Job]))

    internal fun close() = scope.cancel()
}

/** A new one for each page [of], closed with it. */
@Composable
internal fun rememberAfterKept(of: Any?): AfterKept {
    val outer = rememberCoroutineScope()
    val kept = remember(of) { AfterKept(outer) }
    DisposableEffect(kept) { onDispose { kept.close() } }
    return kept
}

/** What is typed in a field called [name] of this page. */
@Composable
internal fun <T> Kept.typed(name: String, start: () -> T): MutableState<T> = remember(this, name) { keep(name) { mutableStateOf(start()) } }

/** Where the page stands, each [step] of it for itself: a new one begins at its top. */
internal fun Kept.place(step: String): ScrollState = keep("place $step") { ScrollState(0) }
