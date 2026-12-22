package com.srisomesh.namedial

import android.app.Activity
import android.app.AlertDialog
import android.app.NotificationManager
import android.app.role.RoleManager
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Intent
import android.database.ContentObserver
import android.net.Uri
import android.os.Build
import android.os.Bundle
import android.os.Handler
import android.os.Looper
import android.provider.CallLog
import android.provider.ContactsContract
import android.provider.Settings
import android.telecom.TelecomManager
import android.text.Editable
import android.text.InputType
import android.text.TextWatcher
import android.view.Gravity
import android.view.View
import android.view.ViewGroup
import android.widget.BaseAdapter
import android.widget.EditText
import android.widget.FrameLayout
import android.widget.GridLayout
import android.widget.LinearLayout
import android.widget.ListView
import android.widget.PopupMenu
import android.widget.TextView
import kotlin.concurrent.thread

class MainActivity : Activity() {

    private val handler = Handler(Looper.getMainLooper())
    private lateinit var banner: LinearLayout
    private lateinit var bannerText: TextView
    private lateinit var bannerButton: TextView
    private lateinit var pages: List<View>
    private lateinit var tabs: List<TextView>
    private lateinit var recentsList: ListView
    private lateinit var recentsEmpty: TextView
    private lateinit var contactsList: ListView
    private lateinit var contactSearch: EditText
    private lateinit var dialDisplay: TextView
    private lateinit var dialHint: TextView
    private var dialMatch: String? = null
    private var tab = 0

    private var logItems: List<LogItem> = emptyList()
    private var allContacts: List<Pair<String, String>> = emptyList()
    private var shownContacts: List<Pair<String, String>> = emptyList()
    private var contactMap: Map<String, String> = emptyMap()

    private val logObserver = object : ContentObserver(handler) {
        override fun onChange(selfChange: Boolean) {
            handler.removeCallbacks(reload); handler.postDelayed(reload, 400)
        }
    }
    private val reload = Runnable { loadAll() }

    data class LogItem(
        val ids: MutableList<Long>, val number: String, val name: String?, val fromNetwork: Boolean,
        val type: Int, val date: Long, val duration: Long, val sim: String?, var count: Int = 1,
    )

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        buildUi()
        handleDialIntent(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        handleDialIntent(intent)
    }

    override fun onResume() {
        super.onResume()
        updateBanner()
        if (Perms.has(this, android.Manifest.permission.READ_CALL_LOG)) {
            try { contentResolver.registerContentObserver(CallLog.Calls.CONTENT_URI, true, logObserver) } catch (_: Exception) {}
        }
        loadAll()
        MissedReceiver.clear(this)
        // If a call is going on, offer a way back to it.
        if (CallState.primary() != null) bannerFor("A call is in progress", "Return to call") {
            startActivity(Intent(this, InCallActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
        }
    }

    override fun onPause() {
        try { contentResolver.unregisterContentObserver(logObserver) } catch (_: Exception) {}
        super.onPause()
    }

    private fun handleDialIntent(i: Intent?) {
        val data = i?.data ?: return
        if (data.scheme == "tel") {
            showTab(1)
            dialDisplay.text = data.schemeSpecificPart.orEmpty()
            updateDialHint()
        }
    }

    // ───────────────────────── layout ─────────────────────────

    private fun buildUi() {
        val c = this
        val root = Ui.col(c).apply { setBackgroundColor(Ui.BG) }

        val header = Ui.row(c).apply { setPadding(Ui.dp(c, 20), Ui.dp(c, 18), Ui.dp(c, 8), Ui.dp(c, 8)) }
        header.addView(Ui.text(c, "Name Dial", 24f, Ui.TEXT, true), Ui.lp(0, Ui.WRAP, 1f))
        val menu = Ui.text(c, "⋮", 26f, Ui.TEXT).apply {
            gravity = Gravity.CENTER
            setOnClickListener { showMenu(it) }
        }
        header.addView(menu, Ui.lp(Ui.dp(c, 48), Ui.dp(c, 48)))
        root.addView(header)

        banner = Ui.col(c).apply {
            background = Ui.round(0xFF243B2F.toInt(), Ui.dp(c, 14).toFloat())
            setPadding(Ui.dp(c, 16), Ui.dp(c, 14), Ui.dp(c, 16), Ui.dp(c, 14))
            visibility = View.GONE
        }
        bannerText = Ui.text(c, "", 14f, Ui.TEXT)
        bannerButton = Ui.text(c, "", 15f, Ui.BG, true).apply {
            background = Ui.round(Ui.GREEN, Ui.dp(c, 20).toFloat())
            setPadding(Ui.dp(c, 18), Ui.dp(c, 9), Ui.dp(c, 18), Ui.dp(c, 9))
        }
        banner.addView(bannerText)
        banner.addView(bannerButton, Ui.lp(Ui.WRAP, Ui.WRAP).apply { topMargin = Ui.dp(c, 10) })
        root.addView(banner, Ui.lp(Ui.MATCH, Ui.WRAP).apply { setMargins(Ui.dp(c, 14), Ui.dp(c, 4), Ui.dp(c, 14), Ui.dp(c, 8)) })

        val content = FrameLayout(c)
        pages = listOf(buildRecents(), buildKeypad(), buildContacts())
        pages.forEach { content.addView(it, FrameLayout.LayoutParams(Ui.MATCH, Ui.MATCH)) }
        root.addView(content, Ui.lp(Ui.MATCH, 0, 1f))

        val nav = Ui.row(c).apply { setBackgroundColor(0xFF161B21.toInt()) }
        tabs = listOf("🕘\nRecents", "⌗\nKeypad", "👤\nContacts").mapIndexed { i, label ->
            Ui.text(c, label, 13f, Ui.MUTED).apply {
                gravity = Gravity.CENTER
                setPadding(0, Ui.dp(c, 8), 0, Ui.dp(c, 8))
                setOnClickListener { showTab(i) }
            }
        }
        tabs.forEach { nav.addView(it, Ui.lp(0, Ui.WRAP, 1f)) }
        root.addView(nav, Ui.lp(Ui.MATCH, Ui.WRAP))

        setContentView(root)
        showTab(0)
    }

    private fun showTab(i: Int) {
        tab = i
        pages.forEachIndexed { j, v -> v.visibility = if (j == i) View.VISIBLE else View.GONE }
        tabs.forEachIndexed { j, t -> t.setTextColor(if (j == i) Ui.GREEN else Ui.MUTED) }
    }

    private fun bannerFor(text: String, button: String, action: () -> Unit) {
        banner.visibility = View.VISIBLE
        bannerText.text = text
        bannerButton.text = button
        bannerButton.setOnClickListener { action() }
    }

    private fun updateBanner() {
        banner.visibility = View.GONE
        when {
            !Perms.isDefaultDialer(this) -> bannerFor(
                "Make Name Dial your phone app. Then, when an unsaved number calls, the name the network shows is saved and appears in your call log.",
                "Set as phone app"
            ) { requestDefault() }
            Perms.missing(this).isNotEmpty() -> bannerFor(
                "Name Dial needs Phone, Call log, Contacts and Notifications permissions to show your calls.",
                "Allow"
            ) { requestPermissions(Perms.missing(this).toTypedArray(), 2) }
            Build.VERSION.SDK_INT >= 34 && getSystemService(NotificationManager::class.java)?.canUseFullScreenIntent() == false -> bannerFor(
                "Allow full-screen notifications, so incoming calls show on the lock screen.",
                "Open setting"
            ) {
                try { startActivity(Intent(Settings.ACTION_MANAGE_APP_USE_FULL_SCREEN_INTENT, Uri.parse("package:$packageName"))) } catch (_: Exception) {}
            }
        }
    }

    private fun requestDefault() {
        try {
            if (Build.VERSION.SDK_INT >= 29) {
                val rm = getSystemService(RoleManager::class.java)
                startActivityForResult(rm.createRequestRoleIntent(RoleManager.ROLE_DIALER), 1)
            } else {
                startActivityForResult(Intent(TelecomManager.ACTION_CHANGE_DEFAULT_DIALER)
                    .putExtra(TelecomManager.EXTRA_CHANGE_DEFAULT_DIALER_PACKAGE_NAME, packageName), 1)
            }
        } catch (e: Exception) {
            openDefaultAppsSettings()
        }
    }

    private fun openDefaultAppsSettings() {
        try { startActivity(Intent(Settings.ACTION_MANAGE_DEFAULT_APPS_SETTINGS)) } catch (_: Exception) {
            startActivity(Intent(Settings.ACTION_SETTINGS))
        }
    }

    @Deprecated("Deprecated in Java")
    override fun onActivityResult(requestCode: Int, resultCode: Int, data: Intent?) {
        super.onActivityResult(requestCode, resultCode, data)
        if (requestCode == 1) {
            if (!Perms.isDefaultDialer(this)) Ui.toast(this, "Name Dial is not the phone app yet")
            val missing = Perms.missing(this)
            if (missing.isNotEmpty()) requestPermissions(missing.toTypedArray(), 2)
            updateBanner()
        }
    }

    override fun onRequestPermissionsResult(requestCode: Int, permissions: Array<out String>, grantResults: IntArray) {
        super.onRequestPermissionsResult(requestCode, permissions, grantResults)
        updateBanner()
        loadAll()
    }

    private fun showMenu(anchor: View) {
        val pm = PopupMenu(this, anchor)
        pm.menu.add(0, 1, 0, "Names remembered: ${NameStore.get(this).count()}").isEnabled = false
        pm.menu.add(0, 2, 0, "Diagnostics (last calls)")
        pm.menu.add(0, 3, 0, "Change default phone app")
        pm.menu.add(0, 4, 0, "About")
        pm.setOnMenuItemClickListener {
            when (it.itemId) {
                2 -> AlertDialog.Builder(this).setTitle("What the network sent").setMessage(Diag.text(this))
                    .setPositiveButton("Close", null)
                    .setNeutralButton("Copy") { _, _ -> copy(Diag.text(this)) }.show()
                3 -> openDefaultAppsSettings()
                4 -> AlertDialog.Builder(this).setTitle("Name Dial ${versionName()}").setMessage(
                    "A phone app without ads.\n\nWhen a number that is not in your contacts calls, the phone network shows the caller's registered name (CNAP). Name Dial saves that name on this phone and shows it in your call log, and when you call the number back.\n\nNames are kept only on this phone. Nothing is uploaded."
                ).setPositiveButton("OK", null).show()
            }
            true
        }
        pm.show()
    }

    private fun versionName() = try { packageManager.getPackageInfo(packageName, 0).versionName } catch (e: Exception) { "" }

    // ───────────────────────── recents ─────────────────────────

    private fun buildRecents(): View {
        val c = this
        val frame = FrameLayout(c)
        recentsList = ListView(c).apply {
            divider = null
            adapter = RecentsAdapter()
            setOnItemClickListener { _, _, pos, _ -> logItems.getOrNull(pos)?.let { dial(it.number) } }
            setOnItemLongClickListener { _, _, pos, _ -> logItems.getOrNull(pos)?.let { logOptions(it) }; true }
        }
        recentsEmpty = Ui.text(c, "", 15f, Ui.MUTED).apply { gravity = Gravity.CENTER; setPadding(Ui.dp(c, 32), 0, Ui.dp(c, 32), 0) }
        frame.addView(recentsList, FrameLayout.LayoutParams(Ui.MATCH, Ui.MATCH))
        frame.addView(recentsEmpty, FrameLayout.LayoutParams(Ui.MATCH, Ui.MATCH))
        return frame
    }

    private fun loadAll() {
        thread {
            val cmap = Phone.contactMap(this)
            val items = loadLog(cmap)
            val contacts = loadContacts()
            runOnUiThread {
                contactMap = cmap
                logItems = items
                allContacts = contacts
                (recentsList.adapter as BaseAdapter).notifyDataSetChanged()
                recentsEmpty.text = when {
                    !Perms.has(this, android.Manifest.permission.READ_CALL_LOG) -> "Allow the Call log permission to see your calls."
                    items.isEmpty() -> "No calls yet."
                    else -> ""
                }
                recentsEmpty.visibility = if (recentsEmpty.text.isEmpty()) View.GONE else View.VISIBLE
                filterContacts()
                updateDialHint()
            }
        }
    }

    private fun loadLog(cmap: Map<String, String>): List<LogItem> {
        if (!Perms.has(this, android.Manifest.permission.READ_CALL_LOG)) return emptyList()
        val names = NameStore.get(this).all()
        val sims = Phone.simLabels(this)
        val out = ArrayList<LogItem>()
        try {
            contentResolver.query(
                CallLog.Calls.CONTENT_URI,
                arrayOf(CallLog.Calls._ID, CallLog.Calls.NUMBER, CallLog.Calls.CACHED_NAME, CallLog.Calls.TYPE,
                    CallLog.Calls.DATE, CallLog.Calls.DURATION, CallLog.Calls.PHONE_ACCOUNT_ID),
                null, null, "${CallLog.Calls.DATE} DESC"
            )?.use { cur ->
                while (cur.moveToNext() && out.size < 400) {
                    val id = cur.getLong(0)
                    val number = cur.getString(1).orEmpty()
                    val k = Phone.key(number)
                    val contact = cmap[k] ?: cur.getString(2)?.takeIf { it.isNotBlank() }
                    val net = if (contact == null) names[k] else null
                    val type = cur.getInt(3)
                    val item = LogItem(mutableListOf(id), number, contact ?: net, net != null, type,
                        cur.getLong(4), cur.getLong(5), sims[cur.getString(6)])
                    val last = out.lastOrNull()
                    // Group back-to-back calls with the same number and kind, like other phone apps.
                    if (last != null && Phone.key(last.number) == k && k.isNotEmpty() && group(last.type) == group(type)) {
                        last.count++; last.ids.add(id)
                    } else out.add(item)
                }
            }
        } catch (_: Exception) {
        }
        return out
    }

    private fun group(type: Int) = when (type) {
        CallLog.Calls.MISSED_TYPE -> 1
        CallLog.Calls.REJECTED_TYPE, CallLog.Calls.BLOCKED_TYPE -> 2
        CallLog.Calls.OUTGOING_TYPE -> 3
        else -> 0
    }

    private inner class RecentsAdapter : BaseAdapter() {
        override fun getCount() = logItems.size
        override fun getItem(p: Int) = logItems[p]
        override fun getItemId(p: Int) = p.toLong()
        override fun getView(p: Int, convert: View?, parent: ViewGroup?): View {
            val c = this@MainActivity
            val it = logItems[p]
            val row = Ui.row(c).apply { setPadding(Ui.dp(c, 16), Ui.dp(c, 10), Ui.dp(c, 8), Ui.dp(c, 10)) }
            val title = it.name ?: it.number.ifEmpty { "Private number" }
            val avatar = Ui.text(c, if (it.name != null) Ui.initial(it.name) else "#", 18f, 0xFFFFFFFF.toInt(), true).apply {
                gravity = Gravity.CENTER
                background = Ui.oval(if (it.name != null) Ui.avatarColor(title) else 0xFF3A444F.toInt())
            }
            row.addView(avatar, Ui.lp(Ui.dp(c, 44), Ui.dp(c, 44)).apply { rightMargin = Ui.dp(c, 14) })

            val mid = Ui.col(c)
            val titleRow = Ui.row(c)
            val missed = it.type == CallLog.Calls.MISSED_TYPE || it.type == CallLog.Calls.REJECTED_TYPE
            titleRow.addView(Ui.text(c, title + if (it.count > 1) "  (${it.count})" else "", 16f, if (missed) Ui.RED else Ui.TEXT, true).apply {
                maxLines = 1; ellipsize = android.text.TextUtils.TruncateAt.END
            }, Ui.lp(0, Ui.WRAP, 1f))
            if (it.fromNetwork) {
                titleRow.addView(Ui.text(c, "network name", 10f, Ui.GREEN).apply {
                    background = Ui.round(0x332ECC71, Ui.dp(c, 8).toFloat())
                    setPadding(Ui.dp(c, 6), Ui.dp(c, 1), Ui.dp(c, 6), Ui.dp(c, 1))
                }, Ui.lp(Ui.WRAP, Ui.WRAP).apply { leftMargin = Ui.dp(c, 6) })
            }
            mid.addView(titleRow, Ui.lp(Ui.MATCH, Ui.WRAP))

            val (arrow, color) = when (it.type) {
                CallLog.Calls.INCOMING_TYPE -> "↙" to Ui.GREEN
                CallLog.Calls.OUTGOING_TYPE -> "↗" to Ui.BLUE
                CallLog.Calls.MISSED_TYPE -> "↙" to Ui.RED
                CallLog.Calls.REJECTED_TYPE -> "⊘" to Ui.RED
                CallLog.Calls.BLOCKED_TYPE -> "⊘" to Ui.MUTED
                else -> "•" to Ui.MUTED
            }
            val parts = listOfNotNull(
                if (it.name != null) it.number else null,
                it.sim,
                Ui.when_(c, it.date),
                Ui.duration(it.duration).ifEmpty { null },
            )
            val sub = android.text.SpannableStringBuilder("$arrow  ").apply {
                setSpan(android.text.style.ForegroundColorSpan(color), 0, 1, 0)
                append(parts.joinToString(" · "))
            }
            mid.addView(Ui.text(c, sub, 13f, Ui.MUTED).apply { maxLines = 1; ellipsize = android.text.TextUtils.TruncateAt.END })
            row.addView(mid, Ui.lp(0, Ui.WRAP, 1f))

            val callBtn = Ui.text(c, "📞", 20f).apply {
                gravity = Gravity.CENTER
                setOnClickListener { _ -> dial(it.number) }
            }
            row.addView(callBtn, Ui.lp(Ui.dp(c, 48), Ui.dp(c, 48)))
            return row
        }
    }

    private fun logOptions(it: LogItem) {
        val opts = mutableListOf<Pair<String, () -> Unit>>()
        opts += "Call ${it.number}" to { dial(it.number) }
        opts += "Send SMS" to { startActivity(Intent(Intent.ACTION_SENDTO, Uri.fromParts("smsto", it.number, null))) }
        opts += "Copy number" to { copy(it.number) }
        if (it.name == null || it.fromNetwork) {
            opts += "Save as contact" to {
                startActivity(Intent(ContactsContract.Intents.Insert.ACTION).apply {
                    type = ContactsContract.RawContacts.CONTENT_TYPE
                    putExtra(ContactsContract.Intents.Insert.PHONE, it.number)
                    if (it.name != null) putExtra(ContactsContract.Intents.Insert.NAME, it.name)
                })
            }
            opts += "Set name in Name Dial" to { editName(it) }
        }
        if (it.fromNetwork) opts += "Forget this name" to { NameStore.get(this).remove(it.number); loadAll() }
        opts += (if (it.count > 1) "Delete these ${it.count} calls" else "Delete from call log") to { deleteCalls(it) }
        AlertDialog.Builder(this).setTitle(it.name ?: it.number)
            .setItems(opts.map { o -> o.first }.toTypedArray()) { _, i -> opts[i].second() }
            .show()
    }

    private fun editName(it: LogItem) {
        val input = EditText(this).apply {
            setText(it.name.orEmpty()); inputType = InputType.TYPE_TEXT_FLAG_CAP_WORDS or InputType.TYPE_CLASS_TEXT
        }
        AlertDialog.Builder(this).setTitle("Name for ${it.number}").setView(input)
            .setPositiveButton("Save") { _, _ ->
                val n = input.text.toString().trim()
                if (n.isNotEmpty()) NameStore.get(this).put(it.number, n) else NameStore.get(this).remove(it.number)
                loadAll()
            }.setNegativeButton("Cancel", null).show()
    }

    private fun deleteCalls(it: LogItem) {
        if (!Perms.has(this, android.Manifest.permission.WRITE_CALL_LOG)) {
            requestPermissions(arrayOf(android.Manifest.permission.WRITE_CALL_LOG), 3); return
        }
        try {
            contentResolver.delete(CallLog.Calls.CONTENT_URI, "${CallLog.Calls._ID} IN (${it.ids.joinToString(",")})", null)
        } catch (e: Exception) {
            Ui.toast(this, "Could not delete: ${e.message}")
        }
        loadAll()
    }

    private fun copy(s: String) {
        getSystemService(ClipboardManager::class.java)?.setPrimaryClip(ClipData.newPlainText("Name Dial", s))
        Ui.toast(this, "Copied")
    }

    private fun dial(number: String) {
        if (number.isBlank()) return
        Phone.call(this, number) { sims, pick ->
            AlertDialog.Builder(this).setTitle("Call with")
                .setItems(sims.map { it.label }.toTypedArray()) { _, i -> pick(sims[i]) }
                .show()
        }
    }

    // ───────────────────────── keypad ─────────────────────────

    private fun buildKeypad(): View {
        val c = this
        val col = Ui.col(c).apply { gravity = Gravity.CENTER_HORIZONTAL; setPadding(0, Ui.dp(c, 8), 0, Ui.dp(c, 12)) }
        col.addView(View(c), Ui.lp(Ui.MATCH, 0, 1f))
        dialDisplay = Ui.text(c, "", 34f, Ui.TEXT).apply {
            gravity = Gravity.CENTER; maxLines = 1
            ellipsize = android.text.TextUtils.TruncateAt.START
            setOnLongClickListener {
                val clip = getSystemService(ClipboardManager::class.java)?.primaryClip
                val t = clip?.takeIf { it.itemCount > 0 }?.getItemAt(0)?.coerceToText(c)?.toString()?.filter { ch -> ch.isDigit() || ch == '+' || ch == '*' || ch == '#' }
                if (!t.isNullOrEmpty()) { text = t; updateDialHint() }
                true
            }
        }
        col.addView(dialDisplay, Ui.lp(Ui.MATCH, Ui.WRAP).apply { setMargins(Ui.dp(c, 16), 0, Ui.dp(c, 16), 0) })
        dialHint = Ui.text(c, "", 15f, Ui.GREEN).apply {
            gravity = Gravity.CENTER
            setPadding(0, Ui.dp(c, 4), 0, Ui.dp(c, 12))
            setOnClickListener { dialMatch?.let { m -> dialDisplay.text = m; updateDialHint() } }
        }
        col.addView(dialHint, Ui.lp(Ui.MATCH, Ui.WRAP))

        val letters = mapOf('2' to "ABC", '3' to "DEF", '4' to "GHI", '5' to "JKL", '6' to "MNO", '7' to "PQRS", '8' to "TUV", '9' to "WXYZ", '0' to "+")
        val grid = GridLayout(c).apply { columnCount = 3 }
        "123456789*0#".forEach { ch ->
            val key = Ui.col(c).apply {
                gravity = Gravity.CENTER
                background = Ui.oval(0xFF1E252D.toInt())
                addView(Ui.text(c, ch.toString(), 28f, Ui.TEXT).apply { gravity = Gravity.CENTER })
                letters[ch]?.let { l -> addView(Ui.text(c, l, 10f, Ui.MUTED).apply { gravity = Gravity.CENTER }) }
                setOnClickListener { dialDisplay.append(ch.toString()); updateDialHint() }
                if (ch == '0') setOnLongClickListener { dialDisplay.append("+"); updateDialHint(); true }
            }
            grid.addView(key, GridLayout.LayoutParams().apply {
                width = Ui.dp(c, 72); height = Ui.dp(c, 72)
                setMargins(Ui.dp(c, 12), Ui.dp(c, 6), Ui.dp(c, 12), Ui.dp(c, 6))
            })
        }
        col.addView(grid, Ui.lp(Ui.WRAP, Ui.WRAP))

        val bottom = Ui.row(c).apply { gravity = Gravity.CENTER; setPadding(0, Ui.dp(c, 10), 0, 0) }
        bottom.addView(View(c), Ui.lp(Ui.dp(c, 72), Ui.dp(c, 1)).apply { setMargins(Ui.dp(c, 12), 0, Ui.dp(c, 12), 0) })
        bottom.addView(Ui.text(c, "✆", 30f, 0xFFFFFFFF.toInt()).apply {
            gravity = Gravity.CENTER
            background = Ui.oval(Ui.GREEN)
            setOnClickListener {
                val n = dialDisplay.text.toString()
                if (n.isEmpty()) {
                    // Empty keypad: bring back the last number called, like other phone apps.
                    logItems.firstOrNull { it.type == CallLog.Calls.OUTGOING_TYPE }?.let { dialDisplay.text = it.number; updateDialHint() }
                } else dial(n)
            }
        }, Ui.lp(Ui.dp(c, 72), Ui.dp(c, 72)).apply { setMargins(Ui.dp(c, 12), 0, Ui.dp(c, 12), 0) })
        bottom.addView(Ui.text(c, "⌫", 26f, Ui.MUTED).apply {
            gravity = Gravity.CENTER
            setOnClickListener { dialDisplay.text = dialDisplay.text.dropLast(1); updateDialHint() }
            setOnLongClickListener { dialDisplay.text = ""; updateDialHint(); true }
        }, Ui.lp(Ui.dp(c, 72), Ui.dp(c, 72)).apply { setMargins(Ui.dp(c, 12), 0, Ui.dp(c, 12), 0) })
        col.addView(bottom)
        return col
    }

    /** Under the typed number: whose number it is (contact or network name), or the best match. */
    private fun updateDialHint() {
        if (!::dialHint.isInitialized) return
        val typed = dialDisplay.text.toString()
        val k = Phone.key(typed)
        dialMatch = null
        if (k.length < 3) { dialHint.text = ""; return }
        val names = NameStore.get(this).all()
        val exact = contactMap[k] ?: names[k]?.let { "$it · network name" }
        if (exact != null) { dialHint.text = exact; return }
        val contactHit = contactMap.entries.firstOrNull { it.key.contains(k) }
        val netHit = if (contactHit == null) names.entries.firstOrNull { it.key.contains(k) } else null
        val hit = contactHit ?: netHit
        if (hit != null) {
            dialMatch = hit.key
            dialHint.text = "${hit.value} · ${hit.key}  (tap)"
        } else dialHint.text = ""
    }

    // ───────────────────────── contacts ─────────────────────────

    private fun buildContacts(): View {
        val c = this
        val col = Ui.col(c)
        contactSearch = EditText(c).apply {
            hint = "Search contacts"
            setHintTextColor(Ui.MUTED); setTextColor(Ui.TEXT)
            background = Ui.round(Ui.CARD, Ui.dp(c, 22).toFloat())
            setPadding(Ui.dp(c, 18), Ui.dp(c, 10), Ui.dp(c, 18), Ui.dp(c, 10))
            setSingleLine()
            addTextChangedListener(object : TextWatcher {
                override fun beforeTextChanged(s: CharSequence?, a: Int, b: Int, d: Int) {}
                override fun onTextChanged(s: CharSequence?, a: Int, b: Int, d: Int) {}
                override fun afterTextChanged(s: Editable?) = filterContacts()
            })
        }
        col.addView(contactSearch, Ui.lp(Ui.MATCH, Ui.WRAP).apply { setMargins(Ui.dp(c, 14), Ui.dp(c, 4), Ui.dp(c, 14), Ui.dp(c, 8)) })
        contactsList = ListView(c).apply {
            divider = null
            adapter = object : BaseAdapter() {
                override fun getCount() = shownContacts.size
                override fun getItem(p: Int) = shownContacts[p]
                override fun getItemId(p: Int) = p.toLong()
                override fun getView(p: Int, v: View?, parent: ViewGroup?): View {
                    val (name, number) = shownContacts[p]
                    val row = Ui.row(c).apply { setPadding(Ui.dp(c, 16), Ui.dp(c, 9), Ui.dp(c, 16), Ui.dp(c, 9)) }
                    row.addView(Ui.text(c, Ui.initial(name), 18f, 0xFFFFFFFF.toInt(), true).apply {
                        gravity = Gravity.CENTER; background = Ui.oval(Ui.avatarColor(name))
                    }, Ui.lp(Ui.dp(c, 42), Ui.dp(c, 42)).apply { rightMargin = Ui.dp(c, 14) })
                    val mid = Ui.col(c)
                    mid.addView(Ui.text(c, name, 16f, Ui.TEXT))
                    mid.addView(Ui.text(c, number, 13f, Ui.MUTED))
                    row.addView(mid, Ui.lp(0, Ui.WRAP, 1f))
                    return row
                }
            }
            setOnItemClickListener { _, _, pos, _ -> shownContacts.getOrNull(pos)?.let { dial(it.second) } }
        }
        col.addView(contactsList, Ui.lp(Ui.MATCH, 0, 1f))
        return col
    }

    private fun loadContacts(): List<Pair<String, String>> {
        if (!Perms.has(this, android.Manifest.permission.READ_CONTACTS)) return emptyList()
        val out = ArrayList<Pair<String, String>>()
        val seen = HashSet<String>()
        try {
            contentResolver.query(
                ContactsContract.CommonDataKinds.Phone.CONTENT_URI,
                arrayOf(ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME, ContactsContract.CommonDataKinds.Phone.NUMBER),
                null, null, "${ContactsContract.CommonDataKinds.Phone.DISPLAY_NAME} COLLATE NOCASE ASC"
            )?.use { c ->
                while (c.moveToNext()) {
                    val name = c.getString(0) ?: continue
                    val num = c.getString(1) ?: continue
                    if (seen.add(name + "|" + Phone.key(num))) out.add(name to num)
                }
            }
        } catch (_: Exception) {
        }
        return out
    }

    private fun filterContacts() {
        if (!::contactSearch.isInitialized) return
        val q = contactSearch.text.toString().trim().lowercase()
        val qd = q.filter { it.isDigit() }
        shownContacts = if (q.isEmpty()) allContacts else allContacts.filter { (n, num) ->
            n.lowercase().contains(q) || (qd.length >= 3 && num.filter { it.isDigit() }.contains(qd))
        }
        (contactsList.adapter as BaseAdapter).notifyDataSetChanged()
    }
}
