package com.someswara.mapsextractor;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.content.SharedPreferences;
import android.text.InputType;
import android.widget.LinearLayout;
import android.widget.ScrollView;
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
import java.net.URLEncoder;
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
    private Button startBtn, resultsBtn, cityBtn;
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

    // City run: many searches one after another, saved so it can resume.
    static final String[] CATEGORIES = {
        "electrician", "plumber", "carpenter", "painter", "AC repair", "RO water purifier service",
        "washing machine repair", "refrigerator repair", "CCTV installation", "interior designer",
        "home cleaning service", "pest control", "packers and movers", "water tank cleaning",
        "beauty parlour", "unisex salon", "makeup artist", "mehendi artist", "tailor",
        "home nursing service", "physiotherapy clinic", "diagnostic centre", "clinic",
        "apartment complex", "hostel", "PG accommodation", "old age home",
        "tours and travels", "car rental", "taxi service", "bus operator", "ambulance service",
        "driving school", "school", "transport company", "logistics company", "JCB rental",
        "crane service", "water tanker supply", "construction company", "building material supplier",
        "courier service", "two wheeler showroom", "car showroom", "car service centre",
        "used car dealer", "vehicle insurance agent"};
    private static final long SEARCH_TIMEOUT_MS = 240000;
    private SharedPreferences prefs;
    private boolean batch, listInjectPending;
    private final List<String> batchQ = new ArrayList<>();
    private int batchIdx;
    private final Runnable batchNext = this::startBatchSearch;
    private final Runnable searchTimeout = () -> {
        if (batch && phase == Phase.LIST) {
            web.evaluateJavascript("window.__gmxStop=true;", null);
            listFinished(runIds.size(), "timeout", null);
        }
    };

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
        cityBtn = findViewById(R.id.city);
        prefs = getSharedPreferences("cityrun", MODE_PRIVATE);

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
                if (batch && phase == Phase.LIST && listInjectPending && url != null && url.contains("/maps/")) {
                    listInjectPending = false;
                    // Wait for the results (or a single place) to render, then read the list.
                    view.evaluateJavascript(listJs + "\n;window.__gmxStop=false;(function w(n){"
                            + "if(document.querySelector('a.hfpxzc')||location.href.indexOf('/maps/place/')>=0||n>=60){setTimeout(function(){__gmxList({max:" + maxValue() + "});},3000);}"
                            + "else setTimeout(function(){w(n+1);},500);})(0);", null);
                }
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
        cityBtn.setOnClickListener(v -> showCityDialog());
        loadBatch();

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
        if (batch && phase == Phase.IDLE) { ui.removeCallbacks(batchNext); finish("Paused."); return; }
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
        ui.removeCallbacks(searchTimeout);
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
            if (returnUrl != null && !batch) web.loadUrl(returnUrl);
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
        ui.removeCallbacks(searchTimeout);
        store.save();
        if (batch) {
            if (!stopRequested) {
                batchIdx++;
                saveBatch();
                refreshCount();
                if (batchIdx < batchQ.size()) {
                    setStatus("City run " + batchIdx + "/" + batchQ.size() + " done · " + store.phoneCount() + " phones. Next search…");
                    ui.postDelayed(batchNext, 2500 + random.nextInt(2000));
                    return;
                }
                batch = false;
                setRunningUi(false);
                setStatus("City run finished: " + batchQ.size() + " searches, " + store.phoneCount() + " phones. Tap Results to export.");
                clearBatch();
                return;
            }
            batch = false;
            setRunningUi(false);
            setStatus("City run paused at " + batchIdx + "/" + batchQ.size() + ". Tap City run → Resume to continue.");
            refreshCount();
            return;
        }
        setRunningUi(false);
        setStatus(msg + " Tap Results to export.");
        refreshCount();
    }

    // ---------- city run ----------

    private int maxValue() {
        try { return Math.max(1, Integer.parseInt(maxEdit.getText().toString().trim())); } catch (Exception e) { return 100; }
    }

    private void showCityDialog() {
        int pad = (int) (16 * getResources().getDisplayMetrics().density);
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setPadding(pad, pad / 2, pad, 0);
        EditText city = field(box, "City, e.g. Hyderabad", prefs.getString("last_city", ""), false);
        TextView l1 = new TextView(this);
        l1.setText("Areas (one per line, optional). Bigger cities give more results with areas.");
        box.addView(l1);
        EditText areas = field(box, "Ameerpet\nKukatpally\nSecunderabad", prefs.getString("last_areas", ""), true);
        TextView l2 = new TextView(this);
        l2.setText("Business types (one per line)");
        box.addView(l2);
        EditText cats = field(box, "", prefs.getString("last_cats", String.join("\n", CATEGORIES)), true);
        cats.setMaxLines(8);
        ScrollView sv = new ScrollView(this);
        sv.addView(box);
        AlertDialog.Builder b = new AlertDialog.Builder(this)
                .setTitle("City run")
                .setView(sv)
                .setPositiveButton("Start new", (d, w) -> {
                    String c = city.getText().toString().trim();
                    List<String> as = lines(areas.getText().toString());
                    List<String> cs = lines(cats.getText().toString());
                    if (c.isEmpty() || cs.isEmpty()) { Toast.makeText(this, "Enter a city and at least one business type", Toast.LENGTH_LONG).show(); return; }
                    prefs.edit().putString("last_city", c).putString("last_areas", areas.getText().toString())
                            .putString("last_cats", cats.getText().toString()).apply();
                    batchQ.clear();
                    for (String cat : cs) {
                        if (as.isEmpty()) batchQ.add(cat + " in " + c);
                        else for (String a : as) batchQ.add(cat + " near " + a + (a.toLowerCase().contains(c.toLowerCase()) ? "" : " " + c));
                    }
                    batchIdx = 0;
                    saveBatch();
                    startBatch();
                })
                .setNegativeButton("Cancel", null);
        if (!batchQ.isEmpty() && batchIdx < batchQ.size()) {
            b.setNeutralButton("Resume " + batchIdx + "/" + batchQ.size(), (d, w) -> startBatch());
        }
        b.show();
    }

    private EditText field(LinearLayout box, String hint, String value, boolean multi) {
        EditText e = new EditText(this);
        e.setHint(hint);
        e.setText(value);
        if (multi) {
            e.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_MULTI_LINE);
            e.setMinLines(3);
            e.setMaxLines(6);
        } else {
            e.setInputType(InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_CAP_WORDS);
            e.setSingleLine(true);
        }
        box.addView(e);
        return e;
    }

    private static List<String> lines(String s) {
        List<String> out = new ArrayList<>();
        for (String l : s.split("[\\n,]")) { l = l.trim(); if (!l.isEmpty() && !out.contains(l)) out.add(l); }
        return out;
    }

    private void startBatch() {
        hideKeyboard();
        batch = true;
        stopRequested = false;
        setRunningUi(true);
        startBatchSearch();
    }

    private void startBatchSearch() {
        if (!batch) return;
        if (stopRequested || batchIdx >= batchQ.size()) { finish(stopRequested ? "Paused." : "Done."); return; }
        String q = batchQ.get(batchIdx);
        runIds.clear();
        queue.clear();
        detailDone = 0;
        phonesFound = 0;
        wantDetails = detailedBox.isChecked();
        phase = Phase.LIST;
        listInjectPending = true;
        setStatus("Search " + (batchIdx + 1) + "/" + batchQ.size() + ": " + q + " · " + store.phoneCount() + " phones");
        String enc;
        try { enc = URLEncoder.encode(q, "UTF-8").replace("+", "%20"); } catch (Exception e) { enc = q; }
        web.loadUrl("https://www.google.com/maps/search/" + enc + "?hl=en");
        ui.postDelayed(searchTimeout, SEARCH_TIMEOUT_MS);
    }

    private void saveBatch() {
        prefs.edit().putString("batch_q", new JSONArray(batchQ).toString()).putInt("batch_idx", batchIdx).apply();
    }

    private void loadBatch() {
        batchQ.clear();
        try {
            JSONArray a = new JSONArray(prefs.getString("batch_q", "[]"));
            for (int i = 0; i < a.length(); i++) batchQ.add(a.getString(i));
        } catch (Exception ignored) { }
        batchIdx = prefs.getInt("batch_idx", 0);
        if (!batchQ.isEmpty() && batchIdx < batchQ.size()) {
            setStatus("Unfinished city run (" + batchIdx + "/" + batchQ.size() + "). Tap City run → Resume.");
        }
    }

    private void clearBatch() {
        prefs.edit().remove("batch_q").remove("batch_idx").apply();
        batchQ.clear();
        batchIdx = 0;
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
        cityBtn.setEnabled(!running);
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
