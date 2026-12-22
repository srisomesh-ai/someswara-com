package com.srisomesh.namedial

import android.content.Context
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.telecom.Call
import android.telecom.CallAudioState
import android.telecom.TelecomManager

/** Live calls, shared between the call service, the call screen and the notification. */
object CallState {
    var service: CallService? = null
    val calls = mutableListOf<Call>()
    var audio: CallAudioState? = null
    private val listeners = LinkedHashSet<() -> Unit>()
    private val main = Handler(Looper.getMainLooper())
    private val contactCache = HashMap<String, String?>()

    fun addListener(l: () -> Unit) { listeners.add(l) }
    fun removeListener(l: () -> Unit) { listeners.remove(l) }
    fun changed() = main.post { listeners.toList().forEach { it() } }

    @Suppress("DEPRECATION")
    fun state(call: Call): Int = if (Build.VERSION.SDK_INT >= 31) call.details.state else call.state

    fun stateName(s: Int) = when (s) {
        Call.STATE_RINGING -> "ringing"
        Call.STATE_DIALING -> "dialing"
        Call.STATE_CONNECTING -> "connecting"
        Call.STATE_ACTIVE -> "active"
        Call.STATE_HOLDING -> "on hold"
        Call.STATE_DISCONNECTED -> "ended"
        Call.STATE_DISCONNECTING -> "ending"
        Call.STATE_SELECT_PHONE_ACCOUNT -> "choose SIM"
        Call.STATE_NEW -> "new"
        else -> "state $s"
    }

    /** The call the screen should be about: ringing first, then the live one, then one on hold. */
    fun primary(): Call? {
        val live = calls.filter { state(it) != Call.STATE_DISCONNECTED }
        return live.firstOrNull { state(it) == Call.STATE_RINGING }
            ?: live.firstOrNull { state(it) in setOf(Call.STATE_SELECT_PHONE_ACCOUNT, Call.STATE_DIALING, Call.STATE_CONNECTING, Call.STATE_ACTIVE, Call.STATE_PULLING_CALL) }
            ?: live.firstOrNull { state(it) == Call.STATE_HOLDING }
            ?: live.firstOrNull()
    }

    /** Another call besides [primary], e.g. one on hold. */
    fun other(primary: Call?): Call? =
        calls.firstOrNull { it != primary && state(it) != Call.STATE_DISCONNECTED }

    fun number(call: Call): String = call.details?.handle?.schemeSpecificPart.orEmpty()

    /** The name the network sent with this call (CNAP), if any. */
    fun networkName(call: Call): String? {
        val d = call.details ?: return null
        if (d.callerDisplayNamePresentation == TelecomManager.PRESENTATION_RESTRICTED) return null
        Phone.usableName(d.callerDisplayName, number(call))?.let { return it }
        // Some phones put the name in an extra instead; accept a key that clearly holds a name.
        listOf(d.extras, d.intentExtras).forEach { b ->
            if (b != null) for (k in b.keySet()) {
                val lk = k.lowercase()
                if ((lk.contains("cnap") || lk.contains("caller_name") || lk.contains("callername") || lk.contains("display_name")) && !lk.contains("presentation")) {
                    @Suppress("DEPRECATION") val v = try { b.get(k) } catch (e: Exception) { null }
                    if (v is CharSequence) Phone.usableName(v.toString(), number(call))?.let { return it }
                }
            }
        }
        return null
    }

    enum class Source { CONTACT, NETWORK, SAVED, NONE }
    data class Who(val name: String?, val source: Source, val number: String)

    /** Best name to show for a call: saved contact, then the network's name, then one remembered from earlier. */
    fun who(context: Context, call: Call): Who {
        val num = number(call)
        val contact = if (Build.VERSION.SDK_INT >= 30 && !call.details?.contactDisplayName.isNullOrBlank()) call.details.contactDisplayName
        else contactCache.getOrPut(num) { Phone.contactName(context, num) }
        if (!contact.isNullOrBlank()) return Who(contact, Source.CONTACT, num)
        networkName(call)?.let { return Who(it, Source.NETWORK, num) }
        NameStore.get(context).get(num)?.let { return Who(it, Source.SAVED, num) }
        return Who(null, Source.NONE, num)
    }

    fun clearCache() = contactCache.clear()
}
