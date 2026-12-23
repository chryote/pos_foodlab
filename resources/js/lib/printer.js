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

/** Perangkat yang belum pernah memilih printer memakai `defaultMode` (dari server: config/pos.php `printer_default`). */
export function loadPrinterSettings(defaultMode = 'preview') {
    const fallback = Object.keys(PRINTER_MODES).includes(defaultMode) ? defaultMode : 'preview';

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
        bluetooth: typeof navigator !== 'undefined' && 'bluetooth' in navigator,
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

/** Byte ESC/POS untuk struk. */
export async function buildEscPos(receipt, outletName, width = 58, { openDrawer = false, drawerPin = 0, format = null, outletAddress = null } = {}) {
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

    for (const row of receiptLines(receipt, outletName, cols, format, outletAddress)) {
        push(ESC, 0x61, row.align === 'center' ? 1 : row.align === 'right' ? 2 : 0);
        push(ESC, 0x45, row.bold ? 1 : 0);
        push(GS, 0x21, row.big ? 0x11 : 0x00);
        // Judul besar memakai lebar ganda: potong supaya tidak membungkus.
        text(row.big ? ascii(row.text).slice(0, Math.floor(cols / 2)) : asciiPreservingSpaces(row.text).slice(0, cols));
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

let btDevice = null;
let btCharacteristic = null;
let btQueue = Promise.resolve();

const delay = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function withBtLock(task) {
    const run = btQueue.then(task, task);
    btQueue = run.catch(() => {});

    return run;
}

function onBtDisconnected() {
    btCharacteristic = null;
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

function isBtDisconnectError(err) {
    if (!err) return false;
    if (err.name === 'NetworkError' || err.name === 'InvalidStateError') return true;
    const msg = String(err.message || err);

    return /gatt|disconnect|connection attempt failed|not connected|operation failed|unknown reason/i.test(msg);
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

async function findWritableCharacteristic(server) {
    const services = await server.getPrimaryServices();
    const byUuid = new Map(services.map((s) => [s.uuid?.toLowerCase(), s]));

    for (const profile of BLE_PRINTER_PROFILES) {
        const service = byUuid.get(profile.service);
        if (!service) continue;
        const chars = await service.getCharacteristics();
        const picked = pickWritableCharacteristic(chars, profile.characteristics);
        if (picked) return picked;
    }

    for (const service of services) {
        const uuid = service.uuid?.toLowerCase();
        if (!uuid || IGNORED_GENERIC_SERVICES.has(uuid)) continue;
        if (BLE_PRINTER_PROFILES.some((profile) => profile.service === uuid)) continue;
        const chars = await service.getCharacteristics();
        const picked = pickWritableCharacteristic(chars);
        if (picked) return picked;
    }

    return null;
}

async function btEstablishConnection(device) {
    for (let attempt = 1; attempt <= BLE_CONNECT_ATTEMPTS; attempt++) {
        try {
            if (!device.gatt.connected) {
                await device.gatt.connect();
                // Beri jeda singkat agar stack BLE Android/Samsung selesai menegosiasikan koneksi sebelum discover services.
                await delay(150);
            }

            if (!device.gatt.connected) {
                throw new Error('GATT Server is disconnected.');
            }

            const characteristic = await findWritableCharacteristic(device.gatt);
            if (characteristic) {
                btCharacteristic = characteristic;
                return btCharacteristic;
            }

            throw new Error('Printer Bluetooth ini tidak punya jalur tulis yang dikenali. Coba mode USB atau dialog cetak.');
        } catch (err) {
            btCharacteristic = null;
            if (!isBtDisconnectError(err) || attempt === BLE_CONNECT_ATTEMPTS) {
                throw err;
            }
            safeGattDisconnect(device);
            await delay(300 * attempt);
        }
    }
}

async function btConnect(forcePick = false) {
    if (!forcePick && btDevice && btDevice.gatt?.connected && btCharacteristic) {
        return btCharacteristic;
    }

    const pickingNewDevice = !btDevice || forcePick;
    let picked = null;
    if (pickingNewDevice) {
        picked = await navigator.bluetooth.requestDevice({
            acceptAllDevices: true,
            optionalServices: BLE_SERVICES,
        });
    }

    return withBtLock(async () => {
        if (!forcePick && btDevice && btDevice.gatt?.connected && btCharacteristic) {
            return btCharacteristic;
        }

        if (pickingNewDevice && picked) {
            if (btDevice && btDevice !== picked) {
                btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
                safeGattDisconnect(btDevice);
            }
            btDevice = picked;
            btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
            btDevice.addEventListener?.('gattserverdisconnected', onBtDisconnected);
            btCharacteristic = null;
        }

        try {
            return await btEstablishConnection(btDevice);
        } catch (err) {
            if (pickingNewDevice) {
                btDevice?.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
                safeGattDisconnect(btDevice);
                btDevice = null;
                btCharacteristic = null;
            }
            if (isBtDisconnectError(err)) {
                throw new Error(
                    'Gagal terhubung ke printer Bluetooth (GATT disconnected). Pastikan printer menyala, tidak sedang terhubung ke perangkat lain, dan dekat dengan tablet.'
                );
            }
            throw err;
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

async function btEnsureConnected() {
    if (btDevice && btDevice.gatt?.connected && btCharacteristic) {
        return btCharacteristic;
    }

    const pickingNewDevice = !btDevice;
    if (pickingNewDevice) {
        const picked = await navigator.bluetooth.requestDevice({
            acceptAllDevices: true,
            optionalServices: BLE_SERVICES,
        });
        btDevice = picked;
        btDevice.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
        btDevice.addEventListener?.('gattserverdisconnected', onBtDisconnected);
        btCharacteristic = null;
    }

    try {
        return await btEstablishConnection(btDevice);
    } catch (err) {
        if (pickingNewDevice) {
            btDevice?.removeEventListener?.('gattserverdisconnected', onBtDisconnected);
            safeGattDisconnect(btDevice);
            btDevice = null;
            btCharacteristic = null;
        }
        if (isBtDisconnectError(err)) {
            throw new Error(
                'Koneksi Bluetooth ke printer terputus (GATT disconnected). Pastikan printer menyala dan dekat dengan tablet, lalu coba lagi atau hubungkan ulang.'
            );
        }
        throw err;
    }
}

async function btWrite(data) {
    return withBtLock(async () => {
        const maxWriteAttempts = 2;
        for (let attempt = 1; attempt <= maxWriteAttempts; attempt++) {
            let sentBytes = 0;
            try {
                const characteristic = await btEnsureConnected();
                for (let i = 0; i < data.length; i += BLE_CHUNK_SIZE) {
                    if (!btDevice?.gatt?.connected) {
                        throw new Error('GATT Server is disconnected.');
                    }
                    const part = data.slice(i, i + BLE_CHUNK_SIZE);
                    const mode = await writeCharacteristicChunk(characteristic, part);
                    sentBytes = i + part.length;
                    if (sentBytes < data.length) {
                        const chunkIndex = i / BLE_CHUNK_SIZE + 1;
                        const pauseMs = mode === 'withoutResponse'
                            ? (chunkIndex % 20 === 0 ? 45 : 20)
                            : (chunkIndex % 20 === 0 ? 30 : 10);
                        await delay(pauseMs);
                    }
                }
                return;
            } catch (err) {
                btCharacteristic = null;
                const canRetry = sentBytes === 0 && isBtDisconnectError(err) && attempt < maxWriteAttempts;
                if (canRetry) {
                    safeGattDisconnect(btDevice);
                    await delay(350);
                    continue;
                }
                if (isBtDisconnectError(err)) {
                    throw new Error(
                        'Koneksi Bluetooth ke printer terputus (GATT disconnected). Pastikan printer menyala dan dekat dengan tablet, lalu coba lagi atau hubungkan ulang.'
                    );
                }
                throw err;
            }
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

async function usbConnect(forcePick = false) {
    if (usbDevice && usbDevice.opened && usbEndpoint && !forcePick) return;

    if (!usbDevice && !forcePick) {
        await restoreUsbPrinter();
    }

    if (!usbDevice || forcePick) {
        usbDevice = await navigator.usb.requestDevice({ filters: [] });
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
                if (e?.name === 'NetworkError' || e?.name === 'SecurityError') {
                    throw new Error('Port USB sedang dipakai driver printer sistem. Gunakan mode "Dialog cetak peramban" untuk mencetak lewat driver USB tersebut.');
                }
                throw e;
            }
            usbEndpoint = alt.endpoints.find((e) => e.direction === 'out' && e.type === 'bulk').endpointNumber;
            return;
        }
    }

    throw new Error('Perangkat USB ini tidak punya jalur cetak yang dikenali.');
}

async function usbWrite(data) {
    await usbConnect();
    const chunk = 4096;
    for (let i = 0; i < data.length; i += chunk) {
        await usbDevice.transferOut(usbEndpoint, data.slice(i, i + chunk));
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

function browserPrint(receipt, outletName, width, format = null, outletAddress = null) {
    const cols = width === 80 ? 48 : 32;
    const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/"/g, '&quot;');
    const headerImg = format?.headerImageUrl
        ? `<div style="text-align:center;margin-bottom:2mm"><img src="${esc(format.headerImageUrl)}" alt="" style="max-width:100%;max-height:20mm;object-fit:contain"></div>`
        : '';
    const body = receiptLines(receipt, outletName, cols, format, outletAddress)
        .map((r) => `<div style="text-align:${r.align ?? 'left'};font-weight:${r.bold ? 700 : 400};font-size:${r.big ? '1.3em' : '1em'}">${esc(r.text) || '&nbsp;'}</div>`)
        .join('');
    const html = `<!doctype html><html><head><meta charset="utf-8"><title>Struk ${esc(receipt.invoiceNo)}</title>
<style>@page{size:${width}mm auto;margin:2mm}body{margin:0;width:${width - 4}mm;font-family:'Courier New',monospace;font-size:11px;line-height:1.25;white-space:pre}</style></head><body>${headerImg}${body}</body></html>`;

    return printHtmlViaIframe(html);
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
    if (mode === 'bluetooth') {
        await btConnect(true);
        return btDevice?.name || 'Printer Bluetooth';
    }
    if (mode === 'usb') {
        await usbConnect(true);
        return usbDevice?.productName || 'Printer USB';
    }

    return mode === 'preview' ? 'Pratinjau di layar' : 'Dialog cetak peramban';
}

export function pairedPrinterName(mode) {
    if (mode === 'bluetooth') return btDevice?.name ?? null;
    if (mode === 'usb') return usbDevice?.productName ?? null;

    if (mode === 'preview') return 'Pratinjau di layar';

    return mode === 'browser' ? 'Dialog cetak peramban' : null;
}

/** Cetak struk sesuai pengaturan. Melempar error berpesan jelas bila gagal (kasir bisa memilih printer lain / lanjut tanpa struk). */
export async function printReceipt(receipt, outletName, settings = loadPrinterSettings(), format = null, outletAddress = null) {
    // Mode pratinjau tidak mencetak: tampilan struk ditangani pemanggil (ReceiptDialog / Pengaturan Printer).
    if (settings.mode === 'preview') return;

    const openDrawer = Boolean(settings.cashDrawer) && receipt?.paymentMethod === 'tunai';
    const escPosOptions = { openDrawer, drawerPin: settings.drawerPin, format, outletAddress };

    if (settings.mode === 'bluetooth') {
        if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
        await btWrite(await buildEscPos(receipt, outletName, settings.width, escPosOptions));
        return;
    }

    if (settings.mode === 'usb') {
        if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
        await usbWrite(await buildEscPos(receipt, outletName, settings.width, escPosOptions));
        return;
    }

    await browserPrint(receipt, outletName, settings.width, format, outletAddress);
}

/** Kirim perintah buka laci kas (cash drawer) sesuai mode printer yang aktif. */
export async function openCashDrawer(settings = loadPrinterSettings()) {
    if (settings.mode === 'preview') {
        throw new Error('Printer belum dipilih. Pilih USB, Bluetooth, atau Dialog cetak peramban di Pengaturan Printer.');
    }

    if (settings.mode === 'bluetooth') {
        if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
        await btWrite(buildCashDrawerKick(settings.drawerPin));
        return;
    }

    if (settings.mode === 'usb') {
        if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
        await usbWrite(buildCashDrawerKick(settings.drawerPin));
        return;
    }

    await browserPrintDrawerSlip(settings.width);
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
