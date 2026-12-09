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
import android.graphics.Color
import android.os.Build
import android.os.IBinder
import android.os.PowerManager
import android.widget.RemoteViews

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
        var lockSym: String? = null
        var lockT: Ticker? = null
        var lockSpark: List<Double> = emptyList()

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
                lockSym = sym
                lockT = shown
                lockSpark = spark
            }
        }
        goForeground(note ?: "Live prices on", lockSym, lockT, lockSpark)
        return true
    }

    private fun goForeground(
        text: String,
        sym: String? = null,
        t: Ticker? = null,
        spark: List<Double> = emptyList(),
    ) {
        val nm = getSystemService(Context.NOTIFICATION_SERVICE) as NotificationManager
        // Old hidden (MIN) channel replaced by one that shows on the lock screen
        if (nm.getNotificationChannel(OLD_CH) != null) nm.deleteNotificationChannel(OLD_CH)
        if (nm.getNotificationChannel(CH) == null) {
            nm.createNotificationChannel(
                NotificationChannel(CH, "Live price on lock screen", NotificationManager.IMPORTANCE_LOW).apply {
                    setShowBadge(false)
                    lockscreenVisibility = Notification.VISIBILITY_PUBLIC
                }
            )
        }
        val open = PendingIntent.getActivity(
            this, 0, Intent(this, MainActivity::class.java), PendingIntent.FLAG_IMMUTABLE,
        )
        val b = Notification.Builder(this, CH)
            .setSmallIcon(R.drawable.ic_stat)
            .setContentTitle("Coin Live")
            .setContentText(text)
            .setContentIntent(open)
            .setOngoing(true)
            .setOnlyAlertOnce(true)
            .setShowWhen(false)
            .setVisibility(Notification.VISIBILITY_PUBLIC)
            .setCategory(Notification.CATEGORY_STATUS)
        if (sym != null && t != null && !t.price.isNaN()) {
            val ch = t.changePct
            val up = ch.isNaN() || ch >= 0
            val color = if (up) LOCK_UP else LOCK_DOWN
            val v = RemoteViews(packageName, R.layout.notif_price)
            v.setTextViewText(R.id.n_pair, Format.pair(sym))
            v.setTextViewText(R.id.n_price, Format.price(t.price))
            v.setTextViewText(R.id.n_change, "${if (up) "▲" else "▼"} ${Format.pct(ch)} · 24h")
            v.setTextColor(R.id.n_change, color)
            if (spark.size >= 2) v.setImageViewBitmap(R.id.n_spark, PriceWidget.sparkline(spark, color))
            b.setStyle(Notification.DecoratedCustomViewStyle())
                .setCustomContentView(v)
                .setCustomBigContentView(v)
        }
        val n = b.build()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) {
            startForeground(1, n, ServiceInfo.FOREGROUND_SERVICE_TYPE_DATA_SYNC)
        } else {
            startForeground(1, n)
        }
    }

    companion object {
        private const val OLD_CH = "live"
        private const val CH = "lockprice"
        // mid-tone green/red: readable on both light and dark notification cards
        private val LOCK_UP = Color.parseColor("#1D9E75")
        private val LOCK_DOWN = Color.parseColor("#E24B4A")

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
