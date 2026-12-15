package com.someswara.mapsextractor;

import android.content.Context;

import org.json.JSONArray;
import org.json.JSONException;
import org.json.JSONObject;

import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.nio.charset.StandardCharsets;
import java.util.Iterator;
import java.util.LinkedHashMap;
import java.util.Map;

/** Saved places, keyed by Google place id, kept in a JSON file in app storage. */
public final class PlaceStore {
    private static PlaceStore instance;

    private final File file;
    private final LinkedHashMap<String, JSONObject> places = new LinkedHashMap<>();

    public static synchronized PlaceStore get(Context ctx) {
        if (instance == null) instance = new PlaceStore(ctx.getApplicationContext());
        return instance;
    }

    private PlaceStore(Context ctx) {
        file = new File(ctx.getFilesDir(), "places.json");
        load();
    }

    private void load() {
        if (!file.exists()) return;
        try (FileInputStream in = new FileInputStream(file)) {
            byte[] buf = new byte[(int) file.length()];
            int off = 0;
            while (off < buf.length) {
                int n = in.read(buf, off, buf.length - off);
                if (n < 0) break;
                off += n;
            }
            JSONArray arr = new JSONArray(new String(buf, 0, off, StandardCharsets.UTF_8));
            for (int i = 0; i < arr.length(); i++) {
                JSONObject p = arr.getJSONObject(i);
                places.put(p.optString("id"), p);
            }
        } catch (Exception ignored) {
            // A broken file starts the list fresh.
        }
    }

    public synchronized void save() {
        File tmp = new File(file.getPath() + ".tmp");
        try (FileOutputStream out = new FileOutputStream(tmp)) {
            out.write(toJson().getBytes(StandardCharsets.UTF_8));
        } catch (Exception e) {
            return;
        }
        //noinspection ResultOfMethodCallIgnored
        tmp.renameTo(file);
    }

    public synchronized String toJson() {
        JSONArray arr = new JSONArray();
        for (JSONObject p : places.values()) arr.put(p);
        return arr.toString();
    }

    public synchronized int size() {
        return places.size();
    }

    public synchronized int phoneCount() {
        int n = 0;
        for (JSONObject p : places.values()) if (!p.optString("phone").isEmpty()) n++;
        return n;
    }

    public synchronized JSONObject find(String id) {
        return places.get(id);
    }

    /** Adds a place from the list, keeping any non-empty values already saved. */
    public synchronized void mergeCard(JSONObject card) throws JSONException {
        String id = card.optString("id");
        if (id.isEmpty()) return;
        JSONObject prev = places.get(id);
        if (prev == null) {
            places.put(id, card);
            return;
        }
        Iterator<String> keys = card.keys();
        while (keys.hasNext()) {
            String k = keys.next();
            Object v = card.get(k);
            if ("detailed".equals(k)) continue;
            if (v instanceof String && ((String) v).isEmpty()) continue;
            // Never replace a full address from the place page with the short list one.
            if (prev.optBoolean("detailed") && ("address".equals(k) || "phone".equals(k))
                    && !prev.optString(k).isEmpty()) continue;
            prev.put(k, v);
        }
    }

    /** Applies values read from the place's own page. */
    public synchronized void mergeDetails(String id, JSONObject d) throws JSONException {
        JSONObject p = places.get(id);
        if (p == null) return;
        Iterator<String> keys = d.keys();
        while (keys.hasNext()) {
            String k = keys.next();
            String v = d.optString(k);
            if ("name".equals(k)) continue; // keep the list name, it matches the search
            if (!v.isEmpty()) p.put(k, v);
        }
        p.put("detailed", true);
    }

    public synchronized void clear() {
        places.clear();
        save();
    }

    public synchronized Map<String, JSONObject> snapshot() {
        return new LinkedHashMap<>(places);
    }
}
