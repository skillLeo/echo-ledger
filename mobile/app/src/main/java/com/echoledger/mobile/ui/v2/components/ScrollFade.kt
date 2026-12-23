package com.echoledger.mobile.ui.v2.components

import androidx.compose.foundation.ScrollState
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.BlendMode
import androidx.compose.ui.graphics.Brush
import androidx.compose.ui.graphics.CompositingStrategy
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.unit.Dp
import com.echoledger.mobile.ui.v2.tokens.EchoTokens

/**
 * Fades a scrolled column's edges where there is more of it: the top while it can scroll back, the bottom while it can
 * scroll on, each over [length]. Only what the column draws fades; whatever is under it stays as it is.
 */
fun Modifier.scrollFade(scroll: ScrollState, length: Dp = EchoTokens.Space.s24): Modifier = this
    .graphicsLayer { compositingStrategy = CompositingStrategy.Offscreen }
    .drawWithContent {
        drawContent()
        val edge = length.toPx().coerceAtMost(size.height / 2)
        if (edge <= 0f) return@drawWithContent
        // A mask: only its alpha counts, so any solid colour does.
        val solid = EchoTokens.Dark.bgCanvas
        val clear = solid.copy(alpha = 0f)
        if (scroll.canScrollBackward) {
            drawRect(
                Brush.verticalGradient(listOf(clear, solid), startY = 0f, endY = edge),
                size = Size(size.width, edge),
                blendMode = BlendMode.DstIn
            )
        }
        if (scroll.canScrollForward) {
            val top = size.height - edge
            drawRect(
                Brush.verticalGradient(listOf(solid, clear), startY = top, endY = size.height),
                topLeft = Offset(0f, top),
                size = Size(size.width, edge),
                blendMode = BlendMode.DstIn
            )
        }
    }
