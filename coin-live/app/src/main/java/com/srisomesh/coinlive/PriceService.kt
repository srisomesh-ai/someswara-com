package com.srisomesh.coinlive

import android.app.Notification
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.app.Service
import android.appwidget.AppWidgetManager
import android.content.Context
import android.content.Intent
import android.content.pm.ServiceInfo
import android.os.Build
import android.os.IBinder
import android.os.PowerManager

/**
 * Keeps widgets live: fetches Delta prices every 5–10 s while the screen is on.
 * Runs as a foreground service (Android only allows widgets to self-update every 30 min).
 */
class PriceService : Service() {

    @Volatile private var running = false
    private var worker: Thread? = null

    // 24h hourly closes per symbol, refreshed every 5 minutes
    private val candles = HashMap<String, List<Double>>()
    private val candlesAt = HashMap<String, Long>()

    override fun onBind(intent: Intent?): IBinder? = null

    override fun onStartCommand(intent: Intent?, flags: Int, startId: Int): Int {
        goForeground("Starting live prices…")
        if (PriceWidget.allIds(this).isEmpty()) {
            stopSelf()
            return START_NOT_STICKY
        }
        if (!running) {
            running = true
            worker = Thread({ loop() }, "coinlive").also { it.start() }
        } else {
            worker?.interrupt() // wake up and refresh now
        }
        return START_STICKY
    }

    override fun onDestroy() {
        running = false
        worker?.interrupt()
        super.onDestroy()
    }

    private fun loop() {
        val pm = getSystemService(Context.POWER_SERVICE) as PowerManager
        while (running) {
            try {
                if (pm.isInteractive) {
                    if (!tick()) { running = false; stopSelf(); return }
                }
            } catch (e: Exception) {
                // network hiccup — try again next round
            }
            try {
                Thread.sleep(Store.interval(this) * 1000L)
            } catch (e: InterruptedException) {
                // woken early by a tap
            }
        }
    }

    /** @return false when there are no widgets left. */
    private fun tick(): Boolean {
        val mgr = AppWidgetManager.getInstance(this)
        val ids = PriceWidget.allIds(this)
        if (ids.isEmpty()) return false
        val bySym = ids.groupBy { Store.symbol(this, it) }.filterKeys { it != null }
        val now = System.currentTimeMillis()
        var note: String? = null

        for ((symN, symIds) in bySym) {
            val sym = symN!!
            val t = Delta.ticker(sym)
            if (t != null) Store.saveTicker(this, t)
            val shown = t ?: Store.lastTicker(this, sym)

            if (now - (candlesAt[sym] ?: 0L) > 5 * 60_000L) {
                val c = Delta.closes24h(sym)
                if (c.isNotEmpty()) { candles[sym] = c; candlesAt[sym] = now }
            }
            val spark = ArrayList<Double>(candles[sym] ?: emptyList())
            if (shown != null && !shown.price.isNaN()) spark.add(shown.price)

            for (id in symIds) {
                PriceWidget.render(this, mgr, id, sym, shown, spark, if (t != null) now else null)
            }
            if (note == null && shown != null) {
                note = "${Format.pair(sym)}  ${Format.price(shown.price)}  ${Format.pct(shown.changePct)}"
            }
        }
        goForeground(note ?: "Live prices on")
        return true
    }

    private fun goForeground(text: String) {
        val nm = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        if (nm.getNotificationChannel(CH) == null) {
            nm.createNotificationChannel(
                NotificationChannel(CH, "Live prices", NotificationManager.IMPORTANCE_MIN).apply {
                    setShowBadge(false)
                }
            )
        }
        val open = PendingIntent.getActivity(
            this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE,
        )
        val n = Notification.Builder(this, CH)
            .setSmallIcon(R.drawable.ic_stat)
            .setContentTitle("Coin Live")
            .setContentText(text)
            .setContentIntent(open)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .build()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(1, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC)
        } else {
            startForeground(1, n)
        }
    }

    companion object {
        private const val CH = "live"

        fun start(c: Context) {
            if (PriceWidget.allIds(c).isEmpty()) return
            try {
                c.startForegroundService(Intent(c, PriceService::class.java))
            } catch (e: Exception) {
                // Android may refuse a background start; tapping the widget starts it.
            }
        }
    }
}
