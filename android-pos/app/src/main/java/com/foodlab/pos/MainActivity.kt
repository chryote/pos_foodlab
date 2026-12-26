package com.foodlab.pos

import android.Manifest
import android.annotation.SuppressLint
import android.app.AlertDialog
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.net.Uri
import android.net.http.SslError
import android.os.Build
import android.os.Bundle
import android.view.View
import android.webkit.CookieManager
import android.webkit.PermissionRequest
import android.webkit.SslErrorHandler
import android.webkit.ValueCallback
import android.webkit.WebChromeClient
import android.webkit.WebResourceError
import android.webkit.WebResourceRequest
import android.webkit.WebSettings
import android.webkit.WebView
import android.webkit.WebViewClient
import android.widget.Button
import android.widget.EditText
import android.widget.LinearLayout
import android.widget.ProgressBar
import android.widget.TextView
import android.widget.Toast
import androidx.activity.OnBackPressedCallback
import androidx.activity.result.contract.ActivityResultContracts
import androidx.appcompat.app.AppCompatActivity
import androidx.core.content.ContextCompat
import androidx.core.view.ViewCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import java.nio.charset.StandardCharsets

class MainActivity : AppCompatActivity() {

    private lateinit var config: PosUrlConfig
    private lateinit var btPrinter: BluetoothEscPosPrinter

    private lateinit var webView: WebView
    private lateinit var loadingProgress: ProgressBar
    private lateinit var errorContainer: LinearLayout
    private lateinit var errorDetail: TextView

    private var pendingWebPermission: PermissionRequest? = null
    private var fileUploadCallback: ValueCallback<Array<Uri>>? = null
    private var pendingBtGranted: (() -> Unit)? = null
    private var pendingBtDenied: (() -> Unit)? = null

    private val cameraPermissionLauncher = registerForActivityResult(
        ActivityResultContracts.RequestPermission()
    ) { granted ->
        val req = pendingWebPermission
        pendingWebPermission = null
        if (req != null) {
            if (granted) {
                req.grant(req.resources)
            } else {
                req.deny()
            }
        }
    }

    private val bluetoothPermissionsLauncher = registerForActivityResult(
        ActivityResultContracts.RequestMultiplePermissions()
    ) { results ->
        val granted = results.values.all { it }
        val onOk = pendingBtGranted
        val onFail = pendingBtDenied
        pendingBtGranted = null
        pendingBtDenied = null
        if (granted) {
            btPrinter.resolveTargetPrinter(autoSave = true)
            onOk?.invoke()
        } else {
            onFail?.invoke()
        }
    }

    private val fileChooserLauncher = registerForActivityResult(
        ActivityResultContracts.StartActivityForResult()
    ) { result ->
        val cb = fileUploadCallback
        fileUploadCallback = null
        if (cb == null) return@registerForActivityResult
        val uris = WebChromeClient.FileChooserParams.parseResult(result.resultCode, result.data)
        cb.onReceiveValue(uris)
    }

    @SuppressLint("SetJavaScriptEnabled")
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        setContentView(R.layout.activity_main)

        val rootContainer = findViewById<View>(R.id.rootContainer)
        WindowInsetsControllerCompat(window, window.decorView).apply {
            isAppearanceLightStatusBars = false
            isAppearanceLightNavigationBars = false
        }
        ViewCompat.setOnApplyWindowInsetsListener(rootContainer) { view, windowInsets ->
            val insets = windowInsets.getInsets(
                WindowInsetsCompat.Type.systemBars() or
                    WindowInsetsCompat.Type.displayCutout() or
                    WindowInsetsCompat.Type.ime()
            )
            view.setPadding(insets.left, insets.top, insets.right, insets.bottom)
            WindowInsetsCompat.CONSUMED
        }
        ViewCompat.requestApplyInsets(rootContainer)

        config = PosUrlConfig(this)
        btPrinter = BluetoothEscPosPrinter(this, config) { onGranted, onDenied ->
            ensureBluetoothPermissions(onGranted, onDenied)
        }

        webView = findViewById(R.id.posWebView)
        loadingProgress = findViewById(R.id.loadingProgress)
        errorContainer = findViewById(R.id.errorContainer)
        errorDetail = findViewById(R.id.errorDetail)

        findViewById<Button>(R.id.btnRetryLoad).setOnClickListener { loadPosUrl() }
        findViewById<Button>(R.id.btnErrorSettings).setOnClickListener { showSettingsDialog() }
        findViewById<TextView>(R.id.btnFloatingSettings).setOnClickListener { showSettingsDialog() }

        configureWebView()
        setupBackNavigation()
        requestStartupBluetoothPermissions()
        loadPosUrl()
    }

    @SuppressLint("SetJavaScriptEnabled")
    private fun configureWebView() {
        val cookieManager = CookieManager.getInstance()
        cookieManager.setAcceptCookie(true)
        cookieManager.setAcceptThirdPartyCookies(webView, false)

        webView.settings.apply {
            javaScriptEnabled = true
            domStorageEnabled = true
            databaseEnabled = true
            mediaPlaybackRequiresUserGesture = false
            cacheMode = WebSettings.LOAD_DEFAULT
            mixedContentMode = WebSettings.MIXED_CONTENT_NEVER_ALLOW
            useWideViewPort = true
            loadWithOverviewMode = true
        }

        webView.addJavascriptInterface(btPrinter, "PosAndroidPrinter")

        webView.webChromeClient = object : WebChromeClient() {
            override fun onProgressChanged(view: WebView?, newProgress: Int) {
                loadingProgress.visibility = if (newProgress in 1..99) View.VISIBLE else View.GONE
                loadingProgress.progress = newProgress
            }

            override fun onPermissionRequest(request: PermissionRequest?) {
                if (request == null) return
                if (!isTrustedPosOrigin(request.origin?.toString())) {
                    request.deny()
                    return
                }
                val needsCamera = request.resources.contains(PermissionRequest.RESOURCE_VIDEO_CAPTURE)
                if (!needsCamera) {
                    request.deny()
                    return
                }
                if (ContextCompat.checkSelfPermission(this@MainActivity, Manifest.permission.CAMERA) ==
                    PackageManager.PERMISSION_GRANTED
                ) {
                    request.grant(arrayOf(PermissionRequest.RESOURCE_VIDEO_CAPTURE))
                } else {
                    pendingWebPermission?.deny()
                    pendingWebPermission = request
                    cameraPermissionLauncher.launch(Manifest.permission.CAMERA)
                }
            }

            override fun onShowFileChooser(
                webView: WebView?,
                filePathCallback: ValueCallback<Array<Uri>>?,
                fileChooserParams: FileChooserParams?
            ): Boolean {
                fileUploadCallback?.onReceiveValue(null)
                fileUploadCallback = filePathCallback
                return try {
                    val intent = fileChooserParams?.createIntent() ?: Intent(Intent.ACTION_GET_CONTENT).apply {
                        addCategory(Intent.CATEGORY_OPENABLE)
                        type = "*/*"
                    }
                    fileChooserLauncher.launch(intent)
                    true
                } catch (_: Exception) {
                    fileUploadCallback = null
                    false
                }
            }
        }

        webView.webViewClient = object : WebViewClient() {
            override fun shouldOverrideUrlLoading(
                view: WebView?,
                request: WebResourceRequest?
            ): Boolean {
                val target = request?.url?.toString()
                if (isTrustedPosOrigin(target)) {
                    return false
                }
                Toast.makeText(
                    this@MainActivity,
                    "Navigasi ke domain eksternal diblokir.",
                    Toast.LENGTH_SHORT
                ).show()
                return true
            }

            override fun onPageStarted(view: WebView?, url: String?, favicon: Bitmap?) {
                errorContainer.visibility = View.GONE
            }

            override fun onPageFinished(view: WebView?, url: String?) {
                CookieManager.getInstance().flush()
            }

            override fun onReceivedError(
                view: WebView?,
                request: WebResourceRequest?,
                error: WebResourceError?
            ) {
                if (request?.isForMainFrame == true) {
                    errorDetail.text = "${config.getServerUrl()}\n\n${error?.description ?: "Koneksi gagal"}"
                    errorContainer.visibility = View.VISIBLE
                }
            }

            override fun onReceivedSslError(
                view: WebView?,
                handler: SslErrorHandler?,
                error: SslError?
            ) {
                val host = Uri.parse(error?.url ?: config.getServerUrl()).host
                if (!PosUrlConfig.isPrivateLanHost(host)) {
                    handler?.cancel()
                    Toast.makeText(
                        this@MainActivity,
                        "Sertifikat SSL server publik tidak valid.",
                        Toast.LENGTH_LONG
                    ).show()
                    return
                }

                if (config.isLanHostTrusted(host)) {
                    handler?.proceed()
                    return
                }

                AlertDialog.Builder(this@MainActivity)
                    .setTitle("Sertifikat SSL Lokal")
                    .setMessage("Server LAN ($host) memakai sertifikat lokal/self-signed. Lanjutkan membuka POS?")
                    .setPositiveButton("Lanjutkan") { _, _ ->
                        if (!host.isNullOrBlank()) config.trustLanHost(host)
                        handler?.proceed()
                    }
                    .setNegativeButton("Batal") { _, _ -> handler?.cancel() }
                    .setOnCancelListener { handler?.cancel() }
                    .show()
            }
        }
    }

    private fun setupBackNavigation() {
        onBackPressedDispatcher.addCallback(this, object : OnBackPressedCallback(true) {
            override fun handleOnBackPressed() {
                if (webView.canGoBack()) {
                    webView.goBack()
                } else {
                    AlertDialog.Builder(this@MainActivity)
                        .setTitle("Keluar Aplikasi POS?")
                        .setPositiveButton("Keluar") { _, _ -> finish() }
                        .setNegativeButton("Batal", null)
                        .show()
                }
            }
        })
    }

    private fun requestStartupBluetoothPermissions() {
        ensureBluetoothPermissions(
            onGranted = { btPrinter.resolveTargetPrinter(autoSave = true) },
            onDenied = {}
        )
    }

    private fun ensureBluetoothPermissions(onGranted: () -> Unit, onDenied: () -> Unit) {
        val needed = mutableListOf<String>()
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            if (!btPrinter.hasConnectPermission()) needed.add(Manifest.permission.BLUETOOTH_CONNECT)
            if (!btPrinter.hasScanPermission()) needed.add(Manifest.permission.BLUETOOTH_SCAN)
        } else {
            if (!btPrinter.hasScanPermission()) needed.add(Manifest.permission.ACCESS_FINE_LOCATION)
        }

        if (needed.isEmpty()) {
            onGranted()
            return
        }

        pendingBtGranted = onGranted
        pendingBtDenied = onDenied
        bluetoothPermissionsLauncher.launch(needed.toTypedArray())
    }

    private fun loadPosUrl() {
        errorContainer.visibility = View.GONE
        webView.loadUrl(config.getServerUrl())
    }

    private fun isTrustedPosOrigin(rawUrl: String?): Boolean {
        if (rawUrl.isNullOrBlank()) return false
        val target = Uri.parse(rawUrl)
        val configured = Uri.parse(config.getServerUrl())
        val targetHost = target.host?.lowercase() ?: return false
        val configuredHost = configured.host?.lowercase() ?: return false
        val targetScheme = target.scheme?.lowercase() ?: return false
        val configuredScheme = configured.scheme?.lowercase() ?: return false
        if (targetScheme != configuredScheme || targetHost != configuredHost) return false
        val targetPort = if (target.port != -1) target.port else defaultPortFor(targetScheme)
        val configuredPort = if (configured.port != -1) configured.port else defaultPortFor(configuredScheme)
        return targetPort == configuredPort
    }

    private fun defaultPortFor(scheme: String): Int = if (scheme == "https") 443 else 80

    private fun showSettingsDialog() {
        val container = LinearLayout(this).apply {
            orientation = LinearLayout.VERTICAL
            val pad = (20 * resources.displayMetrics.density).toInt()
            setPadding(pad, pad / 2, pad, 0)
        }

        val urlLabel = TextView(this).apply {
            text = "Domain / IP Server POS (otomatis -> /pos)"
            textSize = 13f
        }
        val urlInput = EditText(this).apply {
            setText(config.getServerUrl())
            hint = "https://kasir.foodlab-snf.com/pos atau 192.168.18.45"
            setSingleLine(true)
        }

        val currentPrinter = btPrinter.getPrinterName().ifBlank { "Belum dipilih (auto-cari RPPO2N)" }
        val printerInfo = TextView(this).apply {
            text = "\nPrinter Bluetooth Aktif: $currentPrinter"
            textSize = 13f
        }

        container.addView(urlLabel)
        container.addView(urlInput)
        container.addView(printerInfo)

        AlertDialog.Builder(this)
            .setTitle("Pengaturan POS Android")
            .setView(container)
            .setPositiveButton("Simpan & Buka") { _, _ ->
                try {
                    val normalized = config.setServerUrl(urlInput.text.toString())
                    Toast.makeText(this, "Membuka $normalized", Toast.LENGTH_SHORT).show()
                    loadPosUrl()
                } catch (e: Exception) {
                    Toast.makeText(this, e.message ?: "URL tidak valid", Toast.LENGTH_LONG).show()
                }
            }
            .setNeutralButton("Pilih / Uji Printer") { _, _ ->
                showPrinterActionsDialog()
            }
            .setNegativeButton("Tutup", null)
            .show()
    }

    private fun showPrinterActionsDialog() {
        val name = btPrinter.getPrinterName().ifBlank { "Belum ada" }
        val actions = arrayOf(
            "Pilih / Scan Printer ($name)",
            "Uji Cetak Struk (Native SPP)",
            "Muat Ulang Halaman POS"
        )
        AlertDialog.Builder(this)
            .setTitle("Printer Bluetooth & Halaman")
            .setItems(actions) { _, which ->
                when (which) {
                    0 -> ensureBluetoothPermissions(
                        onGranted = {
                            btPrinter.showPrinterPickerDialog { picked ->
                                if (picked.startsWith("__ERR__:")) {
                                    Toast.makeText(this, picked.removePrefix("__ERR__:"), Toast.LENGTH_LONG).show()
                                } else if (picked.isNotEmpty()) {
                                    Toast.makeText(this, "Printer dipilih: $picked", Toast.LENGTH_SHORT).show()
                                }
                            }
                        },
                        onDenied = {
                            Toast.makeText(this, "Izin Bluetooth ditolak.", Toast.LENGTH_SHORT).show()
                        }
                    )
                    1 -> Thread {
                        val sample = byteArrayOf(0x1B, 0x40) +
                            "POS FOODLAB\nUji Cetak Bluetooth SPP OK\n\n\n".toByteArray(StandardCharsets.US_ASCII)
                        val b64 = android.util.Base64.encodeToString(sample, android.util.Base64.NO_WRAP)
                        val res = btPrinter.printBase64(b64)
                        runOnUiThread {
                            val msg = if (res == "OK") "Uji cetak berhasil dikirim." else res.removePrefix("__ERR__:")
                            Toast.makeText(this, msg, Toast.LENGTH_LONG).show()
                        }
                    }.start()
                    2 -> {
                        webView.clearCache(true)
                        webView.reload()
                    }
                }
            }
            .setNegativeButton("Tutup", null)
            .show()
    }

    override fun onDestroy() {
        btPrinter.closeSocketQuietly()
        super.onDestroy()
    }
}
