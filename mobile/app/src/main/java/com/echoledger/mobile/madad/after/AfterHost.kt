package com.echoledger.mobile.madad.after

import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.ime
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.collectAsState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import com.echoledger.mobile.EchoLedgerApp
import com.echoledger.mobile.MainActivity
import com.echoledger.mobile.ui.MainViewModel

/** Which page of a call the app is asked for: "What now?" of a recording, or the answer to a page. */
sealed interface AfterTarget {
    val id: String

    data class Call(override val id: String) : AfterTarget

    data class Page(override val id: String) : AfterTarget

    companion object {
        /** From what a notice or a link asks for. Anything that is not an id leads nowhere. */
        fun of(open: String?): AfterTarget? {
            fun id(prefix: String) = open?.takeIf { it.startsWith(prefix) }?.removePrefix(prefix)?.takeIf { ID.matches(it) }
            return id(MainActivity.OPEN_WHAT_NOW_PREFIX)?.let { Call(it) } ?: id(MainActivity.OPEN_PAGE_ANSWER_PREFIX)?.let { Page(it) }
        }

        private val ID = Regex("[A-Za-z0-9_-]{1,64}")
    }
}

/** The pages after a call in the app's shell. */
@Composable
internal fun AfterHost(
    vm: MainViewModel,
    target: AfterTarget,
    onBack: () -> Unit,
    onHear: (recording: String, atMs: Long) -> Unit,
    onProject: (String) -> Unit,
    kept: AfterKept
) {
    val context = LocalContext.current
    val app = context.applicationContext as EchoLedgerApp
    val settings by vm.settings.collectAsState()
    val library by vm.library.collectAsState()
    val door = remember(context) { PhoneDoor(context) }
    val memory = remember(app) { AfterMemory(app) }
    val around = AfterAround(
        source = { language -> ServerAfter(language) { app.graph.api() } },
        door = door,
        onBack = onBack,
        // A recording that this phone does not have has no button to hear it.
        onHear = onHear.takeIf { target !is AfterTarget.Call || library.any { it.id == target.id && !it.deleted } },
        onKeep = { session ->
            memory.done(session)
            onBack()
        },
        onProject = onProject,
        asks = memory,
        languageChosen = WhatNow.languageChosen(settings),
        kept = kept
    )
    when (target) {
        is AfterTarget.Call -> {
            LaunchedEffect(target) { WhatNow.opened(app, target.id) }
            CallAfterPlace(target.id, around)
        }

        is AfterTarget.Page -> AnswerPlace(target.id, around)
    }
}

/**
 * Opens "What now?" by itself for a call that has just ended, only while the app is in front, [free] (no other page, sheet or
 * recording) and nobody types. Else the notice stays.
 */
@Composable
internal fun WhatNowComes(free: Boolean, onOpen: (AfterTarget) -> Unit) {
    val owner = LocalLifecycleOwner.current
    val context = LocalContext.current
    val isFree by rememberUpdatedState(free && WindowInsets.ime.getBottom(LocalDensity.current) == 0)
    val open by rememberUpdatedState(onOpen)
    LaunchedEffect(owner) {
        owner.repeatOnLifecycle(Lifecycle.State.RESUMED) {
            WhatNow.comes.collect { session ->
                if (isFree) {
                    WhatNow.opened(context, session)
                    open(AfterTarget.Call(session))
                }
            }
        }
    }
}
