package com.srisomesh.namedial

import android.content.Context
import android.graphics.Color
import android.graphics.drawable.GradientDrawable
import android.text.format.DateUtils
import android.util.TypedValue
import android.view.Gravity
import android.view.View
import android.widget.LinearLayout
import android.widget.TextView
import android.widget.Toast
import java.text.SimpleDateFormat
import java.util.Calendar
import java.util.Date
import java.util.Locale

/** Small helpers for building the screens in code. */
object Ui {
    const val BG = 0xFF101418.toInt()
    const val CARD = 0xFF1B2128.toInt()
    const val TEXT = 0xFFF2F4F5.toInt()
    const val MUTED = 0xFF8C98A4.toInt()
    const val GREEN = 0xFF2ECC71.toInt()
    const val RED = 0xFFE74C3C.toInt()
    const val BLUE = 0xFF4EA8FF.toInt()
    const val AMBER = 0xFFF5B041.toInt()

    fun dp(c: Context, v: Number): Int =
        TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, v.toFloat(), c.resources.displayMetrics).toInt()

    fun text(c: Context, s: CharSequence = "", sp: Float = 16f, color: Int = TEXT, bold: Boolean = false) =
        TextView(c).apply {
            text = s
            textSize = sp
            setTextColor(color)
            if (bold) setTypeface(typeface, android.graphics.Typeface.BOLD)
        }

    fun round(color: Int, radius: Float, stroke: Int = 0, strokeColor: Int = Color.TRANSPARENT) =
        GradientDrawable().apply {
            setColor(color)
            cornerRadius = radius
            if (stroke > 0) setStroke(stroke, strokeColor)
        }

    fun oval(color: Int) = GradientDrawable().apply { shape = GradientDrawable.OVAL; setColor(color) }

    /** A round button with a symbol and a caption under it. */
    fun circleButton(c: Context, symbol: String, caption: String, color: Int, size: Int = 64, onClick: (View) -> Unit): LinearLayout {
        val col = LinearLayout(c).apply { orientation = LinearLayout.VERTICAL; gravity = Gravity.CENTER_HORIZONTAL }
        val btn = text(c, symbol, 24f, Color.WHITE).apply {
            gravity = Gravity.CENTER
            background = oval(color)
            setOnClickListener(onClick)
        }
        col.addView(btn, LinearLayout.LayoutParams(dp(c, size), dp(c, size)))
        if (caption.isNotEmpty()) col.addView(text(c, caption, 12f, MUTED).apply { gravity = Gravity.CENTER; setPadding(0, dp(c, 6), 0, 0) })
        col.tag = btn
        return col
    }

    fun row(c: Context) = LinearLayout(c).apply { orientation = LinearLayout.HORIZONTAL; gravity = Gravity.CENTER_VERTICAL }
    fun col(c: Context) = LinearLayout(c).apply { orientation = LinearLayout.VERTICAL }

    fun lp(w: Int, h: Int, weight: Float = 0f) = LinearLayout.LayoutParams(w, h, weight)
    const val MATCH = LinearLayout.LayoutParams.MATCH_PARENT
    const val WRAP = LinearLayout.LayoutParams.WRAP_CONTENT

    fun toast(c: Context, s: String) = Toast.makeText(c, s, Toast.LENGTH_SHORT).show()

    /** "10:32 am" today, "Yesterday", weekday this week, else "22 Dec". */
    fun when_(c: Context, millis: Long): String {
        val now = Calendar.getInstance()
        val t = Calendar.getInstance().apply { timeInMillis = millis }
        val time = SimpleDateFormat("h:mm a", Locale.getDefault()).format(Date(millis))
        val sameYear = now.get(Calendar.YEAR) == t.get(Calendar.YEAR)
        val days = now.get(Calendar.DAY_OF_YEAR) - t.get(Calendar.DAY_OF_YEAR)
        return when {
            sameYear && days == 0 -> time
            sameYear && days == 1 -> "Yesterday $time"
            sameYear && days in 2..6 -> SimpleDateFormat("EEE", Locale.getDefault()).format(Date(millis)) + " $time"
            sameYear -> SimpleDateFormat("d MMM", Locale.getDefault()).format(Date(millis))
            else -> SimpleDateFormat("d MMM yyyy", Locale.getDefault()).format(Date(millis))
        }
    }

    fun duration(sec: Long): String = when {
        sec <= 0 -> ""
        sec < 60 -> "${sec}s"
        sec < 3600 -> "${sec / 60}m ${sec % 60}s"
        else -> DateUtils.formatElapsedTime(sec)
    }

    private val palette = intArrayOf(0xFF1ABC9C.toInt(), 0xFF3498DB.toInt(), 0xFF9B59B6.toInt(), 0xFFE67E22.toInt(), 0xFFE84393.toInt(), 0xFF16A085.toInt(), 0xFF2980B9.toInt(), 0xFFD35400.toInt())
    fun avatarColor(seed: String) = palette[(seed.hashCode() and 0x7fffffff) % palette.size]
    fun initial(name: String?): String = name?.trim()?.firstOrNull { it.isLetter() }?.uppercase() ?: "#"
}
