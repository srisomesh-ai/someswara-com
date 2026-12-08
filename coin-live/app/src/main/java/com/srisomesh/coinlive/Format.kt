package com.srisomesh.coinlive

import java.util.Locale

object Format {
    fun price(p: Double): String {
        if (p.isNaN()) return "—"
        val s = when {
            p >= 10000 -> String.format(Locale.US, "%,.0f", p)
            p >= 1 -> String.format(Locale.US, "%,.2f", p)
            p >= 0.01 -> String.format(Locale.US, "%.4f", p)
            else -> String.format(Locale.US, "%.6f", p)
        }
        return "$$s"
    }

    fun pct(v: Double): String =
        if (v.isNaN()) "—" else String.format(Locale.US, "%s%.2f%%", if (v >= 0) "+" else "−", Math.abs(v))

    /** BTCUSD -> BTC / USD */
    fun pair(sym: String): String =
        if (sym.endsWith("USD") && sym.length > 3) sym.dropLast(3) + " / USD" else sym
}
