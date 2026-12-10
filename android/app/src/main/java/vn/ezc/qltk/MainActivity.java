package vn.ezc.qltk;

import android.app.Activity;
import android.content.ActivityNotFoundException;
import android.content.Intent;
import android.content.pm.ApplicationInfo;
import android.net.Uri;
import android.content.ClipData;
import android.webkit.MimeTypeMap;
import java.util.ArrayList;
import java.util.LinkedHashSet;
import android.net.http.SslError;
import android.os.Bundle;
import android.os.Build;
import android.graphics.Color;
import android.util.Log;
import android.view.Gravity;
import android.view.View;
import android.view.Window;
import android.webkit.CookieManager;
import android.webkit.DownloadListener;
import android.webkit.SslErrorHandler;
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

public class MainActivity extends Activity {
    private static final String TAG = "QLTK-WebView";
    private static final String HOME = "https://pm.ezc.vn/";
    private WebView webView;
    private ProgressBar progressBar;
    private LinearLayout errorPanel;
    private TextView errorText;
    private ValueCallback<Uri[]> filePathCallback;
    private boolean loadFailed = false;
    private static final int FILE_CHOOSER_REQUEST = 501;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);
        Window window = getWindow();
        window.setStatusBarColor(Color.rgb(18, 59, 104));
        window.setNavigationBarColor(Color.rgb(18, 59, 104));

        FrameLayout root = new FrameLayout(this);
        root.setBackgroundColor(Color.WHITE);
        webView = new WebView(this);
        webView.setBackgroundColor(Color.WHITE);
        progressBar = new ProgressBar(this, null, android.R.attr.progressBarStyleHorizontal);
        progressBar.setMax(100);
        progressBar.setProgressTintList(android.content.res.ColorStateList.valueOf(Color.rgb(23, 101, 177)));
        progressBar.setBackgroundColor(Color.TRANSPARENT);

        FrameLayout.LayoutParams barParams = new FrameLayout.LayoutParams(
                FrameLayout.LayoutParams.MATCH_PARENT, dp(3), Gravity.TOP);
        root.addView(webView, new FrameLayout.LayoutParams(-1, -1));
        root.addView(progressBar, barParams);

        errorPanel = new LinearLayout(this);
        errorPanel.setOrientation(LinearLayout.VERTICAL);
        errorPanel.setGravity(Gravity.CENTER);
        errorPanel.setPadding(dp(28), dp(24), dp(28), dp(24));
        errorPanel.setBackgroundColor(Color.WHITE);
        errorPanel.setVisibility(View.GONE);

        TextView title = new TextView(this);
        title.setText("Chưa mở được QLTK");
        title.setTextColor(Color.rgb(18, 59, 104));
        title.setTextSize(20);
        title.setGravity(Gravity.CENTER);
        errorPanel.addView(title, new LinearLayout.LayoutParams(-1, -2));

        errorText = new TextView(this);
        errorText.setText("Đang thử kết nối đến máy chủ. Vui lòng chờ hoặc tải lại.");
        errorText.setTextColor(Color.DKGRAY);
        errorText.setTextSize(14);
        errorText.setGravity(Gravity.CENTER);
        LinearLayout.LayoutParams textParams = new LinearLayout.LayoutParams(-1, -2);
        textParams.topMargin = dp(12);
        errorPanel.addView(errorText, textParams);

        Button retry = new Button(this);
        retry.setText("Tải lại");
        retry.setOnClickListener(v -> {
            loadFailed = false;
            errorPanel.setVisibility(View.GONE);
            webView.loadUrl(HOME);
        });
        LinearLayout.LayoutParams buttonParams = new LinearLayout.LayoutParams(-2, -2);
        buttonParams.topMargin = dp(18);
        errorPanel.addView(retry, buttonParams);
        root.addView(errorPanel, new FrameLayout.LayoutParams(-1, -1));
        setContentView(root);

        if ((getApplicationInfo().flags & ApplicationInfo.FLAG_DEBUGGABLE) != 0) {
            WebView.setWebContentsDebuggingEnabled(true);
        }

        CookieManager cookies = CookieManager.getInstance();
        cookies.setAcceptCookie(true);
        cookies.setAcceptThirdPartyCookies(webView, true);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setSaveFormData(false);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setLoadWithOverviewMode(true);
        settings.setUseWideViewPort(true);
        settings.setSupportZoom(true);
        settings.setBuiltInZoomControls(true);
        settings.setDisplayZoomControls(false);
        settings.setAllowFileAccess(false);
        settings.setAllowContentAccess(true);
        settings.setJavaScriptCanOpenWindowsAutomatically(true);
        settings.setSupportMultipleWindows(false);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_COMPATIBILITY_MODE);

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                return handleUrl(request.getUrl());
            }

            @SuppressWarnings("deprecation")
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, String url) {
                return handleUrl(Uri.parse(url));
            }

            private boolean handleUrl(Uri uri) {
                String scheme = uri.getScheme() == null ? "" : uri.getScheme().toLowerCase();
                if ("http".equals(scheme) || "https".equals(scheme)) return false;
                try {
                    startActivity(new Intent(Intent.ACTION_VIEW, uri));
                } catch (ActivityNotFoundException ignored) { }
                return true;
            }

            @Override
            public void onPageStarted(WebView view, String url, android.graphics.Bitmap favicon) {
                loadFailed = false;
                errorPanel.setVisibility(View.GONE);
                progressBar.setVisibility(View.VISIBLE);
                Log.i(TAG, "Page started: " + url);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                progressBar.setVisibility(View.GONE);
                if (!loadFailed) errorPanel.setVisibility(View.GONE);
                CookieManager.getInstance().flush();
                if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.O) {
                    boolean loginScreen = url != null && url.contains("screen=login");
                    webView.setImportantForAutofill(loginScreen
                            ? View.IMPORTANT_FOR_AUTOFILL_NO_EXCLUDE_DESCENDANTS
                            : View.IMPORTANT_FOR_AUTOFILL_AUTO);
                }
                Log.i(TAG, "Page finished: " + url);
            }

            @Override
            public void onReceivedSslError(WebView view, SslErrorHandler handler, SslError error) {
                String url = error == null ? "(không xác định)" : error.getUrl();
                int code = error == null ? -1 : error.getPrimaryError();
                String reason = sslErrorName(code);
                Log.e(TAG, "SSL error " + code + " (" + reason + ") at " + url);
                handler.cancel();
                showLoadError("Kết nối HTTPS bị WebView từ chối.\n"
                        + "Lý do: " + reason + " (mã " + code + ")\n"
                        + "Địa chỉ: " + url + "\n\n"
                        + "Ứng dụng đã chặn kết nối không an toàn. "
                        + "Hãy gửi ảnh thông báo này để kiểm tra chứng chỉ máy chủ.");
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                if (request.isForMainFrame()) {
                    String detail = error == null ? "" : String.valueOf(error.getDescription());
                    int code = error == null ? -1 : error.getErrorCode();
                    Log.e(TAG, "Load error " + code + ": " + detail + " at " + request.getUrl());
                    showLoadError("Không tải được trang QLTK.\n"
                            + "Mã lỗi: " + code + "\nChi tiết: " + detail
                            + "\nĐịa chỉ: " + request.getUrl()
                            + "\n\nKiểm tra kết nối Internet rồi nhấn Tải lại.");
                }
            }

            @Override
            public void onReceivedHttpError(WebView view, WebResourceRequest request,
                                            android.webkit.WebResourceResponse response) {
                if (request.isForMainFrame() && response.getStatusCode() >= 400) {
                    Log.e(TAG, "HTTP " + response.getStatusCode() + " at " + request.getUrl());
                    showLoadError("Máy chủ trả về lỗi HTTP " + response.getStatusCode()
                            + ".\nĐịa chỉ: " + request.getUrl()
                            + "\n\nBạn thử nhấn Tải lại sau nhé.");
                }
            }

            @Override
            public boolean onRenderProcessGone(WebView view, android.webkit.RenderProcessGoneDetail detail) {
                Log.e(TAG, "WebView renderer process gone");
                showLoadError("Trình hiển thị trang vừa bị dừng.\n"
                        + "Nhấn Tải lại để mở QLTK.");
                return true;
            }
        });

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int progress) {
                progressBar.setProgress(progress);
                progressBar.setVisibility(progress >= 100 ? View.GONE : View.VISIBLE);
            }

            @Override
            public boolean onShowFileChooser(WebView view, ValueCallback<Uri[]> callback,
                                             FileChooserParams params) {
                // Close any previous chooser callback before opening a new picker.
                if (filePathCallback != null) filePathCallback.onReceiveValue(null);
                filePathCallback = callback;

                Intent picker = buildDocumentPickerIntent(params);
                try {
                    startActivityForResult(picker, FILE_CHOOSER_REQUEST);
                    Log.i(TAG, "Opened Android document picker; mode="
                            + params.getMode() + ", multiple="
                            + (params.getMode() == FileChooserParams.MODE_OPEN_MULTIPLE));
                    return true;
                } catch (ActivityNotFoundException ex) {
                    Log.w(TAG, "Storage Access Framework unavailable; trying WebView default chooser", ex);
                    try {
                        startActivityForResult(params.createIntent(), FILE_CHOOSER_REQUEST);
                        return true;
                    } catch (ActivityNotFoundException fallbackError) {
                        Log.e(TAG, "No application can handle file selection", fallbackError);
                        if (filePathCallback != null) filePathCallback.onReceiveValue(null);
                        filePathCallback = null;
                        return false;
                    }
                }
            }

            @Override
            public boolean onConsoleMessage(android.webkit.ConsoleMessage message) {
                Log.d(TAG, "JS console " + message.messageLevel() + ": "
                        + message.message() + " (" + message.sourceId() + ":" + message.lineNumber() + ")");
                return true;
            }
        });

        webView.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> {
            try {
                startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)));
            } catch (ActivityNotFoundException ignored) { }
        });

        if (savedInstanceState == null) webView.loadUrl(HOME);
        else {
            if (webView.restoreState(savedInstanceState) == null) webView.loadUrl(HOME);
        }
    }

    private String sslErrorName(int code) {
        switch (code) {
            case SslError.SSL_NOTYETVALID: return "Chứng chỉ chưa đến thời hạn hiệu lực";
            case SslError.SSL_EXPIRED: return "Chứng chỉ đã hết hạn";
            case SslError.SSL_IDMISMATCH: return "Chứng chỉ không khớp tên miền";
            case SslError.SSL_UNTRUSTED: return "Không tin cậy đơn vị cấp chứng chỉ";
            case SslError.SSL_DATE_INVALID: return "Ngày giờ chứng chỉ không hợp lệ";
            case SslError.SSL_INVALID: return "Chứng chỉ SSL không hợp lệ";
            default: return "Lỗi chứng chỉ HTTPS chưa xác định";
        }
    }

    private void showLoadError(String message) {
        loadFailed = true;
        if (errorText != null) errorText.setText(message);
        if (errorPanel != null) errorPanel.setVisibility(View.VISIBLE);
        if (progressBar != null) progressBar.setVisibility(View.GONE);
    }

    private int dp(int value) {
        return (int) (value * getResources().getDisplayMetrics().density + 0.5f);
    }

    private Intent buildDocumentPickerIntent(WebChromeClient.FileChooserParams params) {
        Intent intent = new Intent(Intent.ACTION_OPEN_DOCUMENT);
        intent.addCategory(Intent.CATEGORY_OPENABLE);
        intent.addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION);

        String[] accepted = params == null ? null : params.getAcceptTypes();
        ArrayList<String> mimeTypes = new ArrayList<>();
        if (accepted != null) {
            for (String item : accepted) {
                if (item == null) continue;
                for (String value : item.split(",")) {
                    String type = value.trim().toLowerCase();
                    if (type.isEmpty()) continue;
                    if (type.startsWith(".")) {
                        String ext = type.substring(1);
                        String guessed = MimeTypeMap.getSingleton().getMimeTypeFromExtension(ext);
                        if (guessed != null) type = guessed;
                        else continue;
                    }
                    if (type.contains("/") && !mimeTypes.contains(type)) mimeTypes.add(type);
                }
            }
        }

        if (mimeTypes.isEmpty() || mimeTypes.contains("*/*")) {
            intent.setType("*/*");
        } else {
            intent.setType(mimeTypes.get(0));
            if (mimeTypes.size() > 1) {
                intent.putExtra(Intent.EXTRA_MIME_TYPES, mimeTypes.toArray(new String[0]));
            }
        }

        boolean allowMultiple = params != null
                && params.getMode() == WebChromeClient.FileChooserParams.MODE_OPEN_MULTIPLE;
        intent.putExtra(Intent.EXTRA_ALLOW_MULTIPLE, allowMultiple);
        return intent;
    }

    private Uri[] collectSelectedUris(Intent data) {
        if (data == null) return null;
        LinkedHashSet<String> unique = new LinkedHashSet<>();
        ArrayList<Uri> uris = new ArrayList<>();
        ClipData clipData = data.getClipData();
        if (clipData != null) {
            for (int i = 0; i < clipData.getItemCount(); i++) {
                Uri uri = clipData.getItemAt(i).getUri();
                if (uri != null && unique.add(uri.toString())) uris.add(uri);
            }
        }
        Uri single = data.getData();
        if (single != null && unique.add(single.toString())) uris.add(single);
        return uris.isEmpty() ? null : uris.toArray(new Uri[0]);
    }

    @Override
    protected void onActivityResult(int requestCode, int resultCode, Intent data) {
        super.onActivityResult(requestCode, resultCode, data);
        if (requestCode == FILE_CHOOSER_REQUEST) {
            if (filePathCallback == null) {
                Log.w(TAG, "File picker returned but WebView callback was already cleared");
                return;
            }

            Uri[] results = resultCode == RESULT_OK ? collectSelectedUris(data) : null;
            // Keep compatibility with picker results whose URI is exposed only by WebView's parser.
            if ((results == null || results.length == 0) && resultCode == RESULT_OK) {
                results = WebChromeClient.FileChooserParams.parseResult(resultCode, data);
            }
            Log.i(TAG, "File picker result: resultCode=" + resultCode
                    + ", selected=" + (results == null ? 0 : results.length));
            filePathCallback.onReceiveValue(results);
            filePathCallback = null;
        }
    }

    @Override
    protected void onSaveInstanceState(Bundle outState) {
        if (webView != null) webView.saveState(outState);
        super.onSaveInstanceState(outState);
    }

    @Override
    public void onBackPressed() {
        if (webView != null) {
            String currentUrl = webView.getUrl();
            // At the login screen, Back exits QLTK instead of exposing a previous account's page.
            if (currentUrl != null && currentUrl.contains("screen=login")) {
                finish();
                return;
            }
            if (webView.canGoBack()) {
                webView.goBack();
                return;
            }
        }
        super.onBackPressed();
    }

    @Override
    protected void onDestroy() {
        if (filePathCallback != null) filePathCallback.onReceiveValue(null);
        if (webView != null) {
            webView.stopLoading();
            webView.destroy();
        }
        super.onDestroy();
    }
}
