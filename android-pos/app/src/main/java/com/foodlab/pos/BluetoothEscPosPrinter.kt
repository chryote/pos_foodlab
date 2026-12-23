package com.foodlab.pos

import android.Manifest
import android.annotation.SuppressLint
import android.app.Activity
import android.app.AlertDialog
import android.bluetooth.BluetoothAdapter
import android.bluetooth.BluetoothClass
import android.bluetooth.BluetoothDevice
import android.bluetooth.BluetoothManager
import android.bluetooth.BluetoothSocket
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.content.pm.PackageManager
import android.os.Build
import android.util.Base64
import android.webkit.JavascriptInterface
import androidx.core.content.ContextCompat
import org.json.JSONObject
import java.io.IOException
import java.util.UUID
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit

/**
 * Bridge WebView -> Bluetooth Classic SPP (RFCOMM) untuk printer thermal seperti RPPO2N / RPP02N.
 * Mengatasi keterbatasan Web Bluetooth Chrome Android yang tidak mendukung Classic SPP.
 */
class BluetoothEscPosPrinter(
    private val activity: Activity,
    private val config: PosUrlConfig,
    private val onEnsureBluetoothPermissions: (onGranted: () -> Unit, onDenied: () -> Unit) -> Unit
) {

    private val bluetoothManager = activity.getSystemService(Context.BLUETOOTH_SERVICE) as? BluetoothManager
    private val adapter: BluetoothAdapter? get() = bluetoothManager?.adapter

    private val ioLock = Any()
    private var socket: BluetoothSocket? = null
    private var connectedAddress: String? = null

    @JavascriptInterface
    fun isAvailable(): Boolean = true

    @JavascriptInterface
    fun getPrinterName(): String {
        val resolved = resolveTargetPrinter(autoSave = true)
        return resolved?.safeName() ?: (config.getSavedPrinterName() ?: "")
    }

    @JavascriptInterface
    fun getDeviceInfo(): String {
        val resolved = resolveTargetPrinter(autoSave = false)
        val json = JSONObject().apply {
            put("manufacturer", Build.MANUFACTURER)
            put("model", Build.MODEL)
            put("sdkInt", Build.VERSION.SDK_INT)
            put("androidRelease", Build.VERSION.RELEASE)
            put("appVersion", "1.0.0")
            put("bluetoothEnabled", adapter?.isEnabled == true)
            put("hasConnectPermission", hasConnectPermission())
            put("printerName", resolved?.safeName() ?: config.getSavedPrinterName())
            put("printerAddress", resolved?.address ?: config.getSavedPrinterAddress())
        }
        return json.toString()
    }

    @JavascriptInterface
    fun selectPrinter(): String {
        val latch = CountDownLatch(1)
        var result = ""
        activity.runOnUiThread {
            onEnsureBluetoothPermissions(
                {
                    showPrinterPickerDialog { chosen ->
                        result = chosen
                        latch.countDown()
                    }
                },
                {
                    result = "__ERR__:Izin Bluetooth diperlukan untuk memilih printer."
                    latch.countDown()
                }
            )
        }
        latch.await(90, TimeUnit.SECONDS)
        return result
    }

    @JavascriptInterface
    fun printBase64(base64EscPos: String): String {
        if (!hasConnectPermission()) {
            return "__ERR__:Izin Bluetooth belum diberikan di aplikasi POS."
        }
        val btAdapter = adapter ?: return "__ERR__:Perangkat tidak memiliki modul Bluetooth."
        if (!btAdapter.isEnabled) {
            return "__ERR__:Bluetooth tablet sedang mati. Nyalakan Bluetooth lalu coba lagi."
        }

        val payload = try {
            Base64.decode(base64EscPos, Base64.DEFAULT)
        } catch (e: Exception) {
            return "__ERR__:Format data cetak tidak valid."
        }
        if (payload.isEmpty()) return "OK"

        val device = resolveTargetPrinter(autoSave = true)
            ?: return "__ERR__:Printer Bluetooth belum dipairing di Android. Buka Pengaturan Bluetooth tablet atau ketuk ⚙ POS untuk memilih printer (mis. RPPO2N)."

        return try {
            writeWithReconnect(btAdapter, device, payload)
            "OK"
        } catch (e: Exception) {
            "__ERR__:${e.message ?: "Gagal mencetak ke ${device.safeName()}."}"
        }
    }

    @SuppressLint("MissingPermission")
    fun resolveTargetPrinter(autoSave: Boolean): BluetoothDevice? {
        val btAdapter = adapter ?: return null
        if (!btAdapter.isEnabled || !hasConnectPermission()) return null

        val bonded = try {
            btAdapter.bondedDevices?.toList().orEmpty()
        } catch (_: SecurityException) {
            emptyList()
        }
        if (bonded.isEmpty()) return null

        val savedAddr = config.getSavedPrinterAddress()
        if (!savedAddr.isNullOrBlank()) {
            bonded.firstOrNull { it.address.equals(savedAddr, ignoreCase = true) }?.let { return it }
        }

        val autoMatched = bonded
            .sortedByDescending { printerScore(it) }
            .firstOrNull { printerScore(it) > 0 }
            ?: return null

        if (autoSave) {
            config.savePrinter(autoMatched.address, autoMatched.safeName())
        }
        return autoMatched
    }

    @SuppressLint("MissingPermission")
    private fun writeWithReconnect(btAdapter: BluetoothAdapter, device: BluetoothDevice, payload: ByteArray) {
        synchronized(ioLock) {
            var lastError: Exception? = null
            for (attempt in 1..2) {
                try {
                    val activeSocket = ensureSocket(btAdapter, device)
                    val out = activeSocket.outputStream
                    val chunkSize = 512
                    var offset = 0
                    while (offset < payload.size) {
                        val end = minOf(offset + chunkSize, payload.size)
                        out.write(payload, offset, end - offset)
                        out.flush()
                        offset = end
                        if (offset < payload.size) {
                            Thread.sleep(8)
                        }
                    }
                    return
                } catch (e: Exception) {
                    lastError = e
                    closeSocketQuietly()
                    if (attempt == 1) {
                        Thread.sleep(250)
                    }
                }
            }
            throw IOException(
                "Gagal mengirim struk ke ${device.safeName()} (${lastError?.message ?: "koneksi terputus"}). Pastikan printer menyala dan dalam jangkauan."
            )
        }
    }

    @SuppressLint("MissingPermission")
    private fun ensureSocket(btAdapter: BluetoothAdapter, device: BluetoothDevice): BluetoothSocket {
        val current = socket
        if (current != null && current.isConnected && connectedAddress == device.address) {
            return current
        }

        closeSocketQuietly()
        try {
            if (btAdapter.isDiscovering) {
                btAdapter.cancelDiscovery()
            }
        } catch (_: SecurityException) {
        }

        val newSocket = openRfcommSocket(device)
        socket = newSocket
        connectedAddress = device.address
        return newSocket
    }

    @SuppressLint("MissingPermission")
    private fun openRfcommSocket(device: BluetoothDevice): BluetoothSocket {
        try {
            val primary = device.createRfcommSocketToServiceRecord(SPP_UUID)
            primary.connect()
            return primary
        } catch (primaryErr: Exception) {
            // Sebagian modul Bluetooth printer China (termasuk varian RPPO2N) gagal di SDP lookup dan butuh channel RFCOMM 1 langsung.
            try {
                val method = device.javaClass.getMethod("createRfcommSocket", Int::class.javaPrimitiveType)
                val fallback = method.invoke(device, 1) as BluetoothSocket
                fallback.connect()
                return fallback
            } catch (fallbackErr: Exception) {
                throw IOException(fallbackErr.message ?: primaryErr.message ?: "RFCOMM connect failed")
            }
        }
    }

    fun closeSocketQuietly() {
        synchronized(ioLock) {
            try {
                socket?.close()
            } catch (_: Exception) {
            } finally {
                socket = null
                connectedAddress = null
            }
        }
    }

    @SuppressLint("MissingPermission")
    fun showPrinterPickerDialog(onComplete: (String) -> Unit) {
        val btAdapter = adapter
        if (btAdapter == null) {
            onComplete("__ERR__:Perangkat tidak mendukung Bluetooth.")
            return
        }
        if (!btAdapter.isEnabled) {
            onComplete("__ERR__:Bluetooth tablet sedang mati. Nyalakan Bluetooth terlebih dahulu.")
            return
        }
        if (!hasConnectPermission()) {
            onComplete("__ERR__:Izin Bluetooth belum diberikan.")
            return
        }

        val bonded = try {
            btAdapter.bondedDevices?.toList().orEmpty()
                .sortedByDescending { printerScore(it) }
        } catch (_: SecurityException) {
            emptyList()
        }

        if (bonded.isEmpty()) {
            showNearbyScanDialog(btAdapter, onComplete)
            return
        }

        val labels = bonded.map { dev ->
            val tag = if (dev.address.equals(config.getSavedPrinterAddress(), ignoreCase = true)) " (Aktif)" else ""
            "${dev.safeName()}$tag\n${dev.address}"
        }.toTypedArray()

        var finished = false
        val finishOnce = { value: String ->
            if (!finished) {
                finished = true
                onComplete(value)
            }
        }

        AlertDialog.Builder(activity)
            .setTitle("Pilih Printer Bluetooth")
            .setItems(labels) { _, which ->
                val chosen = bonded[which]
                closeSocketQuietly()
                config.savePrinter(chosen.address, chosen.safeName())
                finishOnce(chosen.safeName())
            }
            .setNeutralButton("Scan Terdekat") { _, _ ->
                showNearbyScanDialog(btAdapter) { scanResult ->
                    finishOnce(scanResult)
                }
            }
            .setNegativeButton("Batal") { _, _ ->
                finishOnce("")
            }
            .setOnCancelListener {
                finishOnce("")
            }
            .show()
    }

    @SuppressLint("MissingPermission")
    private fun showNearbyScanDialog(btAdapter: BluetoothAdapter, onComplete: (String) -> Unit) {
        if (!hasScanPermission()) {
            onComplete("__ERR__:Izin Scan Bluetooth / Lokasi diperlukan untuk memindai printer baru. Anda juga bisa pairing RPPO2N lewat Pengaturan Bluetooth Android.")
            return
        }

        val foundDevices = mutableListOf<BluetoothDevice>()
        val labels = mutableListOf<String>()
        var receiverRegistered = false
        var finished = false

        val dialog = AlertDialog.Builder(activity)
            .setTitle("Mencari Printer Bluetooth...")
            .setItems(emptyArray()) { _, _ -> }
            .setNegativeButton("Tutup") { _, _ -> }
            .create()

        lateinit var receiver: BroadcastReceiver
        val cleanup = {
            if (receiverRegistered) {
                try {
                    activity.unregisterReceiver(receiver)
                } catch (_: Exception) {
                }
                receiverRegistered = false
            }
            try {
                if (btAdapter.isDiscovering) btAdapter.cancelDiscovery()
            } catch (_: SecurityException) {
            }
        }

        val finishOnce = { value: String ->
            if (!finished) {
                finished = true
                cleanup()
                onComplete(value)
            }
        }

        receiver = object : BroadcastReceiver() {
            override fun onReceive(context: Context?, intent: Intent?) {
                if (intent?.action != BluetoothDevice.ACTION_FOUND) return
                val dev = if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
                    intent.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE, BluetoothDevice::class.java)
                } else {
                    @Suppress("DEPRECATION")
                    intent.getParcelableExtra(BluetoothDevice.EXTRA_DEVICE)
                } ?: return

                if (foundDevices.any { it.address == dev.address }) return
                foundDevices.add(dev)
                labels.add("${dev.safeName()} (${dev.address})")

                dialog.listView?.adapter = android.widget.ArrayAdapter(
                    activity,
                    android.R.layout.simple_list_item_1,
                    labels
                )
            }
        }

        val filter = IntentFilter(BluetoothDevice.ACTION_FOUND)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.TIRAMISU) {
            activity.registerReceiver(receiver, filter, Context.RECEIVER_NOT_EXPORTED)
        } else {
            activity.registerReceiver(receiver, filter)
        }
        receiverRegistered = true

        dialog.setOnShowListener {
            dialog.listView?.setOnItemClickListener { _, _, position, _ ->
                val chosen = foundDevices.getOrNull(position) ?: return@setOnItemClickListener
                cleanup()
                if (chosen.bondState != BluetoothDevice.BOND_BONDED) {
                    chosen.createBond()
                }
                closeSocketQuietly()
                config.savePrinter(chosen.address, chosen.safeName())
                dialog.dismiss()
                finishOnce(chosen.safeName())
            }
        }
        dialog.setOnCancelListener { finishOnce("") }
        dialog.setOnDismissListener { finishOnce("") }

        try {
            if (btAdapter.isDiscovering) btAdapter.cancelDiscovery()
            btAdapter.startDiscovery()
        } catch (e: Exception) {
            cleanup()
            onComplete("__ERR__:${e.message ?: "Gagal memindai Bluetooth."}")
            return
        }

        dialog.show()
    }

    fun hasConnectPermission(): Boolean {
        if (Build.VERSION.SDK_INT < Build.VERSION_CODES.S) return true
        return ContextCompat.checkSelfPermission(activity, Manifest.permission.BLUETOOTH_CONNECT) ==
            PackageManager.PERMISSION_GRANTED
    }

    fun hasScanPermission(): Boolean {
        return if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.S) {
            ContextCompat.checkSelfPermission(activity, Manifest.permission.BLUETOOTH_SCAN) ==
                PackageManager.PERMISSION_GRANTED
        } else {
            ContextCompat.checkSelfPermission(activity, Manifest.permission.ACCESS_FINE_LOCATION) ==
                PackageManager.PERMISSION_GRANTED
        }
    }

    @SuppressLint("MissingPermission")
    private fun printerScore(device: BluetoothDevice): Int {
        val name = device.safeName().uppercase()
        if (PRINTER_NAME_KEYWORDS.any { name.contains(it) }) return 100
        val major = device.bluetoothClass?.majorDeviceClass
        if (major == BluetoothClass.Device.Major.IMAGING) return 50
        if (major == BluetoothClass.Device.Major.UNCATEGORIZED) return 10
        return 0
    }

    @SuppressLint("MissingPermission")
    private fun BluetoothDevice.safeName(): String {
        return try {
            name?.takeIf { it.isNotBlank() } ?: address
        } catch (_: SecurityException) {
            address
        }
    }

    companion object {
        private val SPP_UUID: UUID = UUID.fromString("00001101-0000-1000-8000-00805f9b34fb")
        private val PRINTER_NAME_KEYWORDS = listOf(
            "RPPO2",
            "RPP02",
            "RPP",
            "PRINTER",
            "POS",
            "THERMAL",
            "MPT",
            "MTP",
            "XP-",
            "ZJ-",
            "INNERPRINTER"
        )
    }
}
