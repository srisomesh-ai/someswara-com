package com.srisomesh.coinlive

import android.app.Activity
import android.appwidget.AppWidgetManager
import android.content.Intent
import android.graphics.Color
import android.os.Bundle
import android.text.Editable
import android.text.TextWatcher
import android.view.View
import android.view.ViewGroup
import android.widget.ArrayAdapter
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ListView
import android.widget.TextView

/** Opens when the widget is added (or reconfigured): search and pick a Delta coin. */
class ConfigActivity : Activity() {

    private var widgetId = AppWidgetManager.INVALID_APPWIDGET_ID
    private var all: List<Ticker> = emptyList()
    private val shown = ArrayList<Ticker>()
    private lateinit var adapter: ArrayAdapter<Ticker>
    private lateinit var status: TextView
    private lateinit var search: EditText

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setResult(RESULT_CANCELED)
        widgetId = intent?.extras?.getInt(
            AppWidgetManager.EXTRA_APPWIDGET_ID, AppWidgetManager.INVALID_APPWIDGET_ID,
        ) ?: AppWidgetManager.INVALID_APPWIDGET_ID
        if (widgetId == AppWidgetManager.INVALID_APPWIDGET_ID) { finish(); return }

        val pad = Ui.dp(this, 16)
        val root = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(pad, pad, pad, pad)
        }
        root.addView(Ui.text(this, "Pick a coin", 22f, "#FFFFFFFF"))
        search = EditText(this).apply {
            hint = "Search BTC, ETH, SOL…"
            setSingleLine()
        }
        root.addView(search)
        status = Ui.text(this, "Loading Delta Exchange coins…", 13f, "#99FFFFFF")
        root.addView(status)

        adapter = object : ArrayAdapter<Ticker>(this, android.R.layout.simple_list_item_2, android.R.id.text1, shown) {
            override fun getView(position: Int, convertView: View?, parent: ViewGroup): View {
                val v = super.getView(position, convertView, parent)
                val t = shown[position]
                v.findViewById<TextView>(android.R.id.text1).apply {
                    text = "${Format.pair(t.symbol)}   ${Format.price(t.price)}"
                    textSize = 17f
                }
                v.findViewById<TextView>(android.R.id.text2).apply {
                    val ch = t.changePct
                    text = "${t.description}   ${Format.pct(ch)}"
                    setTextColor(Color.parseColor(if (ch.isNaN() || ch >= 0) "#3DDC84" else "#FF6B6B"))
                }
                return v
            }
        }
        val list = ListView(this).apply {
            adapter = this@ConfigActivity.adapter
            setOnItemClickListener { _, _, pos, _ -> pick(shown[pos]) }
        }
        root.addView(list, LinearLayout.LayoutParams(LinearLayout.LayoutParams.MATCH_PARENT, 0, 1f))
        setContentView(root)

        search.addTextChangedListener(object : TextWatcher {
            override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun onTextChanged(s: CharSequence?, a: Int, b: Int, c: Int) {}
            override fun afterTextChanged(s: Editable?) = filter()
        })
        load()
    }

    private fun load() {
        Thread {
            val res = try { Delta.allPerpetuals() } catch (e: Exception) { null }
            runOnUiThread {
                if (res == null || res.isEmpty()) {
                    status.text = "Couldn't reach Delta Exchange. Check internet and reopen."
                } else {
                    all = res
                    status.text = "${res.size} coins · most traded first"
                    filter()
                }
            }
        }.start()
    }

    private fun filter() {
        val q = search.text.toString().trim().uppercase()
        shown.clear()
        shown.addAll(
            if (q.isEmpty()) all
            else all.filter { it.symbol.contains(q) || it.description.uppercase().contains(q) }
        )
        adapter.notifyDataSetChanged()
    }

    private fun pick(t: Ticker) {
        Store.setSymbol(this, widgetId, t.symbol)
        Store.saveTicker(this, t)
        val mgr = AppWidgetManager.getInstance(this)
        PriceWidget.render(this, mgr, widgetId, t.symbol, t, emptyList(), System.currentTimeMillis())
        PriceService.start(this)
        setResult(RESULT_OK, Intent().putExtra(AppWidgetManager.EXTRA_APPWIDGET_ID, widgetId))
        finish()
    }
}
