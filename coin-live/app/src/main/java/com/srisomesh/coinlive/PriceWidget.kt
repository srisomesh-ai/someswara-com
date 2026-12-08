package com.srisomesh.coinlive

import android.app.PendingIntent
import android.appwidget.AppWidgetManager
import android.appwidget.AppWidgetProvider
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Path
import android.text.SpannableString
import android.text.style.ForegroundColorSpan
import android.widget.RemoteViews
import java.text.SimpleDateFormat
import java.util.Date
import java.util.Locale

class PriceWidget : AppWidgetProvider() {

    override fun onUpdate(context: Context, mgr: AppWidgetManager, ids: IntArray) {
        for (id in ids) {
            val sym = Store.symbol(context, id) ?: continue
            render(context, mgr, id, sym, Store.lastTicker(context, sym), emptyList(), null)
        }
        PriceService.start(context)
    }

    override fun onDeleted(context: Context, ids: IntArray) {
        for (id in ids) Store.remove(context, id)
    }

    override fun onDisabled(context: Context) {
        context.stopService(Intent(context, PriceService::class.java))
    }

    companion object {
        private val UP = Color.parseColor("#5DCAA5")
        private val DOWN = Color.parseColor("#FF6B6B")

        fun allIds(c: Context): IntArray =
            AppWidgetManager.getInstance(c).getAppWidgetIds(ComponentName(c, PriceWidget::class.java))

        fun render(
            c: Context,
            mgr: AppWidgetManager,
            id: Int,
            sym: String,
            t: Ticker?,
            spark: List<Double>,
            updatedAt: Long?,
        ) {
            val v = RemoteViews(c.packageName, R.layout.widget_price)
            v.setTextViewText(R.id.badge, sym.take(1))
            val title = SpannableString("${Format.pair(sym)} · Delta")
            val dim = title.length - " · Delta".length
            title.setSpan(ForegroundColorSpan(Color.parseColor("#B3FFFFFF")), dim, title.length, 0)
            v.setTextViewText(R.id.title, title)
            if (t == null || t.price.isNaN()) {
                v.setTextViewText(R.id.price, "—")
                v.setTextViewText(R.id.change, "Waiting for price…")
                v.setTextColor(R.id.change, Color.parseColor("#CCFFFFFF"))
            } else {
                val ch = t.changePct
                val up = ch.isNaN() || ch >= 0
                v.setTextViewText(R.id.price, Format.price(t.price))
                v.setTextViewText(R.id.change, "${if (up) "▲" else "▼"} ${Format.pct(ch)} · 24h")
                v.setTextColor(R.id.change, if (up) UP else DOWN)
                v.setTextViewText(R.id.hl, "H ${Format.price(t.high)}    L ${Format.price(t.low)}")
                if (spark.size >= 2) v.setImageViewBitmap(R.id.spark, sparkline(spark, if (up) UP else DOWN))
            }
            v.setTextViewText(
                R.id.time,
                if (updatedAt == null) "tap to refresh"
                else SimpleDateFormat("HH:mm:ss", Locale.US).format(Date(updatedAt)),
            )

            // Tap the widget: (re)start live updates right away.
            val tap = PendingIntent.getForegroundService(
                c, 0, Intent(c, PriceService::class.java),
                PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE,
            )
            v.setOnClickPendingIntent(R.id.root, tap)
            mgr.updateAppWidget(id, v)
        }

        private fun sparkline(pts: List<Double>, color: Int): Bitmap {
            val w = 330
            val h = 138
            val pad = 8f
            val bmp = Bitmap.createBitmap(w, h, Bitmap.Config.ARGB_8888)
            val cv = Canvas(bmp)
            val min = pts.minOrNull() ?: 0.0
            val max = pts.maxOrNull() ?: 1.0
            val range = if (max - min == 0.0) 1.0 else max - min
            val path = Path()
            pts.forEachIndexed { i, p ->
                val x = pad + (w - 2 * pad) * i / (pts.size - 1)
                val y = pad + ((max - p) / range * (h - 2 * pad)).toFloat()
                if (i == 0) path.moveTo(x, y) else path.lineTo(x, y)
            }
            // 3D: same line drawn first as a dark shadow, shifted down-right
            val shadowPath = Path(path).apply { offset(3f, 7f) }
            cv.drawPath(shadowPath, Paint(Paint.ANTI_ALIAS_FLAG).apply {
                style = Paint.Style.STROKE
                strokeWidth = 5f
                strokeJoin = Paint.Join.ROUND
                strokeCap = Paint.Cap.ROUND
                this.color = Color.parseColor("#59000000")
            })
            val paint = Paint(Paint.ANTI_ALIAS_FLAG).apply {
                style = Paint.Style.STROKE
                strokeWidth = 5f
                strokeJoin = Paint.Join.ROUND
                strokeCap = Paint.Cap.ROUND
                this.color = color
            }
            cv.drawPath(path, paint)
            // live dot at the end
            val lastY = pad + ((max - pts.last()) / range * (h - 2 * pad)).toFloat()
            cv.drawCircle(w - pad, lastY, 7f, Paint(Paint.ANTI_ALIAS_FLAG).apply { this.color = color })
            return bmp
        }
    }
}
