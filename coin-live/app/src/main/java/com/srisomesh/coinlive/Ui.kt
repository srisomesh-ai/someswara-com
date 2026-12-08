package com.srisomesh.coinlive

import android.content.Context
import android.graphics.Color
import android.util.TypedValue
import android.widget.Button
import android.widget.TextView

object Ui {
    fun dp(c: Context, v: Int): Int =
        TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, v.toFloat(), c.resources.displayMetrics).toInt()

    fun text(c: Context, s: String, size: Float = 15f, color: String = "#DDFFFFFF"): TextView =
        TextView(c).apply {
            text = s
            textSize = size
            setTextColor(Color.parseColor(color))
            setPadding(0, dp(c, 6), 0, dp(c, 6))
        }

    fun button(c: Context, s: String, onClick: () -> Unit): Button =
        Button(c).apply {
            text = s
            isAllCaps = false
            setOnClickListener { onClick() }
        }
}
