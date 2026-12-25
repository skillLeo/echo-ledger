package com.echoledger.mobile.core

import com.echoledger.mobile.data.FilingRuleDto

/**
 * Why a recording is in its project when nobody moved it there, as the computer's recording page says it
 * (FiledByLineV2): one of the project's contacts was on the call, or one of its filing rules matched, and which.
 */
object FiledBy {
    sealed interface Reason {
        data class Contact(val project: String) : Reason

        data class TitleRule(val text: String) : Reason

        data class AppRule(val app: String) : Reason

        /** A rule filed it, but the rules can't say which (not loaded, or changed since). */
        data object Rule : Reason
    }

    /**
     * Null when it was put in its project by hand, has no project, or the server doesn't say. [rules] are the
     * project's, null while they load or when they can't be read: a rule then says only that a rule filed it.
     */
    fun reason(
        filedBy: String?,
        project: String?,
        title: String?,
        sourceApp: String?,
        sourceAppLabel: String?,
        rules: List<FilingRuleDto>?
    ): Reason? {
        if (project == null) return null
        return when (filedBy) {
            "contact" -> Reason.Contact(project)

            "rule" -> {
                val heading = title.orEmpty().lowercase()
                val byTitle = rules?.firstOrNull {
                    it.kind == "title" && it.value.isNotBlank() && heading.contains(it.value.trim().lowercase())
                }
                val byApp = rules?.firstOrNull { it.kind == "app" && it.value == sourceApp }
                when {
                    byTitle != null -> Reason.TitleRule(byTitle.value.trim())
                    byApp != null -> Reason.AppRule(sourceAppLabel?.takeIf { it.isNotBlank() } ?: byApp.value)
                    else -> Reason.Rule
                }
            }

            else -> null
        }
    }
}
