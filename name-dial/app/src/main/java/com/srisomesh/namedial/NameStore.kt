package com.srisomesh.namedial

import android.content.ContentValues
import android.content.Context
import android.database.sqlite.SQLiteDatabase
import android.database.sqlite.SQLiteOpenHelper

/**
 * Names the network (CNAP) showed for incoming calls, kept on this phone only.
 * One row per number: the latest name seen. Lets the call log show names for
 * numbers that are not saved as contacts.
 */
class NameStore private constructor(context: Context) :
    SQLiteOpenHelper(context.applicationContext, "names.db", null, 1) {

    override fun onCreate(db: SQLiteDatabase) {
        db.execSQL("CREATE TABLE names (k TEXT PRIMARY KEY, name TEXT NOT NULL, number TEXT, updated INTEGER)")
    }

    override fun onUpgrade(db: SQLiteDatabase, oldVersion: Int, newVersion: Int) {}

    @Volatile private var cache: HashMap<String, String>? = null

    @Synchronized
    fun all(): Map<String, String> {
        cache?.let { return it }
        val m = HashMap<String, String>()
        readableDatabase.rawQuery("SELECT k, name FROM names", null).use { c ->
            while (c.moveToNext()) m[c.getString(0)] = c.getString(1)
        }
        cache = m
        return m
    }

    fun get(number: String?): String? = all()[Phone.key(number)]

    /** Saves a name; returns true if it was new or changed. */
    @Synchronized
    fun put(number: String?, name: String): Boolean {
        val k = Phone.key(number)
        if (k.length < 6) return false
        if (all()[k] == name) return false
        writableDatabase.insertWithOnConflict("names", null, ContentValues().apply {
            put("k", k); put("name", name); put("number", number); put("updated", System.currentTimeMillis())
        }, SQLiteDatabase.CONFLICT_REPLACE)
        cache?.put(k, name)
        return true
    }

    @Synchronized
    fun remove(number: String?) {
        val k = Phone.key(number)
        writableDatabase.delete("names", "k = ?", arrayOf(k))
        cache?.remove(k)
    }

    fun count(): Int = all().size

    companion object {
        @Volatile private var inst: NameStore? = null
        fun get(context: Context): NameStore =
            inst ?: synchronized(this) { inst ?: NameStore(context).also { inst = it } }
    }
}
