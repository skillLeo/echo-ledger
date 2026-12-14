package com.echoledger.mobile.ui.design

import com.echoledger.mobile.core.SourceApp
import com.echoledger.mobile.testsupport.ScreenTest
import com.echoledger.mobile.testsupport.installWhatsAppStandIn
import com.echoledger.mobile.testsupport.pumpUntil
import com.echoledger.mobile.ui.v2.components.EchoSourceLogo
import com.echoledger.mobile.ui.v2.theme.EchoV2Theme
import com.echoledger.mobile.ui.v2.tokens.EchoTokens
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.FixMethodOrder
import org.junit.Test
import org.junit.runners.MethodSorters

/**
 * The icon cache lives as long as the test process, but each test has a new phone: a test where WhatsApp is not
 * installed must not draw the WhatsApp icon an earlier test installed (the source badge in a picture changed with the
 * order the tests ran in).
 */
@FixMethodOrder(MethodSorters.NAME_ASCENDING)
class AppIconsAcrossTestsTest : ScreenTest() {
    private fun key(): String {
        val px = with(compose.density) { EchoTokens.Component.avatarSize.roundToPx() }
        return "v2-source:WHATSAPP:$px"
    }

    private fun drawLogo() {
        show { EchoV2Theme(darkTheme = false) { EchoSourceLogo(SourceApp.WHATSAPP) } }
        pumpUntil("the icon read") { !AppIcons.busy && AppIcons.isCached(key()) }
        compose.waitForIdle()
    }

    @Test
    fun a_withWhatsAppInstalledItsIconShows() {
        app.installWhatsAppStandIn()
        drawLogo()
        assertNotNull(AppIcons.cached(key()))
    }

    @Test
    fun b_onANewPhoneWithoutWhatsAppNoIconIsLeftOver() {
        drawLogo()
        assertNull("the icon of a WhatsApp an earlier test installed", AppIcons.cached(key()))
    }
}
