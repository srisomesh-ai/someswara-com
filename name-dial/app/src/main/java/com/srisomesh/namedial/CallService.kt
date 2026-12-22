package com.srisomesh.namedial

import android.content.Intent
import android.telecom.Call
import android.telecom.CallAudioState
import android.telecom.InCallService

/**
 * Android binds this while there is a call, because Name Dial is the default phone app.
 * Here the caller's network name (CNAP) is read and saved, so the call log can show it later.
 */
class CallService : InCallService() {

    private val callback = object : Call.Callback() {
        override fun onStateChanged(call: Call, state: Int) = update(call)
        override fun onDetailsChanged(call: Call, details: Call.Details) = update(call)
    }

    override fun onCreate() {
        super.onCreate()
        CallState.service = this
    }

    override fun onDestroy() {
        if (CallState.service === this) CallState.service = null
        super.onDestroy()
    }

    override fun onCallAdded(call: Call) {
        CallState.service = this
        CallState.calls.add(call)
        call.registerCallback(callback)
        remember(call)
        val ringing = CallState.state(call) == Call.STATE_RINGING
        Notifier.update(this)
        // Outgoing calls (and a second incoming call during a call) open the call screen.
        // A first incoming call opens it through the full-screen notification.
        // If notifications are switched off, open the screen directly so the call is never invisible.
        val notifOff = getSystemService(android.app.NotificationManager::class.java)?.areNotificationsEnabled() == false
        if (!ringing || CallState.calls.size > 1 || notifOff) openScreen()
        CallState.changed()
    }

    override fun onCallRemoved(call: Call) {
        call.unregisterCallback(callback)
        remember(call)
        CallState.calls.remove(call)
        if (CallState.calls.isEmpty()) CallState.clearCache()
        Notifier.update(this)
        CallState.changed()
    }

    override fun onCallAudioStateChanged(audioState: CallAudioState?) {
        CallState.audio = audioState
        CallState.changed()
    }

    private fun update(call: Call) {
        remember(call)
        Notifier.update(this)
        CallState.changed()
    }

    /** Saves the network name for this number, and notes what arrived for Diagnostics. */
    private fun remember(call: Call) {
        try {
            Diag.record(this, call)
            CallState.networkName(call)?.let { NameStore.get(this).put(CallState.number(call), it) }
        } catch (_: Exception) {
        }
    }

    private fun openScreen() {
        try {
            startActivity(Intent(this, InCallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        } catch (_: Exception) {
        }
    }
}
