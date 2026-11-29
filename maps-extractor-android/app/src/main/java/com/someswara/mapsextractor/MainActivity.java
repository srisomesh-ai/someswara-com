package com.someswara.mapsextractor;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.Intent;
import android.graphics.Bitmap;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.view.View;
import android.view.WindowManager;
import android.view.inputmethod.InputMethodManager;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.CheckBox;
import android.widget.EditText;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;

import org.json.JSONArray;
import org.json.JSONObject;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;
import java.util.ArrayDeque;
import java.util.ArrayList;
import java.util.List;
import java.util.Random;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

public class MainActivity extends Activity {
    private static final String HOME = "https://www.google.com/maps?hl=en";
    private static final long DETAIL_TIMEOUT_MS = 20000;

    private enum Phase { IDLE, LIST, DETAILS }

    private WebView web;
    private TextView status;
    private Button startBtn, resultsBtn;
    private CheckBox detailedBox;
    private EditText maxEdit;
    private ProgressBar loading;

    private final Handler ui = new Handler(Looper.getMainLooper());
    private final Random random = new Random();
    private PlaceStore store;
    private String listJs, detailsJs;

    private Phase phase = Phase.IDLE;
    private boolean stopRequested;
    private boolean wantDetails;
    private final List<String> runIds = new ArrayList<>();
    private final ArrayDeque<String> queue = new ArrayDeque<>();
    private String returnUrl;
    private String currentId, currentToken;
    private boolean currentInjected;
    private int detailTotal, detailDone, phonesFound;
    private String query = "";

    private final Runnable detailTimeout = () -> {
        if (phase == Phase.DETAILS) nextDetail();
    };

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        setContentView(R.layout.activity_main);
        store = PlaceStore.get(this);
        listJs = asset("list.js");
        detailsJs = asset("details.js");

        web = findViewById(R.id.web);
        status = findViewById(R.id.status);
        startBtn = findViewById(R.id.start);
        resultsBtn = findViewById(R.id.results);
        detailedBox = findViewById(R.id.detailed);
        maxEdit = findViewById(R.id.max);
        loading = findViewById(R.id.loading);

        WebSettings s = web.getSettings();
        s.setJavaScriptEnabled(true);
        s.setDomStorageEnabled(true);
        s.setDatabaseEnabled(true);
        s.setUseWideViewPort(true);
        s.setLoadWithOverviewMode(true);
        s.setBuiltInZoomControls(true);
        s.setDisplayZoomControls(false);
        s.setMediaPlaybackRequiresUserGesture(true);
        // The desktop Maps page has the results list this app reads.
        s.setUserAgentString(desktopUserAgent(s.getUserAgentString()));
        CookieManager.getInstance().setAcceptCookie(true);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, true);

        web.addJavascriptInterface(new Bridge(), "Android");
        web.setWebChromeClient(new WebChromeClient());
        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest req) {
                Uri u = req.getUrl();
                String scheme = u.getScheme() == null ? "" : u.getScheme();
                String host = u.getHost() == null ? "" : u.getHost();
                if (scheme.startsWith("http") && (host.contains("google.") || host.endsWith("gstatic.com")
                        || host.endsWith("googleusercontent.com"))) {
                    return false;
                }
                if (scheme.startsWith("http") && phase == Phase.IDLE) {
                    // A business website or other link: open it in the phone's browser.
                    try { startActivity(new Intent(Intent.ACTION_VIEW, u)); } catch (Exception ignored) { }
                }
                return true; // block intent:// app redirects and anything else
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                loading.setVisibility(View.VISIBLE);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                loading.setVisibility(View.GONE);
                if (phase == Phase.DETAILS && currentToken != null && !currentInjected
                        && url != null && url.contains("/maps/place/")) {
                    currentInjected = true;
                    view.evaluateJavascript(detailsJs + "\n;__gmxDetails(" + JSONObject.quote(currentToken) + ");", null);
                }
            }
        });

        startBtn.setOnClickListener(v -> {
            if (phase == Phase.IDLE) start(); else stop();
        });
        resultsBtn.setOnClickListener(v -> startActivity(new Intent(this, ResultsActivity.class)));

        if (savedInstanceState != null) web.restoreState(savedInstanceState);
        else web.loadUrl(HOME);
        refreshCount();
    }

    @Override
    protected void onResume() {
        super.onResume();
        refreshCount();
    }

    @Override
    protected void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);
        web.saveState(out);
    }

    @Override
    public void onBackPressed() {
        if (phase != Phase.IDLE) {
            Toast.makeText(this, "Tap Stop first", Toast.LENGTH_SHORT).show();
        } else if (web.canGoBack()) {
            web.goBack();
        } else {
            super.onBackPressed();
        }
    }

    @Override
    protected void onDestroy() {
        ui.removeCallbacksAndMessages(null);
        store.save();
        web.destroy();
        super.onDestroy();
    }

    // ---------- run control ----------

    private void start() {
        hideKeyboard();
        int max = 100;
        try { max = Math.max(1, Integer.parseInt(maxEdit.getText().toString().trim())); } catch (Exception ignored) { }
        maxEdit.setText(String.valueOf(max));
        wantDetails = detailedBox.isChecked();
        stopRequested = false;
        runIds.clear();
        queue.clear();
        detailDone = 0;
        phonesFound = 0;
        phase = Phase.LIST;
        setRunningUi(true);
        setStatus("Reading the results list…");
        web.evaluateJavascript(listJs + "\n;window.__gmxStop=false;__gmxList({max:" + max + "});", null);
    }

    private void stop() {
        stopRequested = true;
        setStatus("Stopping…");
        if (phase == Phase.LIST) {
            web.evaluateJavascript("window.__gmxStop=true;", null);
        } else if (phase == Phase.DETAILS) {
            queue.clear();
            nextDetail();
        }
    }

    private void listFinished(int count, String reason, String url) {
        if (phase != Phase.LIST) return;
        if ("nolist".equals(reason)) {
            if (url != null && url.contains("/maps/place/")) {
                // A single place is open: save just this one.
                String id = placeId(url);
                try {
                    JSONObject p = new JSONObject();
                    p.put("id", id);
                    p.put("name", "");
                    p.put("url", url.split("\\?")[0]);
                    p.put("query", "");
                    p.put("scrapedAt", System.currentTimeMillis());
                    store.mergeCard(p);
                } catch (Exception ignored) { }
                runIds.add(id);
                wantDetails = true;
                returnUrl = null;
                startDetails();
                return;
            }
            finish("Search for businesses first, e.g. \"plumbers in Visakhapatnam\".");
            return;
        }
        store.save();
        refreshCount();
        returnUrl = url;
        if (!wantDetails || stopRequested || runIds.isEmpty()) {
            String why = stopRequested ? "Stopped" : "Done";
            finish(why + ": " + count + " places from the list" + (phonesFound > 0 ? ", " + phonesFound + " with phone" : "") + ".");
            return;
        }
        startDetails();
    }

    private void startDetails() {
        for (String id : runIds) {
            JSONObject p = store.find(id);
            if (p != null && !p.optBoolean("detailed")) queue.add(id);
        }
        detailTotal = queue.size();
        detailDone = 0;
        if (detailTotal == 0) {
            finish("Done: all " + runIds.size() + " places already had full details.");
            return;
        }
        phase = Phase.DETAILS;
        nextDetail();
    }

    private void nextDetail() {
        ui.removeCallbacks(detailTimeout);
        currentToken = null;
        if (stopRequested || queue.isEmpty()) {
            store.save();
            String msg = (stopRequested ? "Stopped" : "Done") + ": full details for " + detailDone + " of " + detailTotal + " places.";
            if (returnUrl != null) web.loadUrl(returnUrl);
            finish(msg);
            return;
        }
        currentId = queue.poll();
        JSONObject p = store.find(currentId);
        if (p == null) { nextDetail(); return; }
        currentToken = currentId + "|" + System.nanoTime();
        currentInjected = false;
        String name = p.optString("name");
        setStatus("Opening " + (detailDone + 1) + " of " + detailTotal + (name.isEmpty() ? "" : ": " + name));
        String url = p.optString("url");
        web.loadUrl(url + (url.contains("?") ? "&" : "?") + "hl=en");
        ui.postDelayed(detailTimeout, DETAIL_TIMEOUT_MS);
    }

    private void detailsReceived(String token, String json) {
        if (phase != Phase.DETAILS || token == null || !token.equals(currentToken)) return;
        ui.removeCallbacks(detailTimeout);
        if (json != null && !json.isEmpty()) {
            try {
                JSONObject d = new JSONObject(json);
                JSONObject p = store.find(currentId);
                if (p != null && p.optString("name").isEmpty() && d.has("name")) p.put("name", d.getString("name"));
                store.mergeDetails(currentId, d);
            } catch (Exception ignored) { }
        }
        detailDone++;
        if (detailDone % 5 == 0) store.save();
        refreshCount();
        currentToken = null;
        // Small random pause between places so Google isn't hit too fast.
        ui.postDelayed(this::nextDetail, 700 + random.nextInt(800));
    }

    private void finish(String msg) {
        phase = Phase.IDLE;
        currentToken = null;
        ui.removeCallbacks(detailTimeout);
        store.save();
        setRunningUi(false);
        setStatus(msg + " Tap Results to export.");
        refreshCount();
    }

    // ---------- JS bridge (called on a background thread) ----------

    private final class Bridge {
        @JavascriptInterface
        public void onCards(String json) {
            ui.post(() -> {
                if (phase != Phase.LIST) return;
                try {
                    JSONArray arr = new JSONArray(json);
                    for (int i = 0; i < arr.length(); i++) {
                        JSONObject c = arr.getJSONObject(i);
                        store.mergeCard(c);
                        runIds.add(c.optString("id"));
                        if (!c.optString("phone").isEmpty()) phonesFound++;
                        if (query.isEmpty() || !query.equals(c.optString("query"))) query = c.optString("query");
                    }
                } catch (Exception ignored) { }
                setStatus("Reading the list: " + runIds.size() + " places" + (query.isEmpty() ? "" : " · \"" + query + "\""));
                refreshCount();
            });
        }

        @JavascriptInterface
        public void onListDone(int count, String reason, String url) {
            ui.post(() -> listFinished(count, reason, url));
        }

        @JavascriptInterface
        public void onDetails(String token, String json) {
            ui.post(() -> detailsReceived(token, json));
        }
    }

    // ---------- helpers ----------

    private void setRunningUi(boolean running) {
        startBtn.setText(running ? "Stop" : "Start");
        startBtn.setBackgroundResource(running ? R.drawable.btn_stop : R.drawable.btn_primary);
        detailedBox.setEnabled(!running);
        maxEdit.setEnabled(!running);
        resultsBtn.setEnabled(!running);
        if (running) getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        else getWindow().clearFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
    }

    private void setStatus(String s) {
        status.setText(s);
    }

    private void refreshCount() {
        resultsBtn.setText("Results (" + store.size() + ")");
    }

    private void hideKeyboard() {
        InputMethodManager imm = (InputMethodManager) getSystemService(INPUT_METHOD_SERVICE);
        if (imm != null) imm.hideSoftInputFromWindow(maxEdit.getWindowToken(), 0);
        maxEdit.clearFocus();
    }

    private static String placeId(String url) {
        Matcher m = Pattern.compile("!1s(0x[0-9a-f]+:0x[0-9a-f]+)", Pattern.CASE_INSENSITIVE).matcher(url);
        return m.find() ? m.group(1) : url.split("\\?")[0];
    }

    static String desktopUserAgent(String webViewUa) {
        String chrome = "Chrome/131.0.0.0";
        Matcher m = Pattern.compile("Chrome/[\\d.]+").matcher(webViewUa == null ? "" : webViewUa);
        if (m.find()) chrome = m.group();
        return "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) " + chrome + " Safari/537.36";
    }

    private String asset(String name) {
        try (InputStream in = getAssets().open(name)) {
            ByteArrayOutputStream out = new ByteArrayOutputStream();
            byte[] buf = new byte[8192];
            int n;
            while ((n = in.read(buf)) > 0) out.write(buf, 0, n);
            return out.toString(StandardCharsets.UTF_8.name());
        } catch (Exception e) {
            return "";
        }
    }
}
