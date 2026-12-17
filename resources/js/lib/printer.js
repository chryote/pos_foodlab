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
        };
    } catch {
        return { mode: fallback, width: 58 };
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
export function receiptLines(receipt, outletName, cols) {
    const date = new Date(receipt.createdAt);
    const rows = [];
    const add = (text = '', opts = {}) => rows.push({ text, ...opts });
    const rule = '-'.repeat(cols);

    add(outletName, { align: 'center', bold: true, big: true });
    add('Kopi Booth', { align: 'center' });
    add(rule);
    add(`${date.toLocaleDateString('id-ID', { day: '2-digit', month: 'short', year: 'numeric' })} ${date.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })}`);
    add(`Invoice: ${receipt.invoiceNo}`);
    add(`Kasir  : ${receipt.kasir}`);
    add(`Antrian: #${String(receipt.queueNo).padStart(3, '0')}`, { bold: true });
    add(rule);
    for (const it of receipt.items) {
        for (const w of wrap(it.name, cols)) add(w);
        add(pad(`  ${it.qty} x ${rupiah(it.price)}`, rupiah(it.price * it.qty), cols));
    }
    add(rule);
    if (receipt.paymentMethod === 'kupon') {
        add(pad('TOTAL', rupiah(receipt.total), cols), { bold: true });
        add(pad(`Kupon ${receipt.couponCode ?? ''}`.trim(), `-${rupiah(receipt.total)}`, cols));
        add(pad('BAYAR', rupiah(0), cols), { bold: true });
    } else {
        add(pad('TOTAL', rupiah(receipt.total), cols), { bold: true });
        add(pad('Tunai', rupiah(receipt.tunaiDibayar), cols));
        add(pad('Kembalian', rupiah(receipt.kembalian), cols));
    }
    add(rule);
    add('Terima kasih!', { align: 'center' });
    add('Selamat menikmati', { align: 'center' });

    return rows;
}

/** Byte ESC/POS untuk struk. */
export function buildEscPos(receipt, outletName, width = 58) {
    const cols = width === 80 ? 48 : 32;
    const bytes = [ESC, 0x40]; // inisialisasi
    const push = (...b) => bytes.push(...b);
    const text = (t) => {
        for (const ch of t) bytes.push(ch.charCodeAt(0) & 0x7f);
    };

    for (const row of receiptLines(receipt, outletName, cols)) {
        push(ESC, 0x61, row.align === 'center' ? 1 : row.align === 'right' ? 2 : 0);
        push(ESC, 0x45, row.bold ? 1 : 0);
        push(GS, 0x21, row.big ? 0x11 : 0x00);
        // Judul besar memakai lebar ganda: potong supaya tidak membungkus.
        text(row.big ? ascii(row.text).slice(0, Math.floor(cols / 2)) : ascii(row.text).slice(0, cols));
        push(LF);
    }
    push(ESC, 0x45, 0, GS, 0x21, 0x00, ESC, 0x61, 0);
    push(LF, LF, LF); // tarik kertas
    push(GS, 0x56, 0x42, 0x00); // potong (diabaikan printer tanpa pemotong)

    return new Uint8Array(bytes);
}

// ---------------------------------------------------------------- Bluetooth

const BLE_SERVICES = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
    '0000ff00-0000-1000-8000-00805f9b34fb',
    '0000fff0-0000-1000-8000-00805f9b34fb',
    '0000ffe0-0000-1000-8000-00805f9b34fb',
];

let btDevice = null;
let btCharacteristic = null;

async function btConnect(forcePick = false) {
    if (btDevice && btDevice.gatt?.connected && btCharacteristic && !forcePick) return btCharacteristic;

    if (!btDevice || forcePick) {
        btDevice = await navigator.bluetooth.requestDevice({ acceptAllDevices: true, optionalServices: BLE_SERVICES });
        btCharacteristic = null;
    }

    const server = await btDevice.gatt.connect();
    const services = await server.getPrimaryServices();
    for (const service of services) {
        const chars = await service.getCharacteristics();
        const writable = chars.find((c) => c.properties.write || c.properties.writeWithoutResponse);
        if (writable) {
            btCharacteristic = writable;
            return btCharacteristic;
        }
    }

    throw new Error('Printer Bluetooth ini tidak punya jalur tulis yang dikenali. Coba mode USB atau dialog cetak.');
}

async function btWrite(data) {
    const characteristic = await btConnect();
    const chunk = 100;
    for (let i = 0; i < data.length; i += chunk) {
        const part = data.slice(i, i + chunk);
        if (characteristic.properties.writeWithoutResponse) {
            await characteristic.writeValueWithoutResponse(part);
        } else {
            await characteristic.writeValue(part);
        }
        await new Promise((r) => setTimeout(r, 20));
    }
}

// ---------------------------------------------------------------- USB

let usbDevice = null;
let usbEndpoint = null;

async function usbConnect(forcePick = false) {
    if (usbDevice && usbDevice.opened && usbEndpoint && !forcePick) return;

    if (!usbDevice || forcePick) {
        usbDevice = await navigator.usb.requestDevice({ filters: [] });
        usbEndpoint = null;
    }

    if (!usbDevice.opened) await usbDevice.open();
    if (usbDevice.configuration === null) await usbDevice.selectConfiguration(1);

    for (const iface of usbDevice.configuration.interfaces) {
        const alt = iface.alternates.find((a) => a.endpoints.some((e) => e.direction === 'out' && e.type === 'bulk'));
        if (alt) {
            await usbDevice.claimInterface(iface.interfaceNumber);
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

function browserPrint(receipt, outletName, width) {
    return new Promise((resolve, reject) => {
        const cols = width === 80 ? 48 : 32;
        const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;');
        const body = receiptLines(receipt, outletName, cols)
            .map((r) => `<div style="text-align:${r.align ?? 'left'};font-weight:${r.bold ? 700 : 400};font-size:${r.big ? '1.3em' : '1em'}">${esc(r.text) || '&nbsp;'}</div>`)
            .join('');
        const html = `<!doctype html><html><head><meta charset="utf-8"><title>Struk ${esc(receipt.invoiceNo)}</title>
<style>@page{size:${width}mm auto;margin:2mm}body{margin:0;width:${width - 4}mm;font-family:'Courier New',monospace;font-size:11px;line-height:1.25;white-space:pre}</style></head><body>${body}</body></html>`;

        const frame = document.createElement('iframe');
        frame.style.cssText = 'position:fixed;right:0;bottom:0;width:0;height:0;border:0';
        document.body.appendChild(frame);
        const cleanup = () => setTimeout(() => frame.remove(), 1000);

        frame.onload = () => {
            try {
                frame.contentWindow.addEventListener('afterprint', () => {
                    cleanup();
                    resolve();
                });
                frame.contentWindow.focus();
                frame.contentWindow.print();
                // Beberapa peramban tidak memicu afterprint: anggap selesai setelah dialog ditutup.
                setTimeout(resolve, 1500);
            } catch (e) {
                cleanup();
                reject(e);
            }
        };
        frame.srcdoc = html;
    });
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
export async function printReceipt(receipt, outletName, settings = loadPrinterSettings()) {
    // Mode pratinjau tidak mencetak: tampilan struk ditangani pemanggil (ReceiptDialog / Pengaturan Printer).
    if (settings.mode === 'preview') return;

    if (settings.mode === 'bluetooth') {
        if (!printerSupport().bluetooth) throw new Error('Peramban ini tidak mendukung Bluetooth. Gunakan Chrome/Edge atau pilih mode lain.');
        await btWrite(buildEscPos(receipt, outletName, settings.width));
        return;
    }

    if (settings.mode === 'usb') {
        if (!printerSupport().usb) throw new Error('Peramban ini tidak mendukung USB. Gunakan Chrome/Edge atau pilih mode lain.');
        await usbWrite(buildEscPos(receipt, outletName, settings.width));
        return;
    }

    await browserPrint(receipt, outletName, settings.width);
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
