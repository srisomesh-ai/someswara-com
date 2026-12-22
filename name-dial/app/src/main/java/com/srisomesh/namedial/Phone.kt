package com.srisomesh.namedial

import android.annotation.SuppressLint
import android.content.Context
import android.net.Uri
import android.provider.ContactsContract
import android.telecom.PhoneAccountHandle
import android.telecom.TelecomManager

/** Number helpers and name lookups shared by the log, the keypad and the call screen. */
object Phone {

    /** Key used to match the same number written in different ways: last 10 digits (Indian mobile). */
    fun key(number: String?): String {
        val d = number.orEmpty().filter { it.isDigit() }
        return if (d.length > 10) d.takeLast(10) else d
    }

    /** A name the network sent is worth keeping only if it has letters and is not a placeholder. */
    fun usableName(name: String?, number: String?): String? {
        val n = name?.trim()?.replace(Regex("\\s+"), " ") ?: return null
        if (n.length < 2 || n.none { it.isLetter() }) return null
        val lower = n.lowercase()
        val placeholders = listOf("unknown", "private", "restricted", "anonymous", "unavailable", "withheld", "no caller id")
        if (placeholders.any { lower == it || lower == "$it number" }) return null
        if (key(n).isNotEmpty() && key(n) == key(number)) return null
        return n
    }

    /** Saved-contact name for a number, or null. */
    fun contactName(context: Context, number: String?): String? {
        if (number.isNullOrBlank() || !Perms.has(context, android.Manifest.permission.READ_CONTACTS)) return null
        return try {
            val uri = Uri.withAppendedPath(ContactsContract.PhoneLookup.CONTENT_FILTER_URI, Uri.encode(number))
            context.contentResolver.query(uri, arrayOf(ContactsContract.PhoneLookup.DISPLAY_NAME), null, null, null)
                ?.use { c -> if (c.moveToFirst()) c.getString(0) else null }
        } catch (e: Exception) {
            null
        }
    }

    /** All saved contacts as number key → name, for the call log. */
    fun contactMap(context: Context): Map<String, String> {
        val map = HashMap<String, String>()
        if (!Perms.has(context, android.Manifest.permission.READ_CONTACTS)) return map
        try {
            context.contentResolver.query(
                ContactsContract.CommonDataKinds.Phone.CONTENT_URI,
                arrayOf(ContactsContract.CommonDataKinds.Phone.NUMBER, ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME),
                null, null, null
            )?.use { c ->
                while (c.moveToNext()) {
                    val k = key(c.getString(0))
                    val n = c.getString(1)
                    if (k.isNotEmpty() && !n.isNullOrBlank()) map.putIfAbsent(k, n)
                }
            }
        } catch (_: Exception) {
        }
        return map
    }

    data class Sim(val handle: PhoneAccountHandle, val label: String)

    /** The phone's SIMs that can make calls, labelled "SIM 1 · Jio" etc. */
    @SuppressLint("MissingPermission")
    fun sims(context: Context): List<Sim> {
        if (!Perms.has(context, android.Manifest.permission.READ_PHONE_STATE)) return emptyList()
        return try {
            val tm = context.getSystemService(TelecomManager::class.java)
            tm.callCapablePhoneAccounts.mapIndexed { i, h ->
                val label = tm.getPhoneAccount(h)?.label?.toString().orEmpty()
                Sim(h, if (label.isBlank()) "SIM ${i + 1}" else "SIM ${i + 1} · $label")
            }
        } catch (e: Exception) {
            emptyList()
        }
    }

    /** SIM label for a call-log PHONE_ACCOUNT_ID, shown only when the phone has more than one SIM. */
    fun simLabels(context: Context): Map<String, String> {
        val s = sims(context)
        if (s.size < 2) return emptyMap()
        return s.mapIndexed { i, sim -> sim.handle.id to "SIM ${i + 1}" }.toMap()
    }

    /** Places a call. With two SIMs and no default SIM set, asks which one first. */
    @SuppressLint("MissingPermission")
    fun call(context: Context, number: String, pickSim: ((List<Sim>, (Sim) -> Unit) -> Unit)? = null) {
        val clean = number.trim()
        if (clean.isEmpty()) return
        if (!Perms.has(context, android.Manifest.permission.CALL_PHONE)) {
            Ui.toast(context, "Allow the Phone permission first")
            return
        }
        val tm = context.getSystemService(TelecomManager::class.java)
        val uri = Uri.fromParts("tel", clean, null)
        val place = { sim: Sim? ->
            val extras = android.os.Bundle()
            if (sim != null) extras.putParcelable(TelecomManager.EXTRA_PHONE_ACCOUNT_HANDLE, sim.handle)
            try {
                tm.placeCall(uri, extras)
            } catch (e: Exception) {
                Ui.toast(context, "Could not call: ${e.message}")
            }
        }
        val sims = sims(context)
        val default = try { tm.getDefaultOutgoingPhoneAccount("tel") } catch (e: Exception) { null }
        if (default == null && sims.size > 1 && pickSim != null) pickSim(sims) { place(it) } else place(null)
    }
}
