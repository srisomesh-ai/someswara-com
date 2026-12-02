package com.someswara.hirefinder;

import android.content.Context;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.File;
import java.io.FileInputStream;
import java.io.FileOutputStream;
import java.nio.charset.StandardCharsets;

/** Reads and writes candidates.json: {"people": [...], "settings": {...}}. Shared with app.html. */
final class CandidateStore {
    private CandidateStore() { }

    static File file(Context ctx) {
        return new File(ctx.getFilesDir(), "candidates.json");
    }

    static synchronized String read(Context ctx) {
        File f = file(ctx);
        if (!f.exists()) return "{\"people\":[],\"settings\":{}}";
        try (FileInputStream in = new FileInputStream(f)) {
            byte[] buf = new byte[(int) f.length()];
            int off = 0, n;
            while (off < buf.length && (n = in.read(buf, off, buf.length - off)) > 0) off += n;
            return new String(buf, 0, off, StandardCharsets.UTF_8);
        } catch (Exception e) {
            return "{\"people\":[],\"settings\":{}}";
        }
    }

    static synchronized void write(Context ctx, String json) {
        File f = file(ctx);
        File tmp = new File(f.getPath() + ".tmp");
        try (FileOutputStream out = new FileOutputStream(tmp)) {
            out.write(json.getBytes(StandardCharsets.UTF_8));
        } catch (Exception e) {
            return;
        }
        //noinspection ResultOfMethodCallIgnored
        tmp.renameTo(f);
    }

    static JSONObject load(Context ctx) {
        try {
            Object v = new org.json.JSONTokener(read(ctx)).nextValue();
            JSONObject o;
            if (v instanceof JSONArray) {
                o = new JSONObject();
                o.put("people", v);
            } else {
                o = (JSONObject) v;
            }
            if (!o.has("people")) o.put("people", new JSONArray());
            if (!o.has("settings")) o.put("settings", new JSONObject());
            return o;
        } catch (Exception e) {
            JSONObject o = new JSONObject();
            try {
                o.put("people", new JSONArray());
                o.put("settings", new JSONObject());
            } catch (Exception ignored) { }
            return o;
        }
    }

    static String key(String url) {
        if (url == null) return "";
        String u = url.split("\\?")[0].split("#")[0];
        while (u.endsWith("/")) u = u.substring(0, u.length() - 1);
        return u.toLowerCase();
    }

    /**
     * Adds the person, or updates the saved one with the same link.
     * Returns 1 for added, 2 for updated.
     */
    static synchronized int upsert(Context ctx, JSONObject person) throws Exception {
        JSONObject data = load(ctx);
        JSONArray people = data.getJSONArray("people");
        String k = key(person.optString("url"));
        int result = 1;
        JSONObject target = null;
        if (!k.isEmpty()) {
            for (int i = 0; i < people.length(); i++) {
                JSONObject p = people.getJSONObject(i);
                if (k.equals(key(p.optString("url")))) { target = p; break; }
            }
        }
        if (target == null) {
            people.put(person);
        } else {
            result = 2;
            java.util.Iterator<String> it = person.keys();
            while (it.hasNext()) {
                String f = it.next();
                Object v = person.get(f);
                if (v instanceof String && ((String) v).isEmpty()) continue;
                if ("status".equals(f) || "added".equals(f)) continue; // keep the existing progress
                target.put(f, v);
            }
        }
        write(ctx, data.toString());
        return result;
    }

    static int count(Context ctx) {
        try {
            return load(ctx).getJSONArray("people").length();
        } catch (Exception e) {
            return 0;
        }
    }
}
