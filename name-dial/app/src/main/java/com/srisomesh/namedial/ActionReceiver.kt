package com.srisomesh.namedial

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.telecom.Call

/** Decline / Hang up buttons on the call notification. */
class ActionReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        val call = CallState.primary() ?: return
        when (intent.action) {
            DECLINE -> if (CallState.state(call) == Call.STATE_RINGING) call.reject(false, null) else call.disconnect()
            HANGUP -> call.disconnect()
        }
    }

    companion object {
        const val DECLINE = "com.srisomesh.namedial.DECLINE"
        const val HANGUP = "com.srisomesh.namedial.HANGUP"
    }
}
