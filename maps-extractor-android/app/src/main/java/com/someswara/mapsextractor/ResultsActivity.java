package com.someswara.mapsextractor;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.AlertDialog;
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
import android.webkit.WebResourceRequest;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Toast;

import java.io.File;
import java.io.FileOutputStream;
import java.io.OutputStream;
import java.nio.charset.StandardCharsets;

public class ResultsActivity extends Activity {
    private WebView web;
    private PlaceStore store;
    private final Handler ui = new Handler(Looper.getMainLooper());

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        store = PlaceStore.get(this);
        web = new WebView(this);
        web.setFitsSystemWindows(true);
        setContentView(web);
        web.getSettings().setJavaScriptEnabled(true);
        web.addJavascriptInterface(new Bridge(), "App");
        web.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest req) {
                try { startActivity(new Intent(Intent.ACTION_VIEW, req.getUrl())); } catch (Exception ignored) { }
                return true;
            }
        });
        web.loadUrl("file:///android_asset/results.html");
    }

    @Override
    protected void onDestroy() {
        web.destroy();
        super.onDestroy();
    }

    private void toast(String s) {
        Toast.makeText(this, s, Toast.LENGTH_SHORT).show();
    }

    private File writeCache(String name, String content) throws Exception {
        File dir = new File(getCacheDir(), "exports");
        //noinspection ResultOfMethodCallIgnored
        dir.mkdirs();
        File f = new File(dir, name);
        try (FileOutputStream out = new FileOutputStream(f)) {
            out.write(content.getBytes(StandardCharsets.UTF_8));
        }
        return f;
    }

    private final class Bridge {
        @JavascriptInterface
        public String getPlaces() {
            return store.toJson();
        }

        /** Opens Android's share sheet (WhatsApp, Gmail, Drive, Contacts for .vcf…). */
        @JavascriptInterface
        public void share(String name, String mime, String content) {
            ui.post(() -> {
                try {
                    File f = writeCache(name, content);
                    Uri uri = ExportProvider.uriFor(ResultsActivity.this, f);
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
            });
        }

        /** Opens a .vcf directly so the Contacts app offers to import it. */
        @JavascriptInterface
        public void openFile(String name, String mime, String content) {
            ui.post(() -> {
                try {
                    File f = writeCache(name, content);
                    Uri uri = ExportProvider.uriFor(ResultsActivity.this, f);
                    Intent view = new Intent(Intent.ACTION_VIEW);
                    view.setDataAndType(uri, mime);
                    view.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);
                    startActivity(Intent.createChooser(view, "Open with"));
                } catch (Exception e) {
                    toast("No app can open this file. Use Share instead.");
                }
            });
        }

        /** Saves into the phone's Downloads folder. */
        @JavascriptInterface
        public void save(String name, String mime, String content) {
            ui.post(() -> {
                if (Build.VERSION.SDK_INT < 29) {
                    toast("Saving needs Android 10+. Opening Share instead.");
                    share(name, mime, content);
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
                        out.write(content.getBytes(StandardCharsets.UTF_8));
                    }
                    toast("Saved to Downloads/" + name);
                } catch (Exception e) {
                    toast("Could not save: " + e.getMessage());
                }
            });
        }

        @JavascriptInterface
        public void copy(String text, String message) {
            ui.post(() -> {
                ClipboardManager cm = (ClipboardManager) getSystemService(CLIPBOARD_SERVICE);
                if (cm != null) cm.setPrimaryClip(ClipData.newPlainText("phones", text));
                toast(message);
            });
        }

        @JavascriptInterface
        public void clearAll() {
            ui.post(() -> new AlertDialog.Builder(ResultsActivity.this)
                    .setTitle("Delete all places?")
                    .setMessage("This removes all " + store.size() + " saved places from the app.")
                    .setNegativeButton("Cancel", null)
                    .setPositiveButton("Delete", (d, w) -> {
                        store.clear();
                        web.evaluateJavascript("refresh()", null);
                        toast("Cleared");
                    })
                    .show());
        }

        @JavascriptInterface
        public void close() {
            ui.post(ResultsActivity.this::finish);
        }
    }
}
