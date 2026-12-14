package com.echoledger.mobile.ui

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.consumeWindowInsets
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier

/**
 * The app's screens under its Scaffold: the Scaffold's [padding] (the status bar above, the bottom bar or the navigation
 * bar below), with those insets marked as used. A screen that pads for the bars itself (the new design's shell and its
 * pages) then gets each bar once: without it the status bar's height was added twice, an empty band above the recording
 * page's back arrow, and the navigation bar's twice under the bottom bar.
 */
@Composable
fun ScaffoldBody(padding: PaddingValues, content: @Composable BoxScope.() -> Unit) =
    Box(Modifier.fillMaxSize().padding(padding).consumeWindowInsets(padding), content = content)
