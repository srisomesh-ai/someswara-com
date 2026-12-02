package com.someswara.hirefinder;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.AlertDialog;
import android.content.Intent;
import android.graphics.Bitmap;
import android.graphics.Color;
import android.graphics.Typeface;
import android.graphics.drawable.GradientDrawable;
import android.net.Uri;
import android.os.Bundle;
import android.text.InputType;
import android.util.TypedValue;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.CookieManager;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.EditText;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.ScrollView;
import android.widget.TextView;
import android.widget.Toast;

import org.json.JSONArray;
import org.json.JSONObject;
import org.json.JSONTokener;

import java.io.ByteArrayOutputStream;
import java.io.InputStream;
import java.nio.charset.StandardCharsets;

/** LinkedIn (or Google) inside the app, with a Save button for the page on screen. */
public class BrowserActivity extends Activity {
    static final String EXTRA_URL = "url";
    private static final int ACCENT = 0xFF0A665E;

    private WebView web;
    private TextView titleView;
    private Button countBtn;
    private ProgressBar progress;
    private String captureJs;

    private int dp(int v) {
        return (int) TypedValue.applyDimension(TypedValue.COMPLEX_UNIT_DIP, v, getResources().getDisplayMetrics());
    }

    private GradientDrawable pill(int fill, int stroke) {
        GradientDrawable g = new GradientDrawable();
        g.setColor(fill);
        g.setCornerRadius(dp(22));
        if (stroke != 0) g.setStroke(dp(1), stroke);
        return g;
    }

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        captureJs = asset("capture.js");

        LinearLayout root = new LinearLayout(this);
        root.setOrientation(LinearLayout.VERTICAL);
        root.setFitsSystemWindows(true);
        root.setBackgroundColor(Color.WHITE);

        titleView = new TextView(this);
        titleView.setSingleLine(true);
        titleView.setTextSize(13);
        titleView.setTextColor(0xFF5D6B68);
        titleView.setPadding(dp(14), dp(8), dp(14), dp(6));
        root.addView(titleView);

        progress = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progress.setIndeterminate(true);
        root.addView(progress, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(3)));

        web = new WebView(this);
        root.addView(web, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, 0, 1f));

        LinearLayout bar = new LinearLayout(this);
        bar.setOrientation(LinearLayout.HORIZONTAL);
        bar.setGravity(Gravity.CENTER_VERTICAL);
        bar.setPadding(dp(10), dp(8), dp(10), dp(8));
        bar.setBackgroundColor(Color.WHITE);

        Button back = new Button(this);
        back.setText("‹");
        back.setTextSize(24);
        back.setTextColor(ACCENT);
        back.setBackground(pill(Color.WHITE, 0xFFD9E2E0));
        back.setOnClickListener(v -> { if (web.canGoBack()) web.goBack(); });
        bar.addView(back, new LinearLayout.LayoutParams(dp(52), dp(46)));

        Button save = new Button(this);
        save.setText("Save this person");
        save.setAllCaps(false);
        save.setTextSize(16);
        save.setTypeface(Typeface.DEFAULT_BOLD);
        save.setTextColor(Color.WHITE);
        save.setBackground(pill(ACCENT, 0));
        save.setOnClickListener(v -> capture());
        LinearLayout.LayoutParams sp = new LinearLayout.LayoutParams(0, dp(46), 1f);
        sp.setMargins(dp(8), 0, dp(8), 0);
        bar.addView(save, sp);

        countBtn = new Button(this);
        countBtn.setAllCaps(false);
        countBtn.setTextSize(14);
        countBtn.setTextColor(ACCENT);
        countBtn.setBackground(pill(Color.WHITE, 0xFFD9E2E0));
        countBtn.setPadding(dp(12), 0, dp(12), 0);
        countBtn.setOnClickListener(v -> finish());
        bar.addView(countBtn, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.WRAP_CONTENT, dp(46)));

        View line = new View(this);
        line.setBackgroundColor(0xFFD9E2E0);
        root.addView(line, new LinearLayout.LayoutParams(ViewGroup.LayoutParams.MATCH_PARENT, dp(1)));
        root.addView(bar);
        setContentView(root);

        web.getSettings().setJavaScriptEnabled(true);
        web.getSettings().setDomStorageEnabled(true);
        CookieManager.getInstance().setAcceptCookie(true);
        CookieManager.getInstance().setAcceptThirdPartyCookies(web, true);
        web.setWebChromeClient(new WebChromeClient());
        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest req) {
                Uri u = req.getUrl();
                String s = u.getScheme() == null ? "" : u.getScheme();
                if (s.equals("http") || s.equals("https")) return false;
                if (s.equals("tel") || s.equals("mailto") || s.equals("whatsapp")) {
                    try { startActivity(new Intent(Intent.ACTION_VIEW, u)); } catch (Exception ignored) { }
                }
                return true; // block intent:// "open in app" redirects
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                progress.setVisibility(View.VISIBLE);
                titleView.setText(url);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                progress.setVisibility(View.INVISIBLE);
                String t = view.getTitle();
                titleView.setText(t == null || t.isEmpty() ? url : t);
            }
        });

        String url = getIntent().getStringExtra(EXTRA_URL);
        if (savedInstanceState != null) web.restoreState(savedInstanceState);
        else web.loadUrl(url == null || url.isEmpty() ? "https://www.linkedin.com/login" : url);
        refreshCount();
    }

    @Override
    protected void onSaveInstanceState(Bundle out) {
        super.onSaveInstanceState(out);
        web.saveState(out);
    }

    @Override
    public void onBackPressed() {
        if (web.canGoBack()) web.goBack(); else super.onBackPressed();
    }

    @Override
    protected void onDestroy() {
        web.destroy();
        super.onDestroy();
    }

    private void refreshCount() {
        countBtn.setText("List (" + CandidateStore.count(this) + ")");
    }

    private void capture() {
        web.evaluateJavascript(captureJs, value -> {
            try {
                String json = (String) new JSONTokener(value).nextValue(); // the script returns a JSON string
                showConfirm(new JSONObject(json));
            } catch (Exception e) {
                Toast.makeText(this, "Open a profile or a post first", Toast.LENGTH_SHORT).show();
            }
        });
    }

    private EditText field(LinearLayout box, String label, String value, int inputType, int lines) {
        TextView l = new TextView(this);
        l.setText(label);
        l.setTextSize(12);
        l.setTextColor(0xFF5D6B68);
        l.setPadding(0, dp(8), 0, dp(2));
        box.addView(l);
        EditText e = new EditText(this);
        e.setText(value);
        e.setInputType(inputType | (lines > 1 ? InputType.TYPE_TEXT_FLAG_MULTI_LINE : 0));
        e.setTextSize(15);
        if (lines > 1) {
            e.setMinLines(2);
            e.setMaxLines(lines);
            e.setGravity(Gravity.TOP);
        }
        box.addView(e);
        return e;
    }

    private void showConfirm(JSONObject c) {
        JSONObject settings = CandidateStore.load(this).optJSONObject("settings");
        if (settings == null) settings = new JSONObject();
        final JSONObject st = settings;

        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setPadding(dp(20), dp(4), dp(20), dp(4));
        int text = InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_CAP_WORDS;
        EditText name = field(box, "Name", c.optString("name"), text, 1);
        EditText headline = field(box, "Headline / current work", c.optString("headline"), InputType.TYPE_CLASS_TEXT, 2);
        EditText loc = field(box, "Location", c.optString("location").isEmpty() ? st.optString("city") : c.optString("location"), text, 1);
        EditText phone = field(box, "Phone (if they shared it)", c.optString("phone"), InputType.TYPE_CLASS_PHONE, 1);
        EditText email = field(box, "Email", c.optString("email"), InputType.TYPE_TEXT_VARIATION_EMAIL_ADDRESS | InputType.TYPE_CLASS_TEXT, 1);
        EditText notes = field(box, "Notes", c.optString("text"), InputType.TYPE_CLASS_TEXT | InputType.TYPE_TEXT_FLAG_CAP_SENTENCES, 4);
        ScrollView scroll = new ScrollView(this);
        scroll.addView(box);

        boolean otw = c.optBoolean("openToWork");
        new AlertDialog.Builder(this)
                .setTitle(otw ? "Save · Open to work" : "Save person")
                .setView(scroll)
                .setNegativeButton("Cancel", null)
                .setPositiveButton("Save", (d, w) -> {
                    try {
                        JSONObject p = new JSONObject();
                        p.put("name", name.getText().toString().trim());
                        p.put("url", c.optString("url"));
                        p.put("headline", headline.getText().toString().trim());
                        p.put("city", loc.getText().toString().trim());
                        p.put("phone", phone.getText().toString().trim());
                        p.put("email", email.getText().toString().trim());
                        p.put("notes", notes.getText().toString().trim());
                        p.put("role", st.optString("role"));
                        p.put("openToWork", otw);
                        p.put("status", "New");
                        p.put("source", "LinkedIn " + c.optString("kind"));
                        p.put("addedBy", st.optString("staff"));
                        p.put("added", System.currentTimeMillis());
                        int r = CandidateStore.upsert(this, p);
                        refreshCount();
                        Toast.makeText(this, (r == 2 ? "Updated " : "Saved ") + p.optString("name"), Toast.LENGTH_SHORT).show();
                        String sheet = st.optString("sheetUrl");
                        if (!sheet.isEmpty()) {
                            SheetSync.send(sheet, new JSONArray().put(p), (ok, msg) -> {
                                if (!ok) runOnUiThread(() -> Toast.makeText(this, msg, Toast.LENGTH_LONG).show());
                            });
                        }
                    } catch (Exception e) {
                        Toast.makeText(this, "Could not save: " + e.getMessage(), Toast.LENGTH_LONG).show();
                    }
                })
                .show();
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
