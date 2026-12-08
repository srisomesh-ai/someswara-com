package com.srisomesh.coinlive

import org.json.JSONArray
import org.json.JSONObject
import java.net.HttpURLConnection
import java.net.URL

data class Ticker(
    val symbol: String,
    val description: String,
    val price: Double,
    val open: Double,
    val high: Double,
    val low: Double,
    val turnoverUsd: Double,
) {
    val changePct: Double
        get() = if (open > 0 && !open.isNaN() && !price.isNaN()) (price - open) / open * 100.0 else Double.NaN

    fun toJson(): String = JSONObject()
        .put("symbol", symbol).put("description", description)
        .put("price", price).put("open", open).put("high", high)
        .put("low", low).put("turnover", turnoverUsd).toString()

    companion object {
        fun fromJson(s: String?): Ticker? = try {
            if (s == null) null else {
                val o = JSONObject(s)
                Ticker(
                    o.getString("symbol"), o.optString("description"),
                    o.optDouble("price", Double.NaN), o.optDouble("open", Double.NaN),
                    o.optDouble("high", Double.NaN), o.optDouble("low", Double.NaN),
                    o.optDouble("turnover", 0.0),
                )
            }
        } catch (e: Exception) { null }
    }
}

/** Public Delta Exchange India REST API — no key needed. */
object Delta {
    private const val BASE = "https://api.india.delta.exchange/v2"

    private fun get(url: String): String {
        val c = URL(url).openConnection() as HttpURLConnection
        c.connectTimeout = 4000
        c.readTimeout = 4000
        c.setRequestProperty("Accept", "application/json")
        c.setRequestProperty("User-Agent", "CoinLive/1.0")
        try {
            if (c.responseCode != 200) throw RuntimeException("HTTP ${c.responseCode}")
            return c.inputStream.bufferedReader().use { it.readText() }
        } finally {
            c.disconnect()
        }
    }

    private fun parse(o: JSONObject): Ticker {
        var price = o.optDouble("close", Double.NaN)
        if (price.isNaN() || price <= 0) price = o.optDouble("mark_price", Double.NaN)
        return Ticker(
            symbol = o.optString("symbol"),
            description = o.optString("description"),
            price = price,
            open = o.optDouble("open", Double.NaN),
            high = o.optDouble("high", Double.NaN),
            low = o.optDouble("low", Double.NaN),
            turnoverUsd = o.optDouble("turnover_usd", 0.0).let { if (it.isNaN()) 0.0 else it },
        )
    }

    fun ticker(symbol: String): Ticker? = try {
        val r = JSONObject(get("$BASE/tickers/$symbol")).optJSONObject("result")
        r?.let { parse(it) }
    } catch (e: Exception) { null }

    /** All perpetual coins, most traded first. */
    fun allPerpetuals(): List<Ticker> {
        val arr: JSONArray = JSONObject(get("$BASE/tickers?contract_types=perpetual_futures"))
            .optJSONArray("result") ?: return emptyList()
        val out = ArrayList<Ticker>()
        for (i in 0 until arr.length()) {
            val t = parse(arr.getJSONObject(i))
            if (t.symbol.isNotEmpty() && !t.price.isNaN()) out.add(t)
        }
        return out.sortedByDescending { it.turnoverUsd }
    }

    /** Hourly closes for the last 24h, oldest first. */
    fun closes24h(symbol: String): List<Double> = try {
        val end = System.currentTimeMillis() / 1000
        val start = end - 24 * 3600
        val arr = JSONObject(get("$BASE/history/candles?resolution=1h&symbol=$symbol&start=$start&end=$end"))
            .optJSONArray("result") ?: JSONArray()
        val rows = ArrayList<Pair<Long, Double>>()
        for (i in 0 until arr.length()) {
            val o = arr.getJSONObject(i)
            val c = o.optDouble("close", Double.NaN)
            if (!c.isNaN()) rows.add(o.optLong("time") to c)
        }
        rows.sortedBy { it.first }.map { it.second }
    } catch (e: Exception) { emptyList() }
}
