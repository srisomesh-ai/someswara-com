package com.srisomesh.namedial

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Person
import android.content.Context
import android.content.Intent
import android.os.Build
import android.telecom.Call

/** The incoming-call pop-up (with Answer / Decline) and the ongoing-call notification. */
object Notifier {
    private const val ID = 7
    private const val CH_IN = "incoming"
    private const val CH_ON = "ongoing"

    private fun channels(nm: NotificationManager) {
        if (nm.getNotificationChannel(CH_IN) == null) {
            nm.createNotificationChannel(NotificationChannel(CH_IN, "Incoming calls", NotificationManager.IMPORTANCE_HIGH).apply {
                setSound(null, null) // the phone itself plays the ringtone
                enableVibration(false)
                lockscreenVisibility = Notification.VISIBILITY_PUBLIC
            })
        }
        if (nm.getNotificationChannel(CH_ON) == null) {
            nm.createNotificationChannel(NotificationChannel(CH_ON, "Ongoing calls", NotificationManager.IMPORTANCE_LOW).apply {
                setSound(null, null)
            })
        }
    }

    private fun screen(c: Context, answer: Boolean): PendingIntent =
        PendingIntent.getActivity(
            c, if (answer) 2 else 1,
            Intent(c, InCallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK).putExtra(InCallActivity.EXTRA_ANSWER, answer),
            PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE
        )

    private fun action(c: Context, a: String): PendingIntent =
        PendingIntent.getBroadcast(c, a.hashCode(), Intent(c, ActionReceiver::class.java).setAction(a), PendingIntent.FLAG_IMMUTABLE)

    fun update(c: Context) {
        val nm = c.getSystemService(NotificationManager::class.java) ?: return
        val call = CallState.primary()
        if (call == null) {
            nm.cancel(ID)
            return
        }
        channels(nm)
        val who = CallState.who(c, call)
        val title = who.name ?: who.number.ifEmpty { "Unknown number" }
        val sub = when {
            who.name != null && who.source == CallState.Source.NETWORK -> "${who.number} · network name"
            who.name != null -> who.number
            else -> ""
        }
        val ringing = CallState.state(call) == Call.STATE_RINGING
        val n = try {
            if (ringing) incoming(c, title, sub) else ongoing(c, call, title, sub)
        } catch (e: Exception) {
            null
        } ?: return
        try {
            nm.notify(ID, n)
        } catch (_: SecurityException) {
        }
    }

    private fun incoming(c: Context, title: String, sub: String): Notification {
        val b = Notification.Builder(c, CH_IN)
            .setSmallIcon(R.drawable.ic_stat)
            .setContentTitle(title)
            .setContentText(if (sub.isEmpty()) "Incoming call" else "Incoming call · $sub")
            .setCategory(Notification.CATEGORY_CALL)
            .setOngoing(true)
            .setVisibility(Notification.VISIBILITY_PUBLIC)
            .setContentIntent(screen(c, false))
            .setFullScreenIntent(screen(c, false), true)
        if (Build.VERSION.SDK_INT >= 31) {
            val person = Person.Builder().setName(title).setImportant(true).build()
            b.setStyle(Notification.CallStyle.forIncomingCall(person, action(c, ActionReceiver.DECLINE), screen(c, true)))
        } else {
            b.addAction(Notification.Action.Builder(null, "Decline", action(c, ActionReceiver.DECLINE)).build())
            b.addAction(Notification.Action.Builder(null, "Answer", screen(c, true)).build())
        }
        return b.build()
    }

    private fun ongoing(c: Context, call: Call, title: String, sub: String): Notification {
        val s = CallState.state(call)
        val connect = call.details?.connectTimeMillis ?: 0L
        val b = Notification.Builder(c, CH_ON)
            .setSmallIcon(R.drawable.ic_stat)
            .setContentTitle(title)
            .setContentText(when (s) {
                Call.STATE_ACTIVE -> if (sub.isEmpty()) "On call" else "On call · $sub"
                Call.STATE_HOLDING -> "On hold"
                else -> "Calling…"
            })
            .setCategory(Notification.CATEGORY_CALL)
            .setOngoing(true)
            .setContentIntent(screen(c, false))
            .addAction(Notification.Action.Builder(null, "Hang up", action(c, ActionReceiver.HANGUP)).build())
        if (s == Call.STATE_ACTIVE && connect > 0) b.setWhen(connect).setUsesChronometer(true).setShowWhen(true)
        return b.build()
    }
}
