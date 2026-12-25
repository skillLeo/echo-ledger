package com.echoledger.mobile.madad

import androidx.compose.ui.text.font.Font
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import com.echoledger.mobile.R

/**
 * IBM Plex Sans Arabic (bundled, OFL: assets/licenses), as in the design and on the computer: Arabic rows, and the call
 * screens' own words in Arabic and Urdu. Only the call uses it; the rest of the app keeps its letters (ui/design/Type.kt).
 */
internal val PlexArabic = FontFamily(
    Font(R.font.ibm_plex_sans_arabic_400, FontWeight.Normal),
    Font(R.font.ibm_plex_sans_arabic_500, FontWeight.Medium),
    Font(R.font.ibm_plex_sans_arabic_600, FontWeight.SemiBold)
)
