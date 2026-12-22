package com.srisomesh.namedial

import android.content.Context
import android.os.Build
import android.telecom.Call
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

/**
 * Records what the phone network sent for the last few calls, so we can see
 * exactly where the caller name arrives on this phone (menu → Diagnostics).
 */
object Diag {
    private const val MAX = 10
    private val entries = LinkedHashMap<Int, String>()

    @Synchronized
    fun record(context: Context, call: Call) {
        val d = call.details ?: return
        val sb = StringBuilder()
        sb.append(SimpleDateFormat("d MMM HH:mm:ss", Locale.getDefault()).format(Date())).append('\n')
        sb.append("number: ").append(d.handle?.schemeSpecificPart).append('\n')
        sb.append("state: ").append(CallState.stateName(CallState.state(call))).append('\n')
        sb.append("callerDisplayName: ").append(d.callerDisplayName).append('\n')
        sb.append("namePresentation: ").append(d.callerDisplayNamePresentation).append('\n')
        if (Build.VERSION.SDK_INT >= 30) sb.append("contactDisplayName: ").append(d.contactDisplayName).append('\n')
        listOf("extras" to d.extras, "intentExtras" to d.intentExtras).forEach { (label, b) ->
            if (b != null && !b.isEmpty) {
                for (k in b.keySet()) {
                    @Suppress("DEPRECATION") val v = try { b.get(k) } catch (e: Exception) { "?" }
                    if (v is String || v is CharSequence || v is Number || v is Boolean) sb.append("$label.$k: ").append(v.toString().take(80)).append('\n')
                }
            }
        }
        entries.remove(System.identityHashCode(call))
        entries[System.identityHashCode(call)] = sb.toString()
        while (entries.size > MAX) entries.remove(entries.keys.first())
        context.getSharedPreferences("diag", Context.MODE_PRIVATE).edit()
            .putString("log", entries.values.reversed().joinToString("\n────────\n")).apply()
    }

    fun text(context: Context): String =
        context.getSharedPreferences("diag", Context.MODE_PRIVATE).getString("log", null)
            ?: "No calls recorded yet. Receive a call with Name Dial as the default phone app, then look here."
}
