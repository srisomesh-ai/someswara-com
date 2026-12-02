package com.someswara.hirefinder;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.content.ClipData;
import android.content.ClipboardManager;
import android.content.ContentResolver;
import android.content.ContentValues;
import android.content.Intent;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.os.Looper;
import android.provider.MediaStore;
import android.webkit.JavascriptInterface;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceRequest;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

import org.json.JSONObject;

import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;
import java.nio.charset.StandardCharsets;

public class MainActivity extends Activity {
    private static final int PICK_FILE = 41;

    private WebView web;
    private final Handler ui = new Handler(Looper.getMainLooper());
    private String pendingShare = "";
    private ValueCallback<Uri[]> fileCallback;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        web = new WebView(this);
        web.setFitsSystemWindows(true);
        setContentView(web);
        web.getSettings().setJavaScriptEnabled(true);
        web.getSettings().setDomStorageEnabled(true);
        web.getSettings().setAllowFileAccess(true);
        web.addJavascriptInterface(new Bridge(), "App");
        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest req) {
                openExternal(req.getUrl());
                return true;
            }
        });
        web.setWebChromeClient(new WebChromeClient() {
            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                if (fileCallback != null) fileCallback.onReceiveValue(null);
                fileCallback = callback;
                Intent pick = new Intent(Intent.ACTION_GET_CONTENT);
                pick.addCategory(Intent.CATEGORY_OPENABLE);
                pick.setType("*/*");
                try {
                    startActivityForResult(Intent.createChooser(pick, "Choose Connections.csv"), PICK_FILE);
                } catch (Exception e) {
                    fileCallback = null;
                    return false;
                }
                return true;
            }
        });
        takeShare(getIntent());
        web.loadUrl("file:///android_asset/app.html");
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        if (takeShare(intent)) web.evaluateJavascript("window.onShareWaiting && onShareWaiting()", null);
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        if (requestCode == PICK_FILE && fileCallback != null) {
            Uri uri = (resultCode == RESULT_OK && data != null) ? data.getData() : null;
            fileCallback.onReceiveValue(uri == null ? null : new Uri[]{uri});
            fileCallback = null;
            return;
        }
        super.onActivityResult(requestCode, resultCode, data);
    }

    @Override
    protected void onResume() {
        super.onResume();
        if (web != null) web.evaluateJavascript("window.reloadData && reloadData()", null);
    }

    @Override
    public void onBackPressed() {
        web.evaluateJavascript("window.goBack ? goBack() : false", v -> {
            if (!"true".equals(v)) MainActivity.super.onBackPressed();
        });
    }

    @Override
    protected void onDestroy() {
        web.destroy();
        super.onDestroy();
    }

    private boolean takeShare(Intent intent) {
        if (intent == null || !Intent.ACTION_SEND.equals(intent.getAction())) return false;
        String text = intent.getStringExtra(Intent.EXTRA_TEXT);
        String subject = intent.getStringExtra(Intent.EXTRA_SUBJECT);
        if (text == null) return false;
        try {
            JSONObject o = new JSONObject();
            o.put("text", text);
            o.put("subject", subject == null ? "" : subject);
            pendingShare = o.toString();
        } catch (Exception e) {
            return false;
        }
        intent.setAction(Intent.ACTION_MAIN); // don't re-import on rotation
        return true;
    }

    private void openExternal(Uri uri) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, uri));
        } catch (Exception e) {
            toast("No app can open this link");
        }
    }

    private void toast(String s) {
        Toast.makeText(this, s, Toast.LENGTH_SHORT).show();
    }

    private File writeCache(String name, byte[] content) throws Exception {
        File dir = new File(getCacheDir(), "exports");
        //noinspection ResultOfMethodCallIgnored
        dir.mkdirs();
        File f = new File(dir, name);
        try (FileOutputStream out = new FileOutputStream(f)) {
            out.write(content);
        }
        return f;
    }

    private void shareBytes(String name, String mime, byte[] content) {
        try {
            File f = writeCache(name, content);
            Uri uri = ExportProvider.uriFor(this, f);
            Intent send = new Intent(Intent.ACTION_SEND);
            send.setType(mime);
            send.putExtra(Intent.EXTRA_STREAM, uri);
            send.putExtra(Intent.EXTRA_SUBJECT, name);
            send.setClipData(ClipData.newRawUri(name, uri));
            send.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
            startActivity(Intent.createChooser(send, "Share " + name));
        } catch (Exception e) {
            toast("Could not share: " + e.getMessage());
        }
    }

    private void saveBytes(String name, String mime, byte[] content) {
        if (Build.VERSION.SDK_INT < 29) {
            shareBytes(name, mime, content);
            return;
        }
        try {
            ContentResolver cr = getContentResolver();
            ContentValues v = new ContentValues();
            v.put(MediaStore.Downloads.DISPLAY_NAME, name);
            v.put(MediaStore.Downloads.MIME_TYPE, mime);
            v.put(MediaStore.Downloads.RELATIVE_PATH, Environment.DIRECTORY_DOWNLOADS);
            Uri uri = cr.insert(MediaStore.Downloads.EXTERNAL_CONTENT_URI, v);
            if (uri == null) throw new IllegalStateException("no file");
            try (OutputStream out = cr.openOutputStream(uri)) {
                if (out == null) throw new IllegalStateException("no stream");
                out.write(content);
            }
            toast("Saved to Downloads/" + name);
        } catch (Exception e) {
            toast("Could not save: " + e.getMessage());
        }
    }

    private final class Bridge {
        @JavascriptInterface
        public String load() {
            return CandidateStore.read(MainActivity.this);
        }

        @JavascriptInterface
        public void store(String json) {
            CandidateStore.write(MainActivity.this, json);
        }

        /** Opens LinkedIn or Google inside the app, with the Save button. */
        @JavascriptInterface
        public void browse(String url) {
            ui.post(() -> {
                Intent i = new Intent(MainActivity.this, BrowserActivity.class);
                i.putExtra(BrowserActivity.EXTRA_URL, url);
                startActivity(i);
            });
        }

        @JavascriptInterface
        public void saveBase64(String name, String mime, String b64) {
            ui.post(() -> saveBytes(name, mime, android.util.Base64.decode(b64, android.util.Base64.DEFAULT)));
        }

        @JavascriptInterface
        public void shareBase64(String name, String mime, String b64) {
            ui.post(() -> shareBytes(name, mime, android.util.Base64.decode(b64, android.util.Base64.DEFAULT)));
        }

        @JavascriptInterface
        public void syncAll(String sheetUrl, String peopleJson) {
            try {
                SheetSync.send(sheetUrl, new org.json.JSONArray(peopleJson), (ok, msg) -> ui.post(() -> MainActivity.this.toast(msg)));
            } catch (Exception e) {
                ui.post(() -> MainActivity.this.toast("Could not send: " + e.getMessage()));
            }
        }

        @JavascriptInterface
        public String takeShared() {
            String s = pendingShare;
            pendingShare = "";
            return s;
        }

        @JavascriptInterface
        public void open(String url) {
            ui.post(() -> openExternal(Uri.parse(url)));
        }

        @JavascriptInterface
        public void shareText(String text) {
            ui.post(() -> {
                Intent send = new Intent(Intent.ACTION_SEND);
                send.setType("text/plain");
                send.putExtra(Intent.EXTRA_TEXT, text);
                startActivity(Intent.createChooser(send, "Share"));
            });
        }

        @JavascriptInterface
        public void shareFile(String name, String mime, String content) {
            ui.post(() -> shareBytes(name, mime, content.getBytes(StandardCharsets.UTF_8)));
        }

        @JavascriptInterface
        public void saveFile(String name, String mime, String content) {
            ui.post(() -> saveBytes(name, mime, content.getBytes(StandardCharsets.UTF_8)));
        }

        @JavascriptInterface
        public void copy(String text, String message) {
            ui.post(() -> {
                ClipboardManager cm = (ClipboardManager) getSystemService(CLIPBOARD_SERVICE);
                if (cm != null) cm.setPrimaryClip(ClipData.newPlainText("text", text));
                toast(message);
            });
        }

        @JavascriptInterface
        public void toast(String message) {
            ui.post(() -> MainActivity.this.toast(message));
        }
    }
}
