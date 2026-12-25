package com.echoledger.mobile.testsupport

import android.view.View
import android.view.ViewGroup
import androidx.compose.ui.node.RootForTest

/** The Compose content of a floating window, however many views its root wraps around it. */
internal fun composeRootOf(window: View): RootForTest {
    var view = window
    while (view !is RootForTest) view = checkNotNull((view as? ViewGroup)?.getChildAt(0)) { "no Compose content in $window" }
    return view
}
