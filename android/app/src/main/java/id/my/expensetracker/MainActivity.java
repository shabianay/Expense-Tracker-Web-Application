package id.my.expensetracker;

import android.annotation.SuppressLint;
import android.app.Activity;
import android.app.DownloadManager;
import android.content.ActivityNotFoundException;
import android.content.ClipData;
import android.content.ComponentName;
import android.content.Context;
import android.content.Intent;
import android.graphics.Bitmap;
import android.net.ConnectivityManager;
import android.net.NetworkInfo;
import android.net.Uri;
import android.os.Build;
import android.os.Bundle;
import android.os.Environment;
import android.provider.MediaStore;
import android.provider.Settings;
import android.view.Gravity;
import android.view.View;
import android.view.ViewGroup;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.Button;
import android.widget.FrameLayout;
import android.widget.LinearLayout;
import android.widget.ProgressBar;
import android.widget.TextView;
import android.widget.Toast;
import android.window.OnBackInvokedDispatcher;

import androidx.core.content.FileProvider;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;

import org.json.JSONException;
import org.json.JSONObject;

import java.io.File;

/**
 * Membungkus website Expense Tracker (Laravel) dalam WebView.
 * URL diatur lewat APP_URL di gradle.properties.
 */
public class MainActivity extends Activity {

    private static final int BRAND = 0xFF2563EB;

    /**
     * Dipasang di setiap halaman: saat jari menyentuh layar, cek apakah sentuhan ada di
     * elemen yang sedang di-scroll atau elemen "fixed" (modal, keypad, navbar bawah).
     * Kalau ya, tarik-untuk-refresh dimatikan agar tidak bentrok.
     */
    private static final String PULL_GUARD_JS =
            "(function(){if(window.__etPullGuard)return;window.__etPullGuard=1;"
            + "document.addEventListener('touchstart',function(e){var b=false;"
            + "for(var n=e.target;n&&n.nodeType===1;n=n.parentElement){"
            + "if(n.scrollTop>0){b=true;break;}"
            + "var p=getComputedStyle(n).position;if(p==='fixed'||p==='sticky'){b=true;break;}}"
            + "if(window.ETApp)ETApp.setPullBlocked(b);},{capture:true,passive:true});})();";

    private WebView webView;
    private SwipeRefreshLayout swipeRefresh;
    private ProgressBar progressBar;
    private View errorView;
    /** Diisi dari JavaScript (thread lain), dibaca di UI thread. */
    private volatile boolean pullBlockedByPage = false;
    /** Halaman yang tampil benar-benar dari APP_URL; syarat untuk memakai jembatan notifikasi. */
    private volatile boolean trustedPage = false;

    private static final int REQUEST_FILE = 1;
    private ValueCallback<Uri[]> fileCallback;
    private Uri cameraPhoto;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        if (BuildConfig.DEBUG) {
            WebView.setWebContentsDebuggingEnabled(true); // inspect lewat chrome://inspect
        }

        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(0xFFF3F4F6);

        webView = new WebView(this);
        swipeRefresh = new SwipeRefreshLayout(this);
        swipeRefresh.addView(webView, new ViewGroup.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));
        root.addView(swipeRefresh, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        progressBar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progressBar.setMax(100);
        progressBar.setProgressTintList(android.content.res.ColorStateList.valueOf(BRAND));
        FrameLayout.LayoutParams barParams = new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, dp(3), Gravity.TOP);
        root.addView(progressBar, barParams);

        errorView = buildErrorView();
        errorView.setVisibility(View.GONE);
        root.addView(errorView, new FrameLayout.LayoutParams(
                ViewGroup.LayoutParams.MATCH_PARENT, ViewGroup.LayoutParams.MATCH_PARENT));

        setContentView(root);
        setupWebView();
        setupPullToRefresh();
        setupBackNavigation();

        if (savedInstanceState != null) {
            webView.restoreState(savedInstanceState);
        } else {
            Uri deepLink = getIntent() != null ? getIntent().getData() : null;
            webView.loadUrl(deepLink != null && isOwnHost(deepLink) ? deepLink.toString() : BuildConfig.APP_URL);
        }
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void setupWebView() {
        WebSettings s = webView.getSettings();
        s.setJavaScriptEnabled(true);          // Alpine.js, Chart.js
        s.setDomStorageEnabled(true);
        s.setCacheMode(WebSettings.LOAD_DEFAULT); // CSS/JS/font memakai cache HTTP
        s.setLoadWithOverviewMode(true);
        s.setUseWideViewPort(true);
        s.setSupportZoom(false);
        s.setMediaPlaybackRequiresUserGesture(true);
        s.setUserAgentString(s.getUserAgentString() + " ExpenseTrackerApp/" + BuildConfig.VERSION_NAME);

        // Sesi login Laravel disimpan di cookie.
        CookieManager cookies = CookieManager.getInstance();
        cookies.setAcceptCookie(true);
        cookies.setAcceptThirdPartyCookies(webView, false); // CDN tidak butuh cookie

        // Render konten walau belum terlihat: transisi & scroll lebih mulus.
        if (Build.VERSION.SDK_INT >= 23) {
            s.setOffscreenPreRaster(true);
        }
        // Prioritaskan proses renderer WebView selama aplikasi di depan.
        if (Build.VERSION.SDK_INT >= 26) {
            webView.setRendererPriorityPolicy(WebView.RENDERER_PRIORITY_IMPORTANT, true);
        }
        webView.setOverScrollMode(View.OVER_SCROLL_NEVER);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri uri = request.getUrl();
                if (isOwnHost(uri)) return false;   // halaman sendiri: tetap di aplikasi
                openExternally(uri);                // link lain: buka di browser / app lain
                return true;
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                pullBlockedByPage = false;
                trustedPage = isAppOrigin(url);
                updatePullEnabled(url);
                // Saat refresh dari tarikan, spinner sudah tampil: jangan dobel indikator.
                if (!swipeRefresh.isRefreshing()) {
                    progressBar.setVisibility(View.VISIBLE);
                }
            }

            @Override
            public void onPageCommitVisible(WebView view, String url) {
                view.evaluateJavascript(PULL_GUARD_JS, null);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                progressBar.setVisibility(View.GONE);
                swipeRefresh.setRefreshing(false);
                view.evaluateJavascript(PULL_GUARD_JS, null);
                CookieManager.getInstance().flush(); // simpan sesi login
            }

            @Override
            public void doUpdateVisitedHistory(WebView view, String url, boolean isReload) {
                updatePullEnabled(url);
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    swipeRefresh.setRefreshing(false);
                    errorView.setVisibility(View.VISIBLE);
                }
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            // confirm()/alert() memakai dialog bawaan WebView.
            @Override
            public void onProgressChanged(WebView view, int newProgress) {
                progressBar.setProgress(newProgress);
            }

            // <input type="file"> (scan struk): tanpa ini tombolnya tidak bereaksi di WebView.
            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback, FileChooserParams params) {
                return chooseImage(callback);
            }
        });

        // Export CSV: unduh lewat DownloadManager, ikut membawa cookie sesi.
        webView.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> {
            try {
                String fileName = URLUtil.guessFileName(url, contentDisposition, mimeType);
                DownloadManager.Request req = new DownloadManager.Request(Uri.parse(url));
                req.setMimeType(mimeType);
                req.addRequestHeader("Cookie", CookieManager.getInstance().getCookie(url));
                req.addRequestHeader("User-Agent", userAgent);
                req.setTitle(fileName);
                req.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                req.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, fileName);
                DownloadManager dm = (DownloadManager) getSystemService(Context.DOWNLOAD_SERVICE);
                dm.enqueue(req);
                Toast.makeText(this, "Mengunduh " + fileName + "…", Toast.LENGTH_SHORT).show();
            } catch (Exception e) {
                openExternally(Uri.parse(url));
            }
        });
    }

    private void setupPullToRefresh() {
        swipeRefresh.setColorSchemeColors(BRAND);
        swipeRefresh.setOnRefreshListener(() -> {
            errorView.setVisibility(View.GONE);
            webView.reload();
        });
        // Refresh hanya kalau halaman sudah di paling atas dan sentuhan tidak di modal/keypad.
        swipeRefresh.setOnChildScrollUpCallback((parent, child) ->
                webView.getScrollY() > 0 || pullBlockedByPage);
        webView.addJavascriptInterface(new PageBridge(), "ETApp");
    }

    /** Di halaman form (tambah/edit), refresh akan menghapus isian: matikan. */
    private void updatePullEnabled(String url) {
        if (url == null) return;
        String path = Uri.parse(url).getPath();
        boolean isForm = path != null && (path.endsWith("/create") || path.endsWith("/edit"));
        swipeRefresh.setEnabled(!isForm);
    }

    /** Pilih gambar dari galeri, atau foto langsung dengan kamera. */
    private boolean chooseImage(ValueCallback<Uri[]> callback) {
        if (fileCallback != null) fileCallback.onReceiveValue(null);
        fileCallback = callback;

        Intent gallery = new Intent(Intent.ACTION_GET_CONTENT)
                .addCategory(Intent.CATEGORY_OPENABLE)
                .setType("image/*");
        Intent chooser = Intent.createChooser(gallery, "Foto struk");

        cameraPhoto = null;
        File dir = new File(getCacheDir(), "receipts");
        if (dir.isDirectory() || dir.mkdirs()) {
            // Selalu file yang sama: foto struk lama tidak menumpuk di HP.
            File photo = new File(dir, "receipt.jpg");
            photo.delete();
            cameraPhoto = FileProvider.getUriForFile(this, getPackageName() + ".files", photo);
            Intent camera = new Intent(MediaStore.ACTION_IMAGE_CAPTURE)
                    .putExtra(MediaStore.EXTRA_OUTPUT, cameraPhoto)
                    .addFlags(Intent.FLAG_GRANT_WRITE_URI_PERMISSION | Intent.FLAG_GRANT_READ_URI_PERMISSION);
            camera.setClipData(ClipData.newRawUri(null, cameraPhoto));
            if (camera.resolveActivity(getPackageManager()) != null) {
                chooser.putExtra(Intent.EXTRA_INITIAL_INTENTS, new Intent[]{camera});
            }
        }

        try {
            startActivityForResult(chooser, REQUEST_FILE);
            return true;
        } catch (ActivityNotFoundException e) {
            fileCallback = null;
            return false;
        }
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode != REQUEST_FILE || fileCallback == null) return;

        Uri picked = null;
        if (resultCode == RESULT_OK) {
            // Kamera tidak mengembalikan data; fotonya ada di file yang kita sediakan.
            picked = data != null && data.getData() != null ? data.getData() : cameraPhoto;
        }
        fileCallback.onReceiveValue(picked == null ? null : new Uri[]{picked});
        fileCallback = null;
    }

    /** Daftar "Mulai otomatis" Xiaomi; di HP lain, halaman Info aplikasi. */
    private void openAutostartSettings() {
        try {
            startActivity(new Intent().setComponent(new ComponentName("com.miui.securitycenter",
                    "com.miui.permcenter.autostart.AutoStartManagementActivity")));
        } catch (ActivityNotFoundException | SecurityException e) {
            startActivity(new Intent(Settings.ACTION_APPLICATION_DETAILS_SETTINGS,
                    Uri.fromParts("package", getPackageName(), null)));
        }
    }

    private void openNotificationSettings() {
        Intent intent = new Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS);
        if (Build.VERSION.SDK_INT >= 30) {
            intent = new Intent(Settings.ACTION_NOTIFICATION_LISTENER_DETAIL_SETTINGS).putExtra(
                    Settings.EXTRA_NOTIFICATION_LISTENER_COMPONENT_NAME,
                    new ComponentName(this, MoneyNotificationListener.class).flattenToString());
        }
        try {
            startActivity(intent);
        } catch (ActivityNotFoundException e) {
            try {
                startActivity(new Intent(Settings.ACTION_NOTIFICATION_LISTENER_SETTINGS));
            } catch (ActivityNotFoundException e2) {
                Toast.makeText(this, "Buka Pengaturan > Notifikasi > Akses notifikasi", Toast.LENGTH_LONG).show();
            }
        }
    }

    /** Jembatan kecil dari halaman web ke aplikasi. Hanya halaman situs sendiri yang dimuat. */
    private final class PageBridge {
        @JavascriptInterface
        public void setPullBlocked(boolean blocked) {
            pullBlockedByPage = blocked;
        }

        // --- Rekap Notifikasi Uang (resources/views/app/notifications/index.blade.php) ---

        @JavascriptInterface
        public String notificationStatus() throws JSONException {
            JSONObject status = new JSONObject();
            if (!trustedPage) return status.toString();
            NotificationStore store = new NotificationStore(MainActivity.this);
            return status
                    .put("installId", store.installId())
                    .put("deviceName", (Build.MANUFACTURER + " " + Build.MODEL).trim())
                    .put("connected", store.token() != null)
                    .put("userId", store.userId())
                    .put("permission", MoneyNotificationListener.isEnabled(MainActivity.this))
                    .put("running", MoneyNotificationListener.isRunning())
                    .put("pending", store.queue().length())
                    .toString();
        }

        @JavascriptInterface
        public void connectNotifications(String token, int userId) {
            if (!trustedPage || token == null || token.isEmpty()) return;
            new NotificationStore(MainActivity.this).connect(token, userId);
            SendNotificationsJob.schedule(MainActivity.this);
        }

        @JavascriptInterface
        public void disconnectNotifications() {
            if (trustedPage) new NotificationStore(MainActivity.this).disconnect();
        }

        @JavascriptInterface
        public void reconnectNotifications() {
            if (trustedPage) MoneyNotificationListener.reconnect(MainActivity.this);
        }

        @JavascriptInterface
        public void openAutostartSettings() {
            if (trustedPage) runOnUiThread(MainActivity.this::openAutostartSettings);
        }

        @JavascriptInterface
        public void openNotificationSettings() {
            if (trustedPage) runOnUiThread(MainActivity.this::openNotificationSettings);
        }
    }

    private void setupBackNavigation() {
        if (Build.VERSION.SDK_INT >= 33) {
            getOnBackInvokedDispatcher().registerOnBackInvokedCallback(
                    OnBackInvokedDispatcher.PRIORITY_DEFAULT, this::handleBack);
        }
    }

    @SuppressWarnings("deprecation")
    @Override
    public void onBackPressed() {
        handleBack();
    }

    private void handleBack() {
        if (webView.canGoBack()) {
            webView.goBack();
        } else {
            finish();
        }
    }

    @Override
    protected void onNewIntent(Intent intent) {
        super.onNewIntent(intent);
        Uri data = intent.getData();
        if (data != null && isOwnHost(data)) {
            webView.loadUrl(data.toString());
        }
    }

    @Override
    protected void onSaveInstanceState(Bundle outState) {
        super.onSaveInstanceState(outState);
        webView.saveState(outState);
    }

    @Override
    protected void onResume() {
        super.onResume();
        webView.onResume();
        webView.resumeTimers();
        if (new NotificationStore(this).token() != null) MoneyNotificationListener.reconnect(this);
    }

    @Override
    protected void onPause() {
        // Hentikan JS/animasi saat aplikasi di background: hemat baterai & CPU.
        webView.onPause();
        webView.pauseTimers();
        CookieManager.getInstance().flush();
        super.onPause();
    }

    @Override
    protected void onDestroy() {
        if (webView != null) {
            webView.stopLoading();
            ((ViewGroup) webView.getParent()).removeView(webView);
            webView.destroy();
            webView = null;
        }
        super.onDestroy();
    }

    private boolean isOwnHost(Uri uri) {
        String host = uri.getHost();
        if (host == null) return false;
        String app = BuildConfig.APP_HOST;
        return host.equalsIgnoreCase(app)
                || host.toLowerCase().endsWith("." + app.toLowerCase())
                || app.equalsIgnoreCase("www." + host); // www. <-> tanpa www.
    }

    /** Skema, host, dan port sama persis dengan APP_URL. */
    private static boolean isAppOrigin(String url) {
        if (url == null) return false;
        Uri page = Uri.parse(url);
        Uri app = Uri.parse(BuildConfig.APP_URL);
        return app.getScheme().equalsIgnoreCase(page.getScheme())
                && app.getHost().equalsIgnoreCase(page.getHost())
                && app.getPort() == page.getPort();
    }

    private void openExternally(Uri uri) {
        try {
            startActivity(new Intent(Intent.ACTION_VIEW, uri));
        } catch (ActivityNotFoundException e) {
            Toast.makeText(this, "Tidak ada aplikasi untuk membuka link ini", Toast.LENGTH_SHORT).show();
        }
    }

    @SuppressWarnings("deprecation")
    private boolean isOnline() {
        ConnectivityManager cm = (ConnectivityManager) getSystemService(Context.CONNECTIVITY_SERVICE);
        NetworkInfo info = cm != null ? cm.getActiveNetworkInfo() : null;
        return info != null && info.isConnected();
    }

    private View buildErrorView() {
        LinearLayout box = new LinearLayout(this);
        box.setOrientation(LinearLayout.VERTICAL);
        box.setGravity(Gravity.CENTER);
        box.setPadding(dp(32), dp(32), dp(32), dp(32));
        box.setBackgroundColor(0xFFF3F4F6);
        box.setClickable(true);

        TextView title = new TextView(this);
        title.setText("Tidak dapat terhubung");
        title.setTextSize(20);
        title.setTextColor(0xFF111827);
        title.setGravity(Gravity.CENTER);
        title.setTypeface(null, android.graphics.Typeface.BOLD);
        box.addView(title);

        TextView msg = new TextView(this);
        msg.setText("Periksa koneksi internet Anda, lalu coba lagi.");
        msg.setTextSize(15);
        msg.setTextColor(0xFF6B7280);
        msg.setGravity(Gravity.CENTER);
        msg.setPadding(0, dp(8), 0, dp(24));
        box.addView(msg);

        Button retry = new Button(this);
        retry.setText("Coba lagi");
        retry.setTextColor(0xFFFFFFFF);
        retry.setBackgroundTintList(android.content.res.ColorStateList.valueOf(BRAND));
        retry.setOnClickListener(v -> {
            if (!isOnline()) {
                Toast.makeText(this, "Masih offline", Toast.LENGTH_SHORT).show();
                return;
            }
            errorView.setVisibility(View.GONE);
            String current = webView.getUrl();
            if (current == null || current.startsWith("data:") || current.equals("about:blank")) {
                webView.loadUrl(BuildConfig.APP_URL);
            } else {
                webView.reload();
            }
        });
        box.addView(retry, new LinearLayout.LayoutParams(
                ViewGroup.LayoutParams.WRAP_CONTENT, ViewGroup.LayoutParams.WRAP_CONTENT));
        return box;
    }

    private int dp(int value) {
        return Math.round(value * getResources().getDisplayMetrics().density);
    }
}
