package com.echoledger.mobile.testsupport

import android.widget.Magnifier
import org.robolectric.annotation.Implementation
import org.robolectric.annotation.Implements

/**
 * The text magnifier a long press on selectable words opens draws into a window surface the test phone does not have,
 * and closing it then fails on that missing surface. In tests the magnifier shows, moves and closes nothing.
 */
@Implements(value = Magnifier::class, minSdk = 28)
class QuietMagnifier {
    @Implementation
    fun show(sourceCenterX: Float, sourceCenterY: Float) = Unit

    @Implementation
    fun show(sourceCenterX: Float, sourceCenterY: Float, magnifierCenterX: Float, magnifierCenterY: Float) = Unit

    @Implementation
    fun update() = Unit

    @Implementation
    fun dismiss() = Unit
}
