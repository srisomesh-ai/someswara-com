package com.srisomesh.coinlive

import android.content.Context

object Store {
    private fun p(c: Context) = c.getSharedPreferences("coinlive", Context.MODE_PRIVATE)

    fun symbol(c: Context, id: Int): String? = p(c).getString("sym_$id", null)
    fun setSymbol(c: Context, id: Int, sym: String) = p(c).edit().putString("sym_$id", sym).apply()
    fun remove(c: Context, id: Int) = p(c).edit().remove("sym_$id").apply()

    fun lastTicker(c: Context, sym: String): Ticker? = Ticker.fromJson(p(c).getString("t_$sym", null))
    fun saveTicker(c: Context, t: Ticker) = p(c).edit().putString("t_${t.symbol}", t.toJson()).apply()

    /** Refresh interval in seconds: 5 or 10. */
    fun interval(c: Context): Int = p(c).getInt("interval", 5)
    fun setInterval(c: Context, s: Int) = p(c).edit().putInt("interval", s).apply()
}
