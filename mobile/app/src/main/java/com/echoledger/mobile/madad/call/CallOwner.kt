package com.echoledger.mobile.madad.call

/**
 * Whose call it is: a server, this phone's sign-in there, and the workspace. A device's id is not enough: the server gives
 * it again to the same install, whoever signs in next.
 */
internal data class CallOwner(val server: String?, val device: String?, val signIn: Long, val workspace: Long?) {
    /** Whether [now] is somebody else, or nobody. A workspace that was not known yet is no other one. */
    fun left(now: CallOwner): Boolean = server != now.server || device != now.device || signIn != now.signIn ||
        (workspace != null && now.workspace != null && workspace != now.workspace)
}
