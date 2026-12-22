package com.srisomesh.namedial

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.ContentValues
import android.content.Context
import android.content.Intent
import android.provider.CallLog
import android.telecom.TelecomManager

/**
 * As the default phone app, Name Dial shows the missed-call notification itself
 * (instead of the system's), so it can carry the caller's network name.
 */
class MissedReceiver : BroadcastReceiver() {
    override fun onReceive(context: Context, intent: Intent) {
        if (intent.action != TelecomManager.ACTION_SHOW_MISSED_CALLS_NOTIFICATION) return
        val count = intent.getIntExtra(TelecomManager.EXTRA_NOTIFICATION_COUNT, 0)
        val number = intent.getStringExtra(TelecomManager.EXTRA_NOTIFICATION_PHONE_NUMBER)
        show(context, count, number)
    }

    companion object {
        private const val ID = 8
        private const val CH = "missed"

        fun show(c: Context, count: Int, number: String?) {
            val nm = c.getSystemService(NotificationManager::class.java) ?: return
            if (count <= 0) { nm.cancel(ID); return }
            if (nm.getNotificationChannel(CH) == null)
                nm.createNotificationChannel(NotificationChannel(CH, "Missed calls", NotificationManager.IMPORTANCE_DEFAULT))
            val name = Phone.contactName(c, number) ?: NameStore.get(c).get(number)
            val who = when {
                name != null && !number.isNullOrBlank() -> "$name ($number)"
                name != null -> name
                !number.isNullOrBlank() -> number
                else -> "Unknown number"
            }
            val open = PendingIntent.getActivity(c, 3, Intent(c, MainActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK), PendingIntent.FLAG_IMMUTABLE)
            val b = Notification.Builder(c, CH)
                .setSmallIcon(R.drawable.ic_stat)
                .setContentTitle(if (count == 1) "Missed call" else "$count missed calls")
                .setContentText(if (count == 1) who else "Latest: $who")
                .setCategory(Notification.CATEGORY_MISSED_CALL)
                .setAutoCancel(true)
                .setContentIntent(open)
            if (!number.isNullOrBlank() && count == 1) {
                val back = PendingIntent.getActivity(c, 4, Intent(Intent.ACTION_CALL, android.net.Uri.fromParts("tel", number, null)).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK), PendingIntent.FLAG_IMMUTABLE)
                b.addAction(Notification.Action.Builder(null, "Call back", back).build())
            }
            try { nm.notify(ID, b.build()) } catch (_: SecurityException) {}
        }

        /** Opening the app counts as seeing missed calls: clear the notification and mark them read. */
        fun clear(c: Context) {
            c.getSystemService(NotificationManager::class.java)?.cancel(ID)
            if (!Perms.has(c, android.Manifest.permission.WRITE_CALL_LOG)) return
            try {
                c.contentResolver.update(CallLog.Calls.CONTENT_URI, ContentValues().apply {
                    put(CallLog.Calls.NEW, 0); put(CallLog.Calls.IS_READ, 1)
                }, "${CallLog.Calls.TYPE} = ? AND ${CallLog.Calls.NEW} = 1", arrayOf(CallLog.Calls.MISSED_TYPE.toString()))
            } catch (_: Exception) {}
        }
    }
}
