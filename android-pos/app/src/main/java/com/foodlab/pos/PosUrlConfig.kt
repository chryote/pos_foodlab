package com.foodlab.pos

import android.content.Context
import java.net.URI

/**
 * Penyimpanan dan normalisasi URL server POS agar format domain/IP lokal
 * seperti `192.168.18.45`, `https://192.168.18.45`, atau `kasir.foodlab-snf.com`
 * selalu diarahkan ke `https://<host>/pos` (atau path `/pos...` yang sudah ada).
 */
class PosUrlConfig(context: Context) {

    private val prefs = context.getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE)
    private val defaultUrl = context.getString(R.string.default_pos_url)

    fun getServerUrl(): String {
        val saved = prefs.getString(KEY_SERVER_URL, null)
        return if (!saved.isNullOrBlank()) saved else defaultUrl
    }

    fun setServerUrl(rawInput: String): String {
        val normalized = normalizePosUrl(rawInput)
        prefs.edit().putString(KEY_SERVER_URL, normalized).apply()
        return normalized
    }

    fun isLanHostTrusted(host: String?): Boolean {
        if (host.isNullOrBlank()) return false
        val trusted = prefs.getStringSet(KEY_TRUSTED_LAN_HOSTS, emptySet()) ?: emptySet()
        return trusted.contains(host.lowercase())
    }

    fun trustLanHost(host: String) {
        if (!isPrivateLanHost(host)) return
        val existing = prefs.getStringSet(KEY_TRUSTED_LAN_HOSTS, emptySet())?.toMutableSet() ?: mutableSetOf()
        existing.add(host.lowercase())
        prefs.edit().putStringSet(KEY_TRUSTED_LAN_HOSTS, existing).apply()
    }

    fun getSavedPrinterAddress(): String? = prefs.getString(KEY_PRINTER_ADDRESS, null)

    fun getSavedPrinterName(): String? = prefs.getString(KEY_PRINTER_NAME, null)

    fun savePrinter(address: String, name: String) {
        prefs.edit()
            .putString(KEY_PRINTER_ADDRESS, address)
            .putString(KEY_PRINTER_NAME, name)
            .apply()
    }

    fun clearSavedPrinter() {
        prefs.edit()
            .remove(KEY_PRINTER_ADDRESS)
            .remove(KEY_PRINTER_NAME)
            .apply()
    }

    companion object {
        private const val PREFS_NAME = "pos_foodlab_prefs"
        private const val KEY_SERVER_URL = "server_url"
        private const val KEY_TRUSTED_LAN_HOSTS = "trusted_lan_hosts"
        private const val KEY_PRINTER_ADDRESS = "printer_address"
        private const val KEY_PRINTER_NAME = "printer_name"

        fun normalizePosUrl(rawInput: String): String {
            val trimmed = rawInput.trim()
            require(trimmed.isNotEmpty()) { "Alamat domain/IP tidak boleh kosong." }

            val withScheme = if (trimmed.startsWith("http://", ignoreCase = true) ||
                trimmed.startsWith("https://", ignoreCase = true)
            ) {
                trimmed
            } else {
                "https://$trimmed"
            }

            val parsed = URI(withScheme)
            val scheme = parsed.scheme?.lowercase() ?: "https"
            require(scheme == "http" || scheme == "https") { "Gunakan protokol http atau https." }

            val host = parsed.host
            require(!host.isNullOrBlank()) { "Format domain atau IP tidak valid." }

            val authority = if (parsed.port > 0) "$host:${parsed.port}" else host
            val rawPath = (parsed.rawPath ?: "").trimEnd('/')
            val normalizedPath = when {
                rawPath.isEmpty() -> "/pos"
                rawPath == "/pos" || rawPath.startsWith("/pos/") -> rawPath
                else -> rawPath
            }

            val query = parsed.rawQuery?.let { "?$it" } ?: ""
            return "$scheme://$authority$normalizedPath$query"
        }

        fun isPrivateLanHost(host: String?): Boolean {
            if (host.isNullOrBlank()) return false
            val h = host.lowercase()
            if (h == "localhost" || h == "127.0.0.1" || h.endsWith(".local") || h.endsWith(".test")) {
                return true
            }
            if (h.startsWith("192.168.") || h.startsWith("10.")) {
                return true
            }
            val octets = h.split(".")
            if (octets.size == 4 && octets[0] == "172") {
                val second = octets[1].toIntOrNull() ?: return false
                if (second in 16..31) return true
            }
            return false
        }
    }
}
