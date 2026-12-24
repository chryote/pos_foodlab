/**
 * Cetak struk kasir. Empat cara, dipilih per perangkat (disimpan di localStorage):
 *  - 'preview'   : TANPA printer (masa review): struk tampil di layar persis seperti hasil thermal; tidak mencetak apa pun
 *  - 'bluetooth' : printer thermal ESC/POS lewat Web Bluetooth (Chrome/Edge, Android atau desktop; wajib HTTPS/localhost)
 *  - 'usb'       : printer thermal ESC/POS lewat WebUSB
 *  - 'browser'   : dialog cetak peramban (printer sistem / PDF) — cadangan yang selalu tersedia
 * Perangkat Bluetooth/USB hanya bisa dipilih lewat gestur pengguna (tombol), jadi pemilihan dilakukan di dialog
 * "Pengaturan Printer"; objek perangkat disimpan di memori selama aplikasi terbuka.
 */

const SETTINGS_KEY = 'pos.printer';
const BT_DEVICE_KEY = 'pos.printer.bt';
const USB_DEVICE_KEY = 'pos.printer.usb';

export const PRINTER_MODES = {
    preview: 'Pratinjau di layar (tanpa printer)',
    bluetooth: 'Bluetooth',
    usb: 'USB',
    browser: 'Dialog cetak peramban',
};

/**
 * Versi format pengaturan tersimpan. Versi 2 (2026-10-05) mereset SEKALI semua pilihan mode lama: pada versi 1 setiap
 * ketukan di Pengaturan Printer menyimpan seluruh pengaturan, termasuk mode BAWAAN saat itu (Bluetooth) sebagai "pilihan
 * kasir" permanen, sehingga bawaan baru (pratinjau) tidak pernah berlaku di perangkat yang pernah membuka dialog itu.
 * Pilihan tersimpan tanpa versi ini diabaikan (mode kembali ke bawaan server); lebar kertas tetap dihormati.
 * Naikkan angka ini lagi bila suatu saat perlu mereset semua perangkat lagi.
 */
export const SETTINGS_VERSION = 2;

export function isAndroidPosShell() {
    return typeof window !== 'undefined' && typeof window.PosAndroidPrinter?.printBase64 === 'function';
}

/** Perangkat yang belum pernah memilih printer memakai `defaultMode` (dari server: config/pos.php `printer_default`), atau `'bluetooth'` bila berjalan di APK POS Android. */
export function loadPrinterSettings(defaultMode = 'preview') {
    const baseDefault = Object.keys(PRINTER_MODES).includes(defaultMode) ? defaultMode : 'preview';
    const fallback = isAndroidPosShell() ? 'bluetooth' : baseDefault;

    try {
        const raw = JSON.parse(localStorage.getItem(SETTINGS_KEY) || '{}');
        const chosen = raw.v === SETTINGS_VERSION && Object.keys(PRINTER_MODES).includes(raw.mode);

        return {
            mode: chosen ? raw.mode : fallback,
            width: [58, 80].includes(Number(raw.width)) ? Number(raw.width) : 58,
            cashDrawer: raw.cashDrawer !== false,
            drawerPin: [0, 1].includes(Number(raw.drawerPin)) ? Number(raw.drawerPin) : 0,
        };
    } catch {
        return { mode: fallback, width: 58, cashDrawer: true, drawerPin: 0 };
    }
}

export function savePrinterSettings(settings) {
    try {
        localStorage.setItem(SETTINGS_KEY, JSON.stringify({ ...settings, v: SETTINGS_VERSION }));
    } catch {
        /* penyimpanan diblokir: pengaturan hanya berlaku sampai halaman dimuat ulang */
    }
}

export function printerSupport() {
    return {
        preview: true,
        bluetooth: isAndroidPosShell() || (typeof navigator !== 'undefined' && 'bluetooth' in navigator),
        usb: typeof navigator !== 'undefined' && 'usb' in navigator,
        browser: true,
    };
}

// ---------------------------------------------------------------- ESC/POS

const ESC = 0x1b;
const GS = 0x1d;
const LF = 0x0a;

const rupiah = (n) => 'Rp' + Math.round(Number(n) || 0).toLocaleString('id-ID');

/** Printer thermal murah hanya mengerti ASCII: buang aksen/karakter khusus. */
function ascii(text) {
    return String(text)
        .normalize('NFKD')
        .replace(/[^\x20-\x7e]/g, '')
        .replace(/\s+/g, ' ');
}

function asciiPreservingSpaces(text) {
    return String(text)
        .normalize('NFKD')
        .replace(/[\t\r\n]+/g, ' ')
        .replace(/[^\x20-\x7e]/g, '');
}

function pad(left, right, cols) {
    const l = ascii(left);
    const r = ascii(right);
    const space = Math.max(1, cols - l.length - r.length);

    return (l.length + r.length + 1 > cols ? l.slice(0, Math.max(0, cols - r.length - 1)) : l) + ' '.repeat(space) + r;
}

function wrap(text, cols) {
    const words = ascii(text).split(' ');
    const lines = [];
    let line = '';
    for (const w of words) {
        if ((line + ' ' + w).trim().length > cols) {
            if (line) lines.push(line);
            line = w;
        } else {
            line = (line + ' ' + w).trim();
        }
    }
    if (line) lines.push(line);

    return lines;
}

/** Isi struk sebagai baris teks terstruktur; dipakai ESC/POS dan tampilan cetak peramban agar isinya selalu sama. */
export function receiptLines(receipt, outletName, cols, format = null, outletAddress = null) {
    const date = new Date(receipt.createdAt);
    const rows = [];
    const add = (text = '', opts = {}) => rows.push({ text, ...opts });
    const rule = '-'.repeat(cols);
    const subtitle = format?.headerSubtitle ?? 'Kopi Booth';
    const footerLines = Array.isArray(format?.footerLines) && format.footerLines.length > 0
        ? format.footerLines
        : ['Terima kasih!', 'Selamat menikmati'];

    if (!format?.headerImageUrl) {
        add(outletName, { align: 'center', bold: true, big: true });
    }
    if (subtitle) {
        add(subtitle, { align: 'center' });
    }
    if (outletAddress) {
        for (const line of wrap(outletAddress, cols)) add(line, { align: 'center' });
    }
    add(rule);
    const addDetail = (label, value, options = {}) => {
        const prefix = `${label.padEnd(7)} : `;
        const valueLines = wrap(value ?? '', cols - prefix.length);

        add(`${prefix}${valueLines.shift() ?? ''}`, options);
        for (const line of valueLines) add(`${' '.repeat(prefix.length)}${line}`, options);
    };

    addDetail('No Nota', receipt.invoiceNo);
    addDetail(
        'Waktu',
        `${date.toLocaleDateString('id-ID', { day: '2-digit', month: '2-digit', year: '2-digit' })} ${String(date.getHours()).padStart(2, '0')}:${String(date.getMinutes()).padStart(2, '0')}`
    );
    addDetail('Kasir', receipt.kasir);
    addDetail('Antrian', `#${String(receipt.queueNo).padStart(3, '0')}`, { bold: true });
    add(rule);
    for (const it of receipt.items) {
        for (const w of wrap(it.name, cols)) add(w);
        add(pad(`  ${it.qty} x ${rupiah(it.price)}`, rupiah(it.price * it.qty), cols));
    }
    add(rule);
    const productCount = receipt.items.length;
    add(pad(`Subtotal ${productCount} Produk`, rupiah(receipt.total), cols));
    add(pad('TOTAL', rupiah(receipt.total), cols), { bold: true });
    if (receipt.paymentMethod === 'kupon') {
        add(pad(`Kupon ${receipt.couponCode ?? ''}`.trim(), `-${rupiah(receipt.total)}`, cols));
        add(pad('BAYAR', rupiah(0), cols), { bold: true });
    } else if (receipt.paymentMethod === 'qris') {
        add(pad('QRIS', receipt.paymentDetail ?? 'QRIS lain-lain', cols));
    } else {
        add(pad('Tunai', rupiah(receipt.tunaiDibayar), cols));
        add(pad('Kembalian', rupiah(receipt.kembalian), cols));
    }
    add(rule);
    for (const line of footerLines) {
        for (const w of wrap(line, cols)) add(w, { align: 'center' });
    }

    return rows;
}

export function closingReceiptLines(receipt, outletName, cashierName, cols, format = null, outletAddress = null) {
    const rows = [];
    const add = (text = '', opts = {}) => rows.push({ text, ...opts });
    const rule = '-'.repeat(cols);
    const subtitle = format?.headerSubtitle ?? 'Kopi Booth';
    const dateTime = (value) => value
        ? new Date(value).toLocaleString('id-ID', {
            day: '2-digit',
            month: '2-digit',
            year: '2-digit',
            hour: '2-digit',
            minute: '2-digit',
        })
        : '-';
    const addDetail = (label, value) => {
        const prefix = `${label.padEnd(12)} : `;
        const valueLines = wrap(value ?? '', cols - prefix.length);

        add(`${prefix}${valueLines.shift() ?? ''}`);
        for (const line of valueLines) add(`${' '.repeat(prefix.length)}${line}`);
    };
    const addSection = (title) => {
        add(rule);
        add(title, { align: 'center', bold: true });
        add(rule);
    };
    const addBoldCashRow = (label, value) => {
        const text = pad(label, rupiah(value), cols);
        const currencyIndex = text.lastIndexOf('Rp');

        add(text, {
            bold: true,
            segments: [
                { text: text.slice(0, currencyIndex), bold: true },
                { text: 'Rp', bold: false },
                { text: text.slice(currencyIndex + 2), bold: true },
            ],
        });
    };

    if (!format?.headerImageUrl) {
        add(outletName, { align: 'center', bold: true, big: true });
    }
    if (subtitle) {
        add(subtitle, { align: 'center' });
    }
    if (outletAddress) {
        for (const line of wrap(outletAddress, cols)) add(line, { align: 'center' });
    }
    add(rule);
    add('LAPORAN TUTUP KASIR', { align: 'center', bold: true });
    add('TRANSAKSI PENJUALAN', { align: 'center', bold: true });
    add(rule);
    addDetail('Kasir', cashierName);
    addDetail('Waktu Buka', dateTime(receipt.openedAt));
    addDetail('Waktu Tutup', dateTime(receipt.closedAt));

    addSection('Detail');
    add(pad('Modal Awal', rupiah(receipt.modalAwal), cols));
    add(pad('Pengeluaran', rupiah(receipt.pengeluaran), cols));
    add(pad('Tunai', rupiah(receipt.tunaiSales), cols));
    add(pad('QRIS', rupiah(receipt.qrisSales), cols));
    add(rule);
    add(pad('Total uang', rupiah(receipt.modalAwal + receipt.tunaiSales + receipt.qrisSales), cols), { bold: true });
    add(pad('Total Omset', rupiah(receipt.tunaiSales + receipt.qrisSales), cols), { bold: true });
    add(rule);
    const saldoTunai = receipt.tunaiSales - receipt.pengeluaran;
    addBoldCashRow('SALDO TUNAI', saldoTunai);
    add(rule);
    addBoldCashRow('SALDO QRIS', receipt.qrisSales);
    addBoldCashRow('Total Saldo', saldoTunai + receipt.qrisSales);

    addSection('Rincian Penjualan');
    add(pad('Kupon', receipt.kuponNominal > 0 ? `-${rupiah(receipt.kuponNominal)}` : '0', cols));
    for (const item of receipt.kuponMenuItems ?? []) {
        add(pad(item.name, rupiah(item.total), cols));
    }
    addSection('Rincian Transaksi');
    addDetail('Transaksi', `${receipt.jumlahTransaksi} selesai`);
    addDetail('Dibatalkan', `${receipt.jumlahDibatalkan}`);

    return rows;
}

/** Perintah ESC/POS buka laci kas (RJ11): ESC p m t1 t2 (m: 0 = pin 2, 1 = pin 5; pulsa ~50ms). */
export function buildCashDrawerKick(pin = 0) {
    return new Uint8Array([ESC, 0x70, pin === 1 ? 1 : 0, 0x19, 0xfa]);
}

/** Konversi gambar URL menjadi byte raster ESC/POS (`GS v 0`). Mengembalikan array kosong bila gagal dimuat. */
async function imageToEscPosRaster(url, maxWidthPx, maxHeightPx) {
    if (!url || typeof document === 'undefined' || typeof Image === 'undefined') return [];

    try {
        const img = await new Promise((resolve, reject) => {
            const el = new Image();
            el.crossOrigin = 'anonymous';
            const timer = setTimeout(() => reject(new Error('timeout')), 4000);
            el.onload = () => {
                clearTimeout(timer);
                resolve(el);
            };
            el.onerror = () => {
                clearTimeout(timer);
                reject(new Error('load failed'));
            };
            el.src = url;
        });

        const srcW = img.naturalWidth || img.width;
        const srcH = img.naturalHeight || img.height;
        if (!srcW || !srcH) return [];

        const scale = Math.min(1, maxWidthPx / srcW, maxHeightPx / srcH);
        const w = Math.max(8, Math.floor((srcW * scale) / 8) * 8);
        const h = Math.max(1, Math.round(srcH * scale));

        const canvas = document.createElement('canvas');
        canvas.width = w;
        canvas.height = h;
        const ctx = canvas.getContext('2d');
        if (!ctx) return [];

        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, w, h);
        ctx.drawImage(img, 0, 0, w, h);

        const pixels = ctx.getImageData(0, 0, w, h).data;
        const widthBytes = w / 8;
        const out = [
            ESC, 0x61, 1, // rata tengah
            GS, 0x76, 0x30, 0,
            widthBytes & 0xff,
            (widthBytes >> 8) & 0xff,
            h & 0xff,
            (h >> 8) & 0xff,
        ];

        for (let y = 0; y < h; y++) {
            for (let bx = 0; bx < widthBytes; bx++) {
                let byte = 0;
                for (let bit = 0; bit < 8; bit++) {
                    const x = bx * 8 + bit;
                    const idx = (y * w + x) * 4;
                    const lum = 0.299 * pixels[idx] + 0.587 * pixels[idx + 1] + 0.114 * pixels[idx + 2];
                    if (lum < 160) {
                        byte |= 1 << (7 - bit);
                    }
                }
                out.push(byte);
            }
        }

        out.push(LF, ESC, 0x61, 0);

        return out;
    } catch {
        return [];
    }
}

/** Byte ESC/POS untuk susunan baris struk. */
async function buildEscPosRows(rows, width = 58, { openDrawer = false, drawerPin = 0, format = null } = {}) {
    const cols = width === 80 ? 48 : 32;
    const maxDots = width === 80 ? 576 : 384;
    const bytes = [ESC, 0x40]; // inisialisasi
    const push = (...b) => bytes.push(...b);
    const text = (t) => {
        for (const ch of t) bytes.push(ch.charCodeAt(0) & 0x7f);
    };

    if (format?.headerImageUrl) {
        push(...(await imageToEscPosRaster(format.headerImageUrl, maxDots, 160)));
    }

    for (const row of rows) {
        push(ESC, 0x61, row.align === 'center' ? 1 : row.align === 'right' ? 2 : 0);
        push(GS, 0x21, row.big ? 0x11 : 0x00);
        if (row.segments) {
            for (const segment of row.segments) {
                push(ESC, 0x45, segment.bold ? 1 : 0);
                text(asciiPreservingSpaces(segment.text).slice(0, cols));
            }
        } else {
            push(ESC, 0x45, row.bold ? 1 : 0);
            // Judul besar memakai lebar ganda: potong supaya tidak membungkus.
            text(row.big ? ascii(row.text).slice(0, Math.floor(cols / 2)) : asciiPreservingSpaces(row.text).slice(0, cols));
        }
        push(LF);
    }

    push(ESC, 0x45, 0, GS, 0x21, 0x00, ESC, 0x61, 0);
    push(LF, LF, LF); // tarik kertas
    push(GS, 0x56, 0x42, 0x00); // potong (diabaikan printer tanpa pemotong)
    if (openDrawer) {
        push(...buildCashDrawerKick(drawerPin));
    }

    return new Uint8Array(bytes);
}

/** Byte ESC/POS untuk struk transaksi. */
export async function buildEscPos(receipt, outletName, width = 58, { openDrawer = false, drawerPin = 0, format = null, outletAddress = null } = {}) {
    const cols = width === 80 ? 48 : 32;

    return buildEscPosRows(receiptLines(receipt, outletName, cols, format, outletAddress), width, {
        openDrawer,
        drawerPin,
        format,
    });
}

export async function buildClosingEscPos(receipt, outletName, cashierName, width = 58, format = null, outletAddress = null) {
    const cols = width === 80 ? 48 : 32;

    return buildEscPosRows(
        closingReceiptLines(receipt, outletName, cashierName, cols, format, outletAddress),
        width,
        { format },
    );
}

// ---------------------------------------------------------------- Bluetooth

const BLE_PRINTER_PROFILES = [
    {
        service: '000018f0-0000-1000-8000-00805f9b34fb',
        characteristics: ['00002af1-0000-1000-8000-00805f9b34fb'],
    },
    {
        service: 'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
        characteristics: ['bef8d6c9-9c21-4c9e-b632-bd58c1009f9f'],
    },
    {
        service: '49535343-fe7d-4ae5-8fa9-9fafd205e455',
        characteristics: ['49535343-8841-43f4-a8d4-ecbe34729bb3'],
    },
    {
        service: '0000ff00-0000-1000-8000-00805f9b34fb',
        characteristics: ['0000ff02-0000-1000-8000-00805f9b34fb'],
    },
    {
        service: '0000fff0-0000-1000-8000-00805f9b34fb',
        characteristics: ['0000fff2-0000-1000-8000-00805f9b34fb'],
    },
    {
        service: '0000ffe0-0000-1000-8000-00805f9b34fb',
        characteristics: ['0000ffe1-0000-1000-8000-00805f9b34fb'],
    },
    {
        service: '6e400001-b5a3-f393-e0a9-e50e24dcca9e',
        characteristics: ['6e400002-b5a3-f393-e0a9-e50e24dcca9e'],
    },
    {
        service: '0000ae30-0000-1000-8000-00805f9b34fb',
        characteristics: ['0000ae01-0000-1000-8000-00805f9b34fb'],
    },
];

const BLE_SERVICES = BLE_PRINTER_PROFILES.map((profile) => profile.service);

const IGNORED_GENERIC_SERVICES = new Set([
    '00001800-0000-1000-8000-00805f9b34fb',
    '00001801-0000-1000-8000-00805f9b34fb',
    '0000180a-0000-1000-8000-00805f9b34fb',
    '0000180f-0000-1000-8000-00805f9b34fb',
]);

// Batas aman ATT payload BLE default (ATT_MTU 23 - 3 byte header = 20 byte) agar Android/Galaxy Tab tidak overflow atau memutus GATT.
const BLE_CHUNK_SIZE = 20;
const BLE_CONNECT_ATTEMPTS = 3;
const BLE_DISCOVERY_TIMEOUT_MS = 6000;
const BLE_MAX_DISCOVERY_TIMEOUT_ATTEMPTS = 2;

let btDevice = null;
let btCharacteristic = null;
let btRestoredFromCache = false;
let btQueue = Promise.resolve();
let activeBtTrace = null;

const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function nowMs() {
    return typeof performance !== 'undefined' && typeof performance.now === 'function'
        ? performance.now()
        : Date.now();
}

function createPrinterTrace(mode, operation, extraMetrics = {}) {
    const startedAt = nowMs();

    return {
        mode,
        operation,
        startedAt,
        devicePicked: false,
        printerName: mode === 'bluetooth' ? (btDevice?.name ?? null) : mode === 'usb' ? (usbDevice?.productName ?? null) : null,
        steps: [],
        metrics: {
            connectAttempts: 0,
            writeAttempts: 0,
            bytesTotal: null,
            bytesSent: 0,
            chunksSent: 0,
            chunkSize: mode === 'bluetooth' ? BLE_CHUNK_SIZE : mode === 'usb' ? 4096 : null,
            writeMode: null,
            ...extraMetrics,
        },
        addStep(step, status, detail = null) {
            if (this.steps.length >= 100) return;
            const entry = {
                tMs: Math.max(0, Math.round(nowMs() - this.startedAt)),
                step,
                status,
            };
            if (detail !== null && detail !== undefined) {
                entry.detail = detail;
            }
            this.steps.push(entry);
        },
    };
}

async function queryBluetoothPermission() {
    if (typeof navigator === 'undefined' || !navigator.permissions?.query) return 'unsupported';
    try {
        const res = await Promise.race([
            navigator.permissions.query({ name: 'bluetooth' }),
            delay(150).then(() => null),
        ]);

        return res?.state ?? 'timeout';
    } catch {
        return 'unsupported';
    }
}

function collectAndroidBridgeInfo() {
    if (!isAndroidPosShell() || typeof window.PosAndroidPrinter?.getDeviceInfo !== 'function') return null;
    try {
        return JSON.parse(window.PosAndroidPrinter.getDeviceInfo() || 'null');
    } catch {
        return null;
    }
}

async function collectDeviceInfo(mode) {
    const nav = typeof navigator !== 'undefined' ? navigator : {};
    const win = typeof window !== 'undefined' ? window : {};
    const uaData = nav.userAgentData ?? null;
    const androidShell = collectAndroidBridgeInfo();

    return {
        userAgent: nav.userAgent ?? null,
        platform: uaData?.platform ?? nav.platform ?? null,
        mobile: typeof uaData?.mobile === 'boolean' ? uaData.mobile : null,
        brands: Array.isArray(uaData?.brands) ? uaData.brands : null,
        language: nav.language ?? null,
        online: typeof nav.onLine === 'boolean' ? nav.onLine : null,
        isSecureContext: typeof win.isSecureContext === 'boolean' ? win.isSecureContext : null,
        bluetoothSupported: Boolean(nav.bluetooth),
        usbSupported: Boolean(nav.usb),
        androidShell,
        bluetoothPermission: mode === 'bluetooth' ? (isAndroidPosShell() ? 'android_bridge' : await queryBluetoothPermission()) : null,
        screen: win.screen
            ? { width: win.screen.width, height: win.screen.height, dpr: win.devicePixelRatio || 1 }
            : null,
        printer: {
            name: btDevice?.name ?? androidShell?.printerName ?? usbDevice?.productName ?? null,
            id: btDevice?.id ?? androidShell?.printerAddress ?? null,
            gattConnected: typeof btDevice?.gatt?.connected === 'boolean' ? btDevice.gatt.connected : null,
            vendorId: usbDevice?.vendorId ?? null,
            productId: usbDevice?.productId ?? null,
        },
    };
}

function getXsrfToken() {
    if (typeof document === 'undefined' || !document.cookie) return null;
    const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]+)/);

    return match ? decodeURIComponent(match[1]) : null;
}

function printerLogEndpoint() {
    try {
        if (typeof route === 'function') {
            return route('pos.printer-logs.store');
        }
    } catch {
        /* fallback ke endpoint POS standar bila Ziggy route tidak tersedia */
    }

    return '/pos/printer-logs';
}

async function reportPrinterFailure(trace, err) {
    if (!trace || (err?.name === 'NotFoundError' && !trace.devicePicked)) return;
    if (typeof fetch !== 'function') return;

    try {
        const deviceInfo = await collectDeviceInfo(trace.mode);
        const xsrf = getXsrfToken();
        const rawMessage = String(err?.message || err || 'Unknown printer error');
        const payload = {
            mode: trace.mode,
            operation: trace.operation,
            printer_name: (trace.printerName || deviceInfo.printer?.name || null)?.slice(0, 120) ?? null,
            error_name: err?.name ? String(err.name).slice(0, 80) : null,
            error_message: rawMessage.slice(0, 500),
            duration_ms: Math.max(0, Math.round(nowMs() - trace.startedAt)),
            bytes_total: trace.metrics.bytesTotal,
            bytes_sent: trace.metrics.bytesTotal !== null ? trace.metrics.bytesSent : null,
            device_info: deviceInfo,
            handshake: trace.steps,
            metrics: trace.metrics,
        };

        await fetch(printerLogEndpoint(), {
            method: 'POST',
            credentials: 'same-origin',
            keepalive: true,
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(xsrf ? { 'X-XSRF-TOKEN': xsrf } : {}),
            },
            body: JSON.stringify(payload),
        });
    } catch {
        /* kegagalan mengirim log diagnostik tidak boleh menutupi error printer utama */
    }
}

function withBtLock(task) {
    const run = btQueue.then(task, task);
    btQueue = run.catch(() => {});

    return run;
}

function onBtDisconnected() {
    btCharacteristic = null;
    activeBtTrace?.addStep('gatt_disconnected_event', 'warn');
}

function safeGattDisconnect(device) {
    try {
        if (device?.gatt?.connected) {
            device.gatt.disconnect();
        }
    } catch {
        /* abaikan error saat menutup koneksi GATT yang sudah terputus */
    }
}

function isBtDiscoveryTimeoutError(err) {
    return err?.code === 'SERVICE_DISCOVERY_TIMEOUT';
}

function isBtDisconnectError(err) {
    if (!err) return false;
    if (isBtDiscoveryTimeoutError(err)) return true;
    if (err.name === 'NetworkError' || err.name === 'InvalidStateError') return true;
    const msg = String(err.message || err);

    return /gatt|disconnect|connection attempt failed|not connected|operation failed|unknown reason/i.test(msg);
}

function withTimeout(promise, ms, code, message) {
    let timer;

    return Promise.race([
        promise,
        new Promise((_, reject) => {
            timer = setTimeout(() => {
                const err = new Error(message);
                err.name = 'TimeoutError';
                err.code = code;
                reject(err);
            }, ms);
        }),
    ]).finally(() => clearTimeout(timer));
}

function saveBtDeviceInfo(device) {
    if (!device) return;
    try {
        localStorage.setItem(
            BT_DEVICE_KEY,
            JSON.stringify({
                id: device.id ?? null,
                name: device.name ?? null,
            })
        );
    } catch {
        /* abaikan bila localStorage diblokir */
    }
}

function uint8ToBase64(bytes) {
    let binary = '';
    const chunk = 0x8000;
    for (let i = 0; i < bytes.length; i += chunk) {
        binary += String.fromCharCode(...bytes.subarray(i, i + chunk));
    }

    return btoa(binary);
}

function parseAndroidBridgeError(raw, fallback) {
    const msg = typeof raw === 'string' && raw.startsWith('__ERR__:') ? raw.slice(8).trim() : String(raw || '');

    return msg || fallback;
}

/** Pulihkan izin perangkat Bluetooth yang sebelumnya sudah dipilih di perangkat ini bila didukung peramban (tanpa popup baru). */
export async function restoreBluetoothPrinter() {
    if (isAndroidPosShell()) {
        try {
            const name = window.PosAndroidPrinter.getPrinterName?.();
            return name || null;
        } catch {
            return null;
        }
    }
    if (btDevice) return btDevice.name || 'Printer Bluetooth';
    if (typeof navigator === 'undefined' || !navigator.bluetooth?.getDevices) return null;

    try {
        const saved = JSON.parse(localStorage.getItem(BT_DEVICE_KEY) || 'null');
        if (!saved?.id && !saved?.name) return null;

        const devices = await navigator.bluetooth.getDevices();
        const match = devices.find((d) =>
            saved.id && d.id ? d.id === saved.id : Boolean(saved.name && d.name === saved.name)
        );
        if (!match) return null;

        btDevice = match;
        btRestoredFromCache = true;
        btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
        btDevice.addEventListener?.('gattserverdisconnected', onBtDisconnected);

        return btDevice.name || 'Printer Bluetooth';
    } catch {
        return null;
    }
}

async function ensureDeviceSeenIfRestored(device, trace = null) {
    if (!btRestoredFromCache || device.gatt?.connected || typeof device.watchAdvertisements !== 'function') {
        return;
    }

    trace?.addStep('watch_advertisements', 'start');
    const controller = typeof AbortController !== 'undefined' ? new AbortController() : null;

    try {
        await new Promise((resolve) => {
            let settled = false;
            let timer;
            const finish = (status) => {
                if (settled) return;
                settled = true;
                clearTimeout(timer);
                device.removeEventListener?.('advertisementreceived', onAd);
                try {
                    controller?.abort();
                } catch {
                    /* abaikan error abort */
                }
                trace?.addStep('watch_advertisements', status);
                resolve();
            };
            const onAd = () => finish('ok');
            timer = setTimeout(() => finish('timeout'), 2500);
            device.addEventListener?.('advertisementreceived', onAd, { once: true });
            Promise.resolve(
                device.watchAdvertisements(controller ? { signal: controller.signal } : undefined)
            ).catch(() => finish('unsupported'));
        });
    } catch {
        /* lanjut mencoba gatt.connect() langsung */
    }
}

function isWritableCharacteristic(characteristic) {
    return Boolean(characteristic?.properties?.writeWithoutResponse || characteristic?.properties?.write);
}

function pickWritableCharacteristic(characteristics, preferredUuids = []) {
    for (const uuid of preferredUuids) {
        const match = characteristics.find(
            (c) => c.uuid?.toLowerCase() === uuid && isWritableCharacteristic(c)
        );
        if (match) return match;
    }

    return (
        characteristics.find((c) => c?.properties?.writeWithoutResponse) ||
        characteristics.find((c) => c?.properties?.write) ||
        null
    );
}

function summarizeCharacteristics(chars) {
    return chars.map((c) => ({
        uuid: c.uuid ?? null,
        write: Boolean(c.properties?.write),
        writeWithoutResponse: Boolean(c.properties?.writeWithoutResponse),
        notify: Boolean(c.properties?.notify),
        read: Boolean(c.properties?.read),
    }));
}

function recordSelectedCharacteristic(trace, service, picked, extra = {}) {
    if (!trace) return;
    trace.metrics.selectedServiceUuid = service.uuid;
    trace.metrics.selectedCharacteristicUuid = picked.uuid;
    trace.metrics.characteristicProperties = {
        write: Boolean(picked.properties?.write),
        writeWithoutResponse: Boolean(picked.properties?.writeWithoutResponse),
    };
    trace.metrics.maxWriteWithoutResponseSize = picked.maxWriteWithoutResponseSize ?? null;
    trace.addStep('characteristic_selected', 'ok', {
        serviceUuid: service.uuid,
        charUuid: picked.uuid,
        write: Boolean(picked.properties?.write),
        writeWithoutResponse: Boolean(picked.properties?.writeWithoutResponse),
        maxWriteWithoutResponseSize: picked.maxWriteWithoutResponseSize ?? null,
        ...extra,
    });
}

async function probeKnownServicesDirectly(server, trace = null, deadlineMs = BLE_DISCOVERY_TIMEOUT_MS) {
    if (typeof server.getPrimaryService !== 'function') return null;

    const deadline = nowMs() + deadlineMs;
    const discoveredServices = Array.isArray(trace?.metrics?.discoveredServices)
        ? trace.metrics.discoveredServices
        : [];
    if (trace && !trace.metrics.discoveredServices) {
        trace.metrics.discoveredServices = discoveredServices;
    }

    trace?.addStep('probe_primary_services', 'start', { timeoutMs: deadlineMs, count: BLE_PRINTER_PROFILES.length });

    for (const profile of BLE_PRINTER_PROFILES) {
        const remaining = Math.max(0, Math.round(deadline - nowMs()));
        if (remaining === 0) {
            const timeoutErr = new Error(`Direct service lookup timed out after ${deadlineMs}ms`);
            timeoutErr.name = 'TimeoutError';
            timeoutErr.code = 'SERVICE_DISCOVERY_TIMEOUT';
            throw timeoutErr;
        }

        let service;
        try {
            service = await withTimeout(
                server.getPrimaryService(profile.service),
                remaining,
                'SERVICE_DISCOVERY_TIMEOUT',
                `Direct service lookup timed out after ${deadlineMs}ms`
            );
        } catch (err) {
            if (err?.name === 'NotFoundError') continue;
            throw err;
        }

        if (!service) continue;
        const charRemaining = Math.max(500, Math.round(deadline - nowMs()));
        const chars = await withTimeout(
            service.getCharacteristics(),
            charRemaining,
            'SERVICE_DISCOVERY_TIMEOUT',
            'Characteristic lookup timed out'
        );
        discoveredServices.push({ uuid: service.uuid, characteristics: summarizeCharacteristics(chars) });
        const picked = pickWritableCharacteristic(chars, profile.characteristics);
        if (picked) {
            recordSelectedCharacteristic(trace, service, picked, { directProbe: true });
            return picked;
        }
    }

    trace?.addStep('probe_primary_services', 'error', { reason: 'no_matching_service' });

    return null;
}

async function findWritableCharacteristic(server, trace = null, { probeDirectFirst = false } = {}) {
    if (probeDirectFirst && typeof server.getPrimaryService === 'function') {
        const direct = await probeKnownServicesDirectly(server, trace, BLE_DISCOVERY_TIMEOUT_MS);
        if (direct) return direct;
    }

    trace?.addStep('get_primary_services', 'start', { timeoutMs: BLE_DISCOVERY_TIMEOUT_MS });
    const services = await withTimeout(
        server.getPrimaryServices(),
        BLE_DISCOVERY_TIMEOUT_MS,
        'SERVICE_DISCOVERY_TIMEOUT',
        `Service discovery timed out after ${BLE_DISCOVERY_TIMEOUT_MS}ms`
    );
    const byUuid = new Map(services.map((s) => [s.uuid?.toLowerCase(), s]));
    const discoveredServices = [];
    if (trace) {
        trace.metrics.discoveredServiceUuids = services.map((s) => s.uuid).filter(Boolean);
        trace.metrics.discoveredServices = discoveredServices;
    }
    trace?.addStep('get_primary_services', 'ok', { count: services.length, uuids: services.map((s) => s.uuid) });

    for (const profile of BLE_PRINTER_PROFILES) {
        const service = byUuid.get(profile.service);
        if (!service) continue;
        const chars = await service.getCharacteristics();
        discoveredServices.push({ uuid: service.uuid, characteristics: summarizeCharacteristics(chars) });
        const picked = pickWritableCharacteristic(chars, profile.characteristics);
        if (picked) {
            recordSelectedCharacteristic(trace, service, picked);
            return picked;
        }
    }

    for (const service of services) {
        const uuid = service.uuid?.toLowerCase();
        if (!uuid || IGNORED_GENERIC_SERVICES.has(uuid)) continue;
        if (BLE_PRINTER_PROFILES.some((profile) => profile.service === uuid)) continue;
        const chars = await service.getCharacteristics();
        discoveredServices.push({ uuid: service.uuid, characteristics: summarizeCharacteristics(chars) });
        const picked = pickWritableCharacteristic(chars);
        if (picked) {
            recordSelectedCharacteristic(trace, service, picked, { fallback: true });
            return picked;
        }
    }

    if (!probeDirectFirst && typeof server.getPrimaryService === 'function') {
        const directFallback = await probeKnownServicesDirectly(server, trace, 3000);
        if (directFallback) return directFallback;
    }

    trace?.addStep('characteristic_selected', 'error', { reason: 'no_writable_characteristic' });

    return null;
}

function formatBtFailureError(err, trace, context = 'print') {
    if (isBtDiscoveryTimeoutError(err) || trace?.metrics?.discoveryTimedOut) {
        return new Error(
            'Printer Bluetooth terhubung tetapi layanan cetak tidak merespons (timeout membaca layanan GATT). Jika memakai Android/RPPO2N, hapus (Unpair) printer di Pengaturan Bluetooth Android lalu coba hubungkan ulang, atau gunakan mode USB / Dialog cetak peramban (RawBT).'
        );
    }

    if (context === 'pair') {
        return new Error(
            'Gagal terhubung ke printer Bluetooth (GATT disconnected). Pastikan printer menyala, tidak sedang terhubung ke perangkat lain, dan dekat dengan tablet.'
        );
    }

    return new Error(
        'Koneksi Bluetooth ke printer terputus (GATT disconnected). Pastikan printer menyala dan dekat dengan tablet, lalu coba lagi atau hubungkan ulang.'
    );
}

async function btEstablishConnection(device, trace = null) {
    let discoveryTimeouts = 0;
    let probeDirectNext = false;

    for (let attempt = 1; attempt <= BLE_CONNECT_ATTEMPTS; attempt++) {
        if (trace) trace.metrics.connectAttempts = attempt;
        const alreadyConnected = Boolean(device.gatt.connected);
        const attemptStart = nowMs();
        trace?.addStep('gatt_connect', 'start', { attempt, alreadyConnected });
        try {
            if (!alreadyConnected) {
                await ensureDeviceSeenIfRestored(device, trace);
                await device.gatt.connect();
                trace?.addStep('gatt_connect', 'ok', {
                    attempt,
                    connectMs: Math.round(nowMs() - attemptStart),
                });
                // Beri jeda singkat agar stack BLE Android/Samsung selesai menegosiasikan koneksi sebelum discover services.
                await delay(150);
                trace?.addStep('gatt_settle', 'ok', { delayMs: 150 });
            } else {
                trace?.addStep('gatt_connect', 'ok', { attempt, reused: true });
            }

            if (!device.gatt.connected) {
                throw new Error('GATT Server is disconnected.');
            }

            const characteristic = await findWritableCharacteristic(device.gatt, trace, {
                probeDirectFirst: probeDirectNext,
            });
            if (characteristic) {
                btCharacteristic = characteristic;
                btRestoredFromCache = false;
                saveBtDeviceInfo(device);
                return btCharacteristic;
            }

            throw new Error('Printer Bluetooth ini tidak punya jalur tulis yang dikenali. Coba mode USB atau dialog cetak.');
        } catch (err) {
            btCharacteristic = null;
            const timedOut = isBtDiscoveryTimeoutError(err);
            if (timedOut) {
                discoveryTimeouts += 1;
                probeDirectNext = true;
                if (trace) trace.metrics.discoveryTimedOut = true;
                trace?.addStep('get_primary_services', 'timeout', {
                    attempt,
                    timeoutMs: BLE_DISCOVERY_TIMEOUT_MS,
                });
            }

            const canRetryTimeout = !timedOut || discoveryTimeouts < BLE_MAX_DISCOVERY_TIMEOUT_ATTEMPTS;
            const willRetry = isBtDisconnectError(err) && canRetryTimeout && attempt < BLE_CONNECT_ATTEMPTS;
            trace?.addStep('gatt_connect', 'error', {
                attempt,
                errorName: err?.name ?? null,
                errorMessage: err?.message ?? String(err),
                willRetry,
            });
            if (!willRetry) {
                throw err;
            }
            safeGattDisconnect(device);
            await delay(300 * attempt);
        }
    }
}

async function btConnect(forcePick = false, trace = null) {
    if (!forcePick && btDevice && btDevice.gatt?.connected && btCharacteristic) {
        trace?.addStep('reuse_connection', 'ok', { name: btDevice.name ?? null });
        return btCharacteristic;
    }

    const pickingNewDevice = !btDevice || forcePick;
    let picked = null;
    if (pickingNewDevice) {
        trace?.addStep('request_device', 'start');
        picked = await navigator.bluetooth.requestDevice({
            acceptAllDevices: true,
            optionalServices: BLE_SERVICES,
        });
        if (trace) {
            trace.devicePicked = true;
            trace.printerName = picked?.name ?? null;
        }
        trace?.addStep('request_device', 'ok', { name: picked?.name ?? null, id: picked?.id ?? null });
    }

    return withBtLock(async () => {
        activeBtTrace = trace;
        try {
            if (!forcePick && btDevice && btDevice.gatt?.connected && btCharacteristic) {
                trace?.addStep('reuse_connection', 'ok', { name: btDevice.name ?? null });
                return btCharacteristic;
            }

            if (pickingNewDevice && picked) {
                if (btDevice && btDevice !== picked) {
                    btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
                    safeGattDisconnect(btDevice);
                }
                btDevice = picked;
                btRestoredFromCache = false;
                btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
                btDevice.addEventListener?.('gattserverdisconnected', onBtDisconnected);
                btCharacteristic = null;
            }

            try {
                return await btEstablishConnection(btDevice, trace);
            } catch (err) {
                if (trace) {
                    trace.metrics.rawErrorName = err?.name ?? null;
                    trace.metrics.rawErrorMessage = err?.message ?? String(err);
                }
                if (pickingNewDevice) {
                    btDevice?.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
                    safeGattDisconnect(btDevice);
                    btDevice = null;
                    btCharacteristic = null;
                }
                if (isBtDisconnectError(err)) {
                    throw formatBtFailureError(err, trace, 'pair');
                }
                throw err;
            }
        } finally {
            if (activeBtTrace === trace) activeBtTrace = null;
        }
    });
}

async function writeCharacteristicChunk(characteristic, part) {
    if (characteristic.properties?.writeWithoutResponse && typeof characteristic.writeValueWithoutResponse === 'function') {
        try {
            await characteristic.writeValueWithoutResponse(part);
            return 'withoutResponse';
        } catch (err) {
            if (err?.name === 'NotSupportedError' && characteristic.properties?.write) {
                // Fallback ke writeWithResponse jika perangkat menolak writeWithoutResponse
            } else {
                throw err;
            }
        }
    }

    if (typeof characteristic.writeValueWithResponse === 'function') {
        await characteristic.writeValueWithResponse(part);
        return 'withResponse';
    }

    await characteristic.writeValue(part);
    return 'withResponse';
}

async function btEnsureConnected(trace = null) {
    if (btDevice && btDevice.gatt?.connected && btCharacteristic) {
        trace?.addStep('reuse_connection', 'ok', { name: btDevice.name ?? null });
        return btCharacteristic;
    }

    if (!btDevice) {
        await restoreBluetoothPrinter();
    }

    const pickingNewDevice = !btDevice;
    if (pickingNewDevice) {
        trace?.addStep('request_device', 'start');
        const picked = await navigator.bluetooth.requestDevice({
            acceptAllDevices: true,
            optionalServices: BLE_SERVICES,
        });
        if (trace) {
            trace.devicePicked = true;
            trace.printerName = picked?.name ?? null;
        }
        trace?.addStep('request_device', 'ok', { name: picked?.name ?? null, id: picked?.id ?? null });
        btDevice = picked;
        btRestoredFromCache = false;
        btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
        btDevice.addEventListener?.('gattserverdisconnected', onBtDisconnected);
        btCharacteristic = null;
    }

    try {
        return await btEstablishConnection(btDevice, trace);
    } catch (err) {
        if (trace) {
            trace.metrics.rawErrorName = err?.name ?? null;
            trace.metrics.rawErrorMessage = err?.message ?? String(err);
        }
        if (pickingNewDevice) {
            btDevice?.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
            safeGattDisconnect(btDevice);
            btDevice = null;
            btCharacteristic = null;
        }
        if (isBtDisconnectError(err)) {
            throw formatBtFailureError(err, trace, 'print');
        }
        throw err;
    }
}

async function btWrite(data, trace = null) {
    if (trace) {
        trace.metrics.bytesTotal = data.length;
    }

    if (isAndroidPosShell()) {
        const printerName = pairedPrinterName('bluetooth');
        if (trace && printerName) trace.printerName = printerName;
        trace?.addStep('android_spp_write', 'start', { bytesTotal: data.length, printer: printerName });
        const result = window.PosAndroidPrinter.printBase64(uint8ToBase64(data));
        if (result !== 'OK') {
            const message = parseAndroidBridgeError(result, 'Gagal mencetak melalui Bluetooth Android.');
            trace?.addStep('android_spp_write', 'error', { message });
            if (trace) {
                trace.metrics.rawErrorName = 'AndroidSppError';
                trace.metrics.rawErrorMessage = message;
            }
            throw new Error(message);
        }
        if (trace) {
            trace.metrics.bytesSent = data.length;
            trace.metrics.writeMode = 'androidSpp';
            trace.metrics.writeAttempts = 1;
        }
        trace?.addStep('android_spp_write', 'ok', { bytesSent: data.length });
        return;
    }

    return withBtLock(async () => {
        activeBtTrace = trace;
        const maxWriteAttempts = 2;
        try {
            for (let attempt = 1; attempt <= maxWriteAttempts; attempt++) {
                if (trace) trace.metrics.writeAttempts = attempt;
                let sentBytes = 0;
                let chunksSent = 0;
                try {
                    const characteristic = await btEnsureConnected(trace);
                    trace?.addStep('write_start', 'info', {
                        attempt,
                        bytesTotal: data.length,
                        chunkSize: BLE_CHUNK_SIZE,
                        totalChunks: Math.ceil(data.length / BLE_CHUNK_SIZE),
                    });
                    for (let i = 0; i < data.length; i += BLE_CHUNK_SIZE) {
                        if (!btDevice?.gatt?.connected) {
                            throw new Error('GATT Server is disconnected.');
                        }
                        const part = data.slice(i, i + BLE_CHUNK_SIZE);
                        const mode = await writeCharacteristicChunk(characteristic, part);
                        sentBytes = i + part.length;
                        chunksSent += 1;
                        if (trace) {
                            trace.metrics.bytesSent = sentBytes;
                            trace.metrics.chunksSent = chunksSent;
                            trace.metrics.writeMode = mode;
                        }
                        if (sentBytes < data.length) {
                            const chunkIndex = i / BLE_CHUNK_SIZE + 1;
                            const pauseMs = mode === 'withoutResponse'
                                ? (chunkIndex % 20 === 0 ? 45 : 20)
                                : (chunkIndex % 20 === 0 ? 30 : 10);
                            await delay(pauseMs);
                        }
                    }
                    trace?.addStep('write_complete', 'ok', { bytesSent: sentBytes, chunksSent });
                    return;
                } catch (err) {
                    btCharacteristic = null;
                    if (trace) {
                        trace.metrics.rawErrorName = err?.name ?? null;
                        trace.metrics.rawErrorMessage = err?.message ?? String(err);
                    }
                    trace?.addStep('write_error', 'error', {
                        attempt,
                        bytesSent: sentBytes,
                        chunksSent,
                        errorName: err?.name ?? null,
                        errorMessage: err?.message ?? String(err),
                    });
                    const canRetry = sentBytes === 0 && isBtDisconnectError(err) && attempt < maxWriteAttempts;
                    if (canRetry) {
                        trace?.addStep('write_retry', 'warn', { attempt, nextAttempt: attempt + 1 });
                        safeGattDisconnect(btDevice);
                        await delay(350);
                        continue;
                    }
                    if (isBtDisconnectError(err)) {
                        throw formatBtFailureError(err, trace, 'print');
                    }
                    throw err;
                }
            }
        } finally {
            if (activeBtTrace === trace) activeBtTrace = null;
        }
    });
}

// ---------------------------------------------------------------- USB

let usbDevice = null;
let usbEndpoint = null;

function saveUsbDeviceInfo(device) {
    if (!device) return;
    try {
        localStorage.setItem(
            USB_DEVICE_KEY,
            JSON.stringify({
                vendorId: device.vendorId,
                productId: device.productId,
                serialNumber: device.serialNumber ?? null,
            })
        );
    } catch {
        /* abaikan bila localStorage diblokir */
    }
}

/** Pulihkan izin perangkat USB yang sebelumnya sudah dipilih di perangkat ini (tanpa popup baru). */
export async function restoreUsbPrinter() {
    if (usbDevice) return usbDevice.productName || 'Printer USB';
    if (typeof navigator === 'undefined' || !navigator.usb?.getDevices) return null;

    try {
        const saved = JSON.parse(localStorage.getItem(USB_DEVICE_KEY) || 'null');
        if (!saved?.vendorId || !saved?.productId) return null;

        const devices = await navigator.usb.getDevices();
        const match = devices.find(
            (d) =>
                d.vendorId === saved.vendorId &&
                d.productId === saved.productId &&
                (!saved.serialNumber || d.serialNumber === saved.serialNumber)
        );
        if (!match) return null;

        usbDevice = match;
        return usbDevice.productName || 'Printer USB';
    } catch {
        return null;
    }
}

async function usbConnect(forcePick = false, trace = null) {
    if (usbDevice && usbDevice.opened && usbEndpoint && !forcePick) {
        trace?.addStep('usb_reuse', 'ok', { name: usbDevice.productName ?? null });
        return;
    }

    if (!usbDevice && !forcePick) {
        await restoreUsbPrinter();
    }

    if (!usbDevice || forcePick) {
        trace?.addStep('usb_request_device', 'start');
        usbDevice = await navigator.usb.requestDevice({ filters: [] });
        if (trace) {
            trace.devicePicked = true;
            trace.printerName = usbDevice?.productName ?? null;
        }
        trace?.addStep('usb_request_device', 'ok', {
            name: usbDevice?.productName ?? null,
            vendorId: usbDevice?.vendorId ?? null,
            productId: usbDevice?.productId ?? null,
        });
        usbEndpoint = null;
        saveUsbDeviceInfo(usbDevice);
    }

    if (!usbDevice.opened) await usbDevice.open();
    if (usbDevice.configuration === null) await usbDevice.selectConfiguration(1);

    for (const iface of usbDevice.configuration.interfaces) {
        const alt = iface.alternates.find((a) => a.endpoints.some((e) => e.direction === 'out' && e.type === 'bulk'));
        if (alt) {
            try {
                await usbDevice.claimInterface(iface.interfaceNumber);
            } catch (e) {
                trace?.addStep('usb_claim_interface', 'error', { errorName: e?.name ?? null, errorMessage: e?.message ?? String(e) });
                if (e?.name === 'NetworkError' || e?.name === 'SecurityError') {
                    throw new Error('Port USB sedang dipakai driver printer sistem. Gunakan mode "Dialog cetak peramban" untuk mencetak lewat driver USB tersebut.');
                }
                throw e;
            }
            usbEndpoint = alt.endpoints.find((e) => e.direction === 'out' && e.type === 'bulk').endpointNumber;
            trace?.addStep('usb_connect', 'ok', { endpoint: usbEndpoint });
            return;
        }
    }

    throw new Error('Perangkat USB ini tidak punya jalur cetak yang dikenali.');
}

async function usbWrite(data, trace = null) {
    if (trace) trace.metrics.bytesTotal = data.length;
    await usbConnect(false, trace);
    const chunk = 4096;
    for (let i = 0; i < data.length; i += chunk) {
        const part = data.slice(i, i + chunk);
        await usbDevice.transferOut(usbEndpoint, part);
        if (trace) {
            trace.metrics.bytesSent = i + part.length;
            trace.metrics.chunksSent += 1;
        }
    }
}

// ---------------------------------------------------------------- Dialog cetak peramban

function printHtmlViaIframe(html) {
    return new Promise((resolve, reject) => {
        const frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
        document.body.appendChild(frame);
        let fallbackTimer;
        let cleanupTimer;
        let settled = false;

        const finish = () => {
            if (settled) return;
            settled = true;
            clearTimeout(fallbackTimer);
            cleanupTimer = setTimeout(() => frame.remove(), 1000);
            resolve();
        };

        frame.onload = async () => {
            try {
                const imgs = Array.from(frame.contentDocument?.images ?? []);
                if (imgs.length > 0) {
                    await Promise.race([
                        Promise.all(imgs.map((img) => (img.complete ? Promise.resolve() : new Promise((r) => {
                            img.addEventListener('load', r, { once: true });
                            img.addEventListener('error', r, { once: true });
                        })))),
                        new Promise((r) => setTimeout(r, 2500)),
                    ]);
                }
                frame.contentWindow.addEventListener('afterprint', finish, { once: true });
                frame.contentWindow.focus();
                fallbackTimer = setTimeout(finish, 1500);
                frame.contentWindow.print();
            } catch (e) {
                clearTimeout(fallbackTimer);
                clearTimeout(cleanupTimer);
                frame.remove();
                reject(e);
            }
        };
        frame.srcdoc = html;
    });
}

function browserPrintRows(rows, title, width, format = null) {
    const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    const headerImg = format?.headerImageUrl
        ? `<div style="text-align:center;margin-bottom:2mm"><img src="${esc(format.headerImageUrl)}" alt="" style="max-width:100%;max-height:20mm;object-fit:contain"></div>`
        : '';
    const body = rows
        .map((row) => {
            const content = row.segments
                ? row.segments.map((segment) => `<span style="font-weight:${segment.bold ? 700 : 400}">${esc(segment.text)}</span>`).join('')
                : esc(row.text) || '&nbsp;';

            return `<div style="text-align:${row.align ?? 'left'};font-weight:${row.bold ? 700 : 400};font-size:${row.big ? '1.3em' : '1em'}">${content}</div>`;
        })
        .join('');
    const html = `<!doctype html><html><head><meta charset="utf-8"><title>${esc(title)}</title>
<style>@page{size:${width}mm auto;margin:2mm}body{margin:0;width:${width - 4}mm;font-family:'Courier New',monospace;font-size:11px;line-height:1.25;white-space:pre}</style></head><body>${headerImg}${body}</body></html>`;

    return printHtmlViaIframe(html);
}

function browserPrint(receipt, outletName, width, format = null, outletAddress = null) {
    const cols = width === 80 ? 48 : 32;

    return browserPrintRows(
        receiptLines(receipt, outletName, cols, format, outletAddress),
        `Struk ${receipt.invoiceNo}`,
        width,
        format,
    );
}

function browserPrintClosingReceipt(receipt, outletName, cashierName, width, format = null, outletAddress = null) {
    const cols = width === 80 ? 48 : 32;

    return browserPrintRows(
        closingReceiptLines(receipt, outletName, cashierName, cols, format, outletAddress),
        `Laporan Tutup Kasir ${receipt.shiftId}`,
        width,
        format,
    );
}

/**
 * Mode dialog cetak peramban tidak bisa mengirim byte ESC/POS mentah tanpa mencetak:
 * cetak slip singkat agar driver printer USB sistem memicu pembukaan laci kas.
 */
function browserPrintDrawerSlip(width) {
    const now = new Date().toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit', second: '2-digit' });
    const html = `<!doctype html><html><head><meta charset="utf-8"><title>Buka Laci Kas</title>
<style>@page{size:${width}mm auto;margin:2mm}body{margin:0;width:${width - 4}mm;font-family:'Courier New',monospace;font-size:10px;text-align:center}</style></head><body>Buka Laci Kas &middot; ${now}</body></html>`;

    return printHtmlViaIframe(html);
}

// ---------------------------------------------------------------- API

/** Hubungkan/pilih perangkat (harus dipanggil dari klik tombol). */
export async function pairPrinter(mode) {
    const trace = createPrinterTrace(mode, 'pair');
    try {
        if (mode === 'bluetooth') {
            if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
            if (isAndroidPosShell()) {
                trace.addStep('android_spp_select', 'start');
                const picked = window.PosAndroidPrinter.selectPrinter?.() ?? '';
                if (!picked) {
                    const cancelErr = new Error('Pemilihan printer dibatalkan.');
                    cancelErr.name = 'NotFoundError';
                    throw cancelErr;
                }
                if (picked.startsWith('__ERR__:')) {
                    const msg = parseAndroidBridgeError(picked, 'Gagal memilih printer Bluetooth.');
                    trace.devicePicked = true;
                    trace.addStep('android_spp_select', 'error', { message: msg });
                    throw new Error(msg);
                }
                trace.devicePicked = true;
                trace.printerName = picked;
                trace.addStep('android_spp_select', 'ok', { name: picked });
                return picked;
            }
            await btConnect(true, trace);
            return btDevice?.name || 'Printer Bluetooth';
        }
        if (mode === 'usb') {
            if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
            await usbConnect(true, trace);
            return usbDevice?.productName || 'Printer USB';
        }

        return mode === 'preview' ? 'Pratinjau di layar' : 'Dialog cetak peramban';
    } catch (err) {
        void reportPrinterFailure(trace, err);
        throw err;
    }
}

export function pairedPrinterName(mode) {
    if (mode === 'bluetooth') {
        if (isAndroidPosShell()) {
            try {
                return window.PosAndroidPrinter.getPrinterName?.() || null;
            } catch {
                return null;
            }
        }
        return btDevice?.name ?? null;
    }
    if (mode === 'usb') return usbDevice?.productName ?? null;

    if (mode === 'preview') return 'Pratinjau di layar';

    return mode === 'browser' ? 'Dialog cetak peramban' : null;
}

/** Cetak struk sesuai pengaturan. Melempar error berpesan jelas bila gagal (kasir bisa memilih printer lain / lanjut tanpa struk). */
export async function printReceipt(receipt, outletName, settings = loadPrinterSettings(), format = null, outletAddress = null) {
    // Mode pratinjau tidak mencetak: tampilan struk ditangani pemanggil (ReceiptDialog / Pengaturan Printer).
    if (settings.mode === 'preview') return;

    const operation = receipt?.invoiceNo === 'INV-UJI-0001' ? 'test_print' : 'print';
    const trace = createPrinterTrace(settings.mode, operation, {
        invoiceNo: receipt?.invoiceNo ?? null,
        paperWidth: settings.width ?? 58,
        hasHeaderImage: Boolean(format?.headerImageUrl),
    });

    try {
        const openDrawer = Boolean(settings.cashDrawer) && receipt?.paymentMethod === 'tunai';
        const escPosOptions = { openDrawer, drawerPin: settings.drawerPin, format, outletAddress };

        if (settings.mode === 'bluetooth') {
            if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
            await btWrite(await buildEscPos(receipt, outletName, settings.width, escPosOptions), trace);
            return;
        }

        if (settings.mode === 'usb') {
            if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
            await usbWrite(await buildEscPos(receipt, outletName, settings.width, escPosOptions), trace);
            return;
        }

        await browserPrint(receipt, outletName, settings.width, format, outletAddress);
    } catch (err) {
        void reportPrinterFailure(trace, err);
        throw err;
    }
}

export async function printClosingReceipt(receipt, outletName, cashierName, settings = loadPrinterSettings(), format = null, outletAddress = null) {
    if (settings.mode === 'preview') return;

    const trace = createPrinterTrace(settings.mode, 'shift_closing_receipt', {
        shiftId: receipt?.shiftId ?? null,
        paperWidth: settings.width ?? 58,
        hasHeaderImage: Boolean(format?.headerImageUrl),
    });

    try {
        if (settings.mode === 'bluetooth') {
            if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
            await btWrite(await buildClosingEscPos(receipt, outletName, cashierName, settings.width, format, outletAddress), trace);
            return;
        }

        if (settings.mode === 'usb') {
            if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
            await usbWrite(await buildClosingEscPos(receipt, outletName, cashierName, settings.width, format, outletAddress), trace);
            return;
        }

        await browserPrintClosingReceipt(receipt, outletName, cashierName, settings.width, format, outletAddress);
    } catch (err) {
        void reportPrinterFailure(trace, err);
        throw err;
    }
}

/** Kirim perintah buka laci kas (cash drawer) sesuai mode printer yang aktif. */
export async function openCashDrawer(settings = loadPrinterSettings()) {
    if (settings.mode === 'preview') {
        throw new Error('Printer belum dipilih. Pilih USB, Bluetooth, atau Dialog cetak peramban di Pengaturan Printer.');
    }

    const trace = createPrinterTrace(settings.mode, 'open_drawer', { drawerPin: settings.drawerPin ?? 0 });

    try {
        if (settings.mode === 'bluetooth') {
            if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
            await btWrite(buildCashDrawerKick(settings.drawerPin), trace);
            return;
        }

        if (settings.mode === 'usb') {
            if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
            await usbWrite(buildCashDrawerKick(settings.drawerPin), trace);
            return;
        }

        await browserPrintDrawerSlip(settings.width);
    } catch (err) {
        void reportPrinterFailure(trace, err);
        throw err;
    }
}

/** Contoh struk untuk uji cetak. */
export function sampleReceipt(kasir = 'Uji Cetak') {
    return {
        invoiceNo: 'INV-UJI-0001',
        queueNo: 1,
        kasir,
        createdAt: new Date().toISOString(),
        items: [
            { name: 'Kopi Susu Gula Aren', qty: 2, price: 13000 },
            { name: 'Americano', qty: 1, price: 12000 },
        ],
        total: 38000,
        paymentMethod: 'tunai',
        tunaiDibayar: 50000,
        kembalian: 12000,
        couponCode: null,
    };
}
