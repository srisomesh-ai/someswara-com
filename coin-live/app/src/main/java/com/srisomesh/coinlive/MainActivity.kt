package com.srisomesh.coinlive

import android.Manifest
import android.app.Activity
import android.content.Intent
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.PowerManager
import android.provider.Settings
import android.widget.LinearLayout
import android.widget.ScrollView
import android.widget.TextView

class MainActivity : Activity() {

    private lateinit var info: TextView
    private lateinit var intervalBtn: android.widget.Button

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val pad = Ui.dp(this, 20)
        val col = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            setPadding(pad, pad, pad, pad)
        }
        col.addView(Ui.text(this, "Coin Live", 26f, "#FFFFFFFF"))
        col.addView(Ui.text(this,
            "Add the widget: long-press the home screen → Widgets → Coin Live → pick a coin.\n\n" +
            "Prices come from Delta Exchange India (USD) and refresh every few seconds while the screen is on. " +
            "Tap the widget to refresh instantly. To change the coin, long-press the widget → edit / settings."))

        col.addView(Ui.button(this, "Allow running in background") { askBattery() })
        col.addView(Ui.text(this,
            "On Vivo also open: Settings → Battery → Background power consumption management → Coin Live → Allow. " +
            "Otherwise Vivo may stop live updates.", 13f, "#99FFFFFF"))
        col.addView(Ui.button(this, "Open app settings") {
            startActivity(Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS, Uri.parse("package:$packageName")))
        })

        intervalBtn = Ui.button(this, "") {
            Store.setInterval(this, if (Store.interval(this) == 5) 10 else 5)
            refreshUi()
        }
        col.addView(intervalBtn)
        col.addView(Ui.button(this, "Start live updates now") { PriceService.start(this); refreshUi() })

        info = Ui.text(this, "", 13f, "#99FFFFFF")
        col.addView(info)
        setContentView(ScrollView(this).apply { addView(col) })

        if (Build.VERSION.SDK_INT >= 33 &&
            checkSelfPermission(Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED
        ) {
            requestPermissions(arrayOf(Manifest.permission.POST_NOTIFICATIONS), 1)
        }
    }

    override fun onResume() {
        super.onResume()
        refreshUi()
        PriceService.start(this)
    }

    private fun refreshUi() {
        intervalBtn.text = "Refresh every ${Store.interval(this)} seconds (tap to change)"
        val n = PriceWidget.allIds(this).size
        val pm = getSystemService(POWER_SERVICE) as PowerManager
        val bg = if (pm.isIgnoringBatteryOptimizations(packageName)) "allowed" else "NOT allowed yet"
        info.text = "Widgets on home screen: $n\nBackground running: $bg\nVersion ${
            packageManager.getPackageInfo(packageName, 0).versionName
        }"
    }

    private fun askBattery() {
        try {
            startActivity(
                Intent(Settings.ACTION_REQUEST_IGNORE_BATTERY_OPTIMIZATIONS, Uri.parse("package:$packageName"))
            )
        } catch (e: Exception) {
            startActivity(Intent(Settings.ACTION_IGNORE_BATTERY_OPTIMIZATION_SETTINGS))
        }
    }
}
