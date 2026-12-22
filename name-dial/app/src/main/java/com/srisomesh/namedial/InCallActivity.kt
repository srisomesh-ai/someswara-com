package com.srisomesh.namedial

import android.app.Activity
import android.app.AlertDialog
import android.content.Intent
import android.graphics.drawable.GradientDrawable
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.os.PowerManager
import android.telecom.Call
import android.telecom.CallAudioState
import android.telecom.PhoneAccountHandle
import android.telecom.TelecomManager
import android.telecom.VideoProfile
import android.view.Gravity
import android.view.MotionEvent
import android.view.View
import android.view.WindowManager
import android.widget.GridLayout
import android.widget.LinearLayout
import android.widget.TextView

/** The screen shown during a call. */
class InCallActivity : Activity() {

    companion object { const val EXTRA_ANSWER = "answer" }

    private val handler = Handler(Looper.getMainLooper())
    private lateinit var simLine: TextView
    private lateinit var nameView: TextView
    private lateinit var sourceView: TextView
    private lateinit var numberView: TextView
    private lateinit var statusView: TextView
    private lateinit var otherView: TextView
    private lateinit var dtmfView: TextView
    private lateinit var keypad: LinearLayout
    private lateinit var controls: LinearLayout
    private lateinit var ringButtons: LinearLayout
    private lateinit var endButton: View
    private lateinit var muteBtn: LinearLayout
    private lateinit var speakerBtn: LinearLayout
    private lateinit var holdBtn: LinearLayout
    private lateinit var keypadBtn: LinearLayout
    private var proximity: PowerManager.WakeLock? = null
    private var simDialog: AlertDialog? = null
    private var ended = false

    private val listener: () -> Unit = { refresh() }
    private val tick = object : Runnable {
        override fun run() { refresh(); handler.postDelayed(this, 1000) }
    }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        if (Build.VERSION.SDK_INT >= 27) {
            setShowWhenLocked(true); setTurnScreenOn(true)
        } else {
            @Suppress("DEPRECATION")
            window.addFlags(WindowManager.LayoutParams.FLAG_SHOW_WHEN_LOCKED or WindowManager.LayoutParams.FLAG_TURN_SCREEN_ON)
        }
        window.addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON)
        window.statusBarColor = 0xFF0B1A14.toInt()
        window.navigationBarColor = 0xFF0B1A14.toInt()
        buildUi()
        val pm = getSystemService(PowerManager::class.java)
        if (pm.isWakeLockLevelSupported(PowerManager.PROXIMITY_SCREEN_OFF_WAKE_LOCK))
            proximity = pm.newWakeLock(PowerManager.PROXIMITY_SCREEN_OFF_WAKE_LOCK, "namedial:proximity")
        handleIntent(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        handleIntent(intent)
    }

    private fun handleIntent(i: Intent?) {
        if (i?.getBooleanExtra(EXTRA_ANSWER, false) == true) {
            i.removeExtra(EXTRA_ANSWER)
            answer()
        }
    }

    override fun onStart() {
        super.onStart()
        CallState.addListener(listener)
        handler.post(tick)
    }

    override fun onStop() {
        CallState.removeListener(listener)
        handler.removeCallbacks(tick)
        super.onStop()
    }

    override fun onDestroy() {
        releaseProximity()
        simDialog?.dismiss()
        super.onDestroy()
    }

    private fun buildUi() {
        val c = this
        val root = Ui.col(c).apply {
            background = GradientDrawable(GradientDrawable.Orientation.TOP_BOTTOM, intArrayOf(0xFF0B1A14.toInt(), 0xFF101418.toInt()))
            gravity = Gravity.CENTER_HORIZONTAL
            setPadding(Ui.dp(c, 24), Ui.dp(c, 48), Ui.dp(c, 24), Ui.dp(c, 40))
        }
        simLine = Ui.text(c, "", 13f, Ui.MUTED).apply { gravity = Gravity.CENTER }
        nameView = Ui.text(c, "", 32f, Ui.TEXT, true).apply { gravity = Gravity.CENTER; setPadding(0, Ui.dp(c, 18), 0, 0) }
        sourceView = Ui.text(c, "", 13f, Ui.GREEN).apply { gravity = Gravity.CENTER }
        numberView = Ui.text(c, "", 18f, Ui.MUTED).apply { gravity = Gravity.CENTER; setPadding(0, Ui.dp(c, 6), 0, 0) }
        statusView = Ui.text(c, "", 16f, Ui.TEXT).apply { gravity = Gravity.CENTER; setPadding(0, Ui.dp(c, 12), 0, 0) }
        otherView = Ui.text(c, "", 14f, Ui.AMBER).apply {
            gravity = Gravity.CENTER
            setPadding(Ui.dp(c, 12), Ui.dp(c, 8), Ui.dp(c, 12), Ui.dp(c, 8))
            visibility = View.GONE
            setOnClickListener { swap() }
        }
        listOf(simLine, nameView, sourceView, numberView, statusView, otherView).forEach { root.addView(it, Ui.lp(Ui.MATCH, Ui.WRAP)) }

        root.addView(View(c), Ui.lp(Ui.MATCH, 0, 1f))

        keypad = Ui.col(c).apply { visibility = View.GONE; gravity = Gravity.CENTER_HORIZONTAL }
        dtmfView = Ui.text(c, "", 26f, Ui.TEXT).apply { gravity = Gravity.CENTER }
        keypad.addView(dtmfView, Ui.lp(Ui.MATCH, Ui.WRAP))
        val grid = GridLayout(c).apply { columnCount = 3 }
        "123456789*0#".forEach { ch ->
            val k = Ui.text(c, ch.toString(), 26f, Ui.TEXT).apply {
                gravity = Gravity.CENTER
                background = Ui.oval(0xFF222A33.toInt())
                setOnTouchListener { v, e ->
                    val call = CallState.primary()
                    when (e.action) {
                        MotionEvent.ACTION_DOWN -> { call?.playDtmfTone(ch); dtmfView.append(ch.toString()); v.isPressed = true }
                        MotionEvent.ACTION_UP, MotionEvent.ACTION_CANCEL -> { call?.stopDtmfTone(); v.isPressed = false }
                    }
                    true
                }
            }
            grid.addView(k, GridLayout.LayoutParams().apply {
                width = Ui.dp(c, 64); height = Ui.dp(c, 64)
                setMargins(Ui.dp(c, 10), Ui.dp(c, 6), Ui.dp(c, 10), Ui.dp(c, 6))
            })
        }
        keypad.addView(grid, Ui.lp(Ui.WRAP, Ui.WRAP))
        root.addView(keypad, Ui.lp(Ui.MATCH, Ui.WRAP))

        controls = Ui.row(c).apply { gravity = Gravity.CENTER; setPadding(0, Ui.dp(c, 16), 0, Ui.dp(c, 24)) }
        muteBtn = Ui.circleButton(c, "🎙", "Mute", 0xFF222A33.toInt()) { toggleMute() }
        speakerBtn = Ui.circleButton(c, "🔊", "Speaker", 0xFF222A33.toInt()) { toggleSpeaker() }
        keypadBtn = Ui.circleButton(c, "⌗", "Keypad", 0xFF222A33.toInt()) {
            keypad.visibility = if (keypad.visibility == View.VISIBLE) View.GONE else View.VISIBLE
            refresh()
        }
        holdBtn = Ui.circleButton(c, "⏸", "Hold", 0xFF222A33.toInt()) { toggleHold() }
        listOf(muteBtn, speakerBtn, keypadBtn, holdBtn).forEach { controls.addView(it, Ui.lp(0, Ui.WRAP, 1f)) }
        root.addView(controls, Ui.lp(Ui.MATCH, Ui.WRAP))

        endButton = Ui.circleButton(c, "✆", "End", Ui.RED, 72) { CallState.primary()?.disconnect() }
        root.addView(endButton, Ui.lp(Ui.WRAP, Ui.WRAP))

        ringButtons = Ui.row(c).apply { gravity = Gravity.CENTER }
        ringButtons.addView(Ui.circleButton(c, "✕", "Decline", Ui.RED, 72) {
            CallState.calls.firstOrNull { CallState.state(it) == Call.STATE_RINGING }?.reject(false, null)
        }, Ui.lp(0, Ui.WRAP, 1f))
        ringButtons.addView(Ui.circleButton(c, "✆", "Answer", Ui.GREEN, 72) { answer() }, Ui.lp(0, Ui.WRAP, 1f))
        root.addView(ringButtons, Ui.lp(Ui.MATCH, Ui.WRAP))

        setContentView(root)
    }

    private fun answer() {
        val call = CallState.calls.firstOrNull { CallState.state(it) == Call.STATE_RINGING } ?: return
        call.answer(VideoProfile.STATE_AUDIO_ONLY)
    }

    private fun swap() {
        val p = CallState.primary() ?: return
        val o = CallState.other(p) ?: return
        if (CallState.state(o) == Call.STATE_HOLDING) o.unhold()
    }

    private fun toggleMute() {
        val s = CallState.service ?: return
        s.setMuted(!(CallState.audio?.isMuted ?: false))
    }

    @Suppress("DEPRECATION")
    private fun toggleSpeaker() {
        val s = CallState.service ?: return
        val audio = CallState.audio
        if (audio != null && audio.supportedRouteMask and CallAudioState.ROUTE_BLUETOOTH != 0) {
            // A Bluetooth headset is connected: let the user pick where the sound goes.
            val routes = listOf("Phone" to CallAudioState.ROUTE_WIRED_OR_EARPIECE, "Speaker" to CallAudioState.ROUTE_SPEAKER, "Bluetooth" to CallAudioState.ROUTE_BLUETOOTH)
            AlertDialog.Builder(this).setTitle("Sound through")
                .setItems(routes.map { it.first }.toTypedArray()) { _, i -> s.setAudioRoute(routes[i].second) }
                .show()
            return
        }
        val onSpeaker = audio?.route == CallAudioState.ROUTE_SPEAKER
        s.setAudioRoute(if (onSpeaker) CallAudioState.ROUTE_WIRED_OR_EARPIECE else CallAudioState.ROUTE_SPEAKER)
    }

    private fun toggleHold() {
        val call = CallState.primary() ?: return
        when (CallState.state(call)) {
            Call.STATE_ACTIVE -> call.hold()
            Call.STATE_HOLDING -> call.unhold()
        }
    }

    private fun setOn(btn: LinearLayout, on: Boolean, enabled: Boolean = true) {
        val b = btn.tag as TextView
        b.background = Ui.oval(if (on) Ui.TEXT else 0xFF222A33.toInt())
        b.setTextColor(if (on) Ui.BG else Ui.TEXT)
        btn.alpha = if (enabled) 1f else 0.35f
        b.isEnabled = enabled
    }

    private fun refresh() {
        val call = CallState.primary()
        if (call == null) {
            if (!ended) {
                ended = true
                statusView.text = "Call ended"
                ringButtons.visibility = View.GONE
                controls.visibility = View.GONE
                endButton.visibility = View.GONE
                keypad.visibility = View.GONE
                otherView.visibility = View.GONE
                releaseProximity()
                handler.postDelayed({ finishAndRemoveTask() }, 900)
            }
            return
        }
        ended = false
        val s = CallState.state(call)
        val who = CallState.who(this, call)
        nameView.text = who.name ?: who.number.ifEmpty { "Unknown number" }
        numberView.text = if (who.name != null) who.number else ""
        numberView.visibility = if (who.name != null) View.VISIBLE else View.GONE
        sourceView.text = when (who.source) {
            CallState.Source.NETWORK -> "Name from the network (not in your contacts)"
            CallState.Source.SAVED -> "Name remembered from an earlier call"
            else -> ""
        }
        sourceView.visibility = if (sourceView.text.isEmpty()) View.GONE else View.VISIBLE
        simLine.text = simLabel(call.details?.accountHandle)

        statusView.text = when (s) {
            Call.STATE_RINGING -> "Incoming call"
            Call.STATE_DIALING, Call.STATE_CONNECTING -> "Calling…"
            Call.STATE_SELECT_PHONE_ACCOUNT -> "Choose a SIM"
            Call.STATE_ACTIVE -> elapsed(call)
            Call.STATE_HOLDING -> "On hold"
            Call.STATE_DISCONNECTING -> "Ending…"
            else -> CallState.stateName(s)
        }

        val other = CallState.other(call)
        if (other != null) {
            val ow = CallState.who(this, other)
            val label = ow.name ?: ow.number
            otherView.text = if (CallState.state(other) == Call.STATE_HOLDING) "On hold: $label  ·  tap to switch" else "Also: $label (${CallState.stateName(CallState.state(other))})"
            otherView.visibility = View.VISIBLE
        } else otherView.visibility = View.GONE

        val ringing = s == Call.STATE_RINGING
        ringButtons.visibility = if (ringing) View.VISIBLE else View.GONE
        endButton.visibility = if (ringing) View.GONE else View.VISIBLE
        controls.visibility = if (ringing) View.GONE else View.VISIBLE
        if (ringing) keypad.visibility = View.GONE

        val audio = CallState.audio
        setOn(muteBtn, audio?.isMuted == true)
        setOn(speakerBtn, audio?.route == CallAudioState.ROUTE_SPEAKER || audio?.route == CallAudioState.ROUTE_BLUETOOTH)
        ((speakerBtn.getChildAt(1)) as? TextView)?.text = if (audio?.route == CallAudioState.ROUTE_BLUETOOTH) "Bluetooth" else "Speaker"
        setOn(keypadBtn, keypad.visibility == View.VISIBLE)
        val canHold = call.details?.can(Call.Details.CAPABILITY_HOLD) == true || s == Call.STATE_HOLDING
        setOn(holdBtn, s == Call.STATE_HOLDING, canHold)

        if (s == Call.STATE_SELECT_PHONE_ACCOUNT) askSim(call)

        // Screen off when the phone is held to the ear (earpiece or wired headset, not speaker).
        val earpiece = !ringing && s != Call.STATE_DISCONNECTED && s != Call.STATE_SELECT_PHONE_ACCOUNT &&
            audio?.route.let { it == null || it == CallAudioState.ROUTE_EARPIECE || it == CallAudioState.ROUTE_WIRED_HEADSET }
        if (earpiece) acquireProximity() else releaseProximity()
    }

    private fun elapsed(call: Call): String {
        val t = call.details?.connectTimeMillis ?: 0L
        if (t <= 0) return "Connected"
        val sec = ((System.currentTimeMillis() - t) / 1000).coerceAtLeast(0)
        return if (sec >= 3600) "%d:%02d:%02d".format(sec / 3600, (sec / 60) % 60, sec % 60) else "%02d:%02d".format(sec / 60, sec % 60)
    }

    private fun simLabel(h: PhoneAccountHandle?): String {
        if (h == null) return ""
        val sims = Phone.sims(this)
        if (sims.size < 2) return ""
        return sims.firstOrNull { it.handle == h }?.label ?: ""
    }

    private fun askSim(call: Call) {
        if (simDialog?.isShowing == true) return
        @Suppress("DEPRECATION")
        val handles: List<PhoneAccountHandle> = call.details?.intentExtras?.getParcelableArrayList<PhoneAccountHandle>(Call.AVAILABLE_PHONE_ACCOUNTS)
            ?: Phone.sims(this).map { it.handle }
        if (handles.isEmpty()) return
        val tm = getSystemService(TelecomManager::class.java)
        val labels = handles.mapIndexed { i, h ->
            val l = try { tm.getPhoneAccount(h)?.label?.toString() } catch (e: SecurityException) { null }
            if (l.isNullOrBlank()) "SIM ${i + 1}" else "SIM ${i + 1} · $l"
        }
        simDialog = AlertDialog.Builder(this)
            .setTitle("Call with")
            .setItems(labels.toTypedArray()) { _, i -> call.phoneAccountSelected(handles[i], false) }
            .setOnCancelListener { call.disconnect() }
            .show()
    }

    private fun acquireProximity() {
        val p = proximity ?: return
        if (!p.isHeld) try { p.acquire(4 * 60 * 60 * 1000L) } catch (_: Exception) {}
    }

    private fun releaseProximity() {
        val p = proximity ?: return
        if (p.isHeld) try { p.release() } catch (_: Exception) {}
    }

    override fun onBackPressed() {
        // Keep the call going; just leave the screen. The notification brings it back.
        moveTaskToBack(true)
    }
}
