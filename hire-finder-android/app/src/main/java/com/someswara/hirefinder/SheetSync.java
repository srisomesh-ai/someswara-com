package com.someswara.hirefinder;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.nio.charset.StandardCharsets;

/** Sends people to the team's Google Sheet (an Apps Script web app the owner sets up). */
final class SheetSync {
    interface Done { void result(boolean ok, String message); }

    private SheetSync() { }

    static void send(String sheetUrl, JSONArray people, Done done) {
        new Thread(() -> {
            boolean ok = false;
            String msg;
            HttpURLConnection c = null;
            try {
                JSONObject body = new JSONObject();
                body.put("people", people);
                byte[] bytes = body.toString().getBytes(StandardCharsets.UTF_8);
                c = (HttpURLConnection) new URL(sheetUrl).openConnection();
                c.setRequestMethod("POST");
                c.setDoOutput(true);
                c.setConnectTimeout(15000);
                c.setReadTimeout(30000);
                // Apps Script answers a POST with a redirect after it has stored the rows.
                c.setInstanceFollowRedirects(false);
                c.setRequestProperty("Content-Type", "text/plain; charset=utf-8");
                try (OutputStream out = c.getOutputStream()) {
                    out.write(bytes);
                }
                int code = c.getResponseCode();
                ok = code == 200 || code == 302 || code == 303;
                msg = ok ? "Sent " + people.length() + " to the team sheet" : "Team sheet error " + code;
            } catch (Exception e) {
                msg = "Team sheet not reached: " + e.getMessage();
            } finally {
                if (c != null) c.disconnect();
            }
            if (done != null) done.result(ok, msg);
        }).start();
    }
}
