import { useEffect, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import {
    CloudRainIcon,
    SunIcon,
    PrinterIcon,
    LayoutDashboardIcon,
    PackagePlusIcon,
    ArchiveIcon,
    DoorClosedIcon,
    LogOutIcon,
    BanknoteIcon,
    CircleCheckIcon,
    CoffeeIcon,
    CupSodaIcon,
    QrCodeIcon,
    SandwichIcon,
    UtensilsIcon,
    TicketIcon,
    SettingsIcon,
    EllipsisIcon,
    EyeIcon,
    EyeOffIcon,
    UserIcon,
    SearchIcon,
    XIcon,
    LayoutGridIcon,
    Trash2Icon,
    UserRoundPlusIcon,
    WifiOffIcon,
    RefreshCwIcon,
    CloudUploadIcon,
} from 'lucide-react';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import HeaderClock from '@/components/Pos/HeaderClock';
import FaceCapture from '@/components/Pos/FaceCapture';
import PrinterSettings from '@/components/Pos/PrinterSettings';
import StrukPaper from '@/components/Pos/StrukPaper';
import { makeIdempotencyKey } from '@/lib/idempotency';
import {
    clearOfflineStartedAt,
    clearPosSnapshot,
    clearSwPosShell,
    computeRemainingPortions,
    enqueueOfflineOrder,
    enqueueOfflinePrintSkip,
    getOfflineStartedAt,
    getPendingOrders,
    loadPosSnapshot,
    markOfflineStarted,
    reportConnectivityEvent,
    savePosSnapshot,
    syncOfflineOrders,
    warmPosMedia,
} from '@/lib/offlinePos';
import { loadPrinterSettings, openCashDrawer, printReceipt, restoreBluetoothPrinter, restoreUsbPrinter } from '@/lib/printer';
import ChangelogFab, {
    CHANGELOG_FAB_VISIBILITY_KEY,
    updateChangelogFabVisibility,
} from '@/components/Pos/ChangelogFab';

function fmt(n) {
    return 'Rp' + Math.round(n).toLocaleString('id-ID');
}

const WIB_TIME_FORMATTER = new Intl.DateTimeFormat('en-US', {
    timeZone: 'Asia/Jakarta',
    weekday: 'short',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
});

const WEEKDAY_ISO_MAP = {
    Mon: 1,
    Tue: 2,
    Wed: 3,
    Thu: 4,
    Fri: 5,
    Sat: 6,
    Sun: 7,
};

function getWibClock(serverOffsetMs = 0) {
    const parts = WIB_TIME_FORMATTER.formatToParts(new Date(Date.now() + serverOffsetMs));
    const values = Object.fromEntries(parts.map((part) => [part.type, part.value]));

    return {
        dayIso: WEEKDAY_ISO_MAP[values.weekday] ?? 1,
        hhmm: `${values.hour ?? '00'}:${values.minute ?? '00'}`,
    };
}

function isWithinAvailableWindow(schedule, wibClock) {
    const { dayIso, hhmm } = wibClock;
    const from = schedule.from;
    const until = schedule.until ?? null;
    const days = Array.isArray(schedule.days) ? schedule.days : [];
    const matchesDay = (targetDay) => days.length === 0 || days.includes(targetDay);

    if (until === null) {
        return matchesDay(dayIso) && hhmm >= from;
    }

    if (from === until) {
        return matchesDay(dayIso);
    }

    if (from < until) {
        return matchesDay(dayIso) && hhmm >= from && hhmm < until;
    }

    if (hhmm >= from) {
        return matchesDay(dayIso);
    }

    if (hhmm < until) {
        const yesterdayIso = dayIso === 1 ? 7 : dayIso - 1;
        return matchesDay(yesterdayIso);
    }

    return false;
}

function isProductScheduledOut(product, wibClock) {
    if (Array.isArray(product.availableSchedules) && product.availableSchedules.length > 0) {
        return !product.availableSchedules.some((schedule) => isWithinAvailableWindow(schedule, wibClock));
    }

    return Boolean(product.scheduledUnavailable);
}

function formatScheduleTooltip(schedules = []) {
    if (!Array.isArray(schedules) || schedules.length === 0) {
        return 'Menu tidak dapat dijual (di luar jam tersedia).';
    }

    const windows = schedules.map((s) => (s.until ? `${s.from}–${s.until} WIB` : `mulai ${s.from} WIB`));

    return `Tersedia pukul ${windows.join(', ')}`;
}

/**
 * Placeholder visual per kategori — tampil sebagai fallback ketika foto produk
 * (`product.imageUrl`) belum diunggah atau gagal dimuat.
 */
function categoryVisual(categoryName = '') {
    const name = categoryName.toLowerCase();
    if (name.includes('non')) {
        return { Icon: CupSodaIcon, className: 'bg-primary/10 text-primary' };
    }
    if (name.includes('kopi')) {
        return { Icon: CoffeeIcon, className: 'bg-amber-500/15 text-amber-700' };
    }
    if (name.includes('snack')) {
        // CookieIcon terlihat seperti stopwatch di ukuran kecil (titik-titik choco
        // chip-nya hilang) — SandwichIcon siluetnya lebih jelas di size-5.
        return { Icon: SandwichIcon, className: 'bg-success/10 text-success' };
    }
    return { Icon: UtensilsIcon, className: 'bg-muted text-muted-foreground' };
}

function ProductThumb({ product, CategoryIcon, categoryTint }) {
    const [failed, setFailed] = useState(false);

    useEffect(() => {
        setFailed(false);
    }, [product.imageUrl]);

    if (product.imageUrl && !failed) {
        return (
            <img
                src={product.imageUrl}
                alt={product.name}
                loading="lazy"
                onError={() => setFailed(true)}
                className="h-16 w-full rounded-lg object-cover ring-1 ring-border/60"
            />
        );
    }

    return (
        <div className={`flex size-10 items-center justify-center rounded-lg ${categoryTint}`}>
            <CategoryIcon className="size-5" />
        </div>
    );
}

function BukaShiftDialog() {
    const [modal, setModal] = useState('');
    const [processing, setProcessing] = useState(false);

    function submit() {
        const value = Number(modal);
        if (!value || value <= 0) return;
        setProcessing(true);
        router.post(
            route('pos.shift.store'),
            { modal_awal: value },
            { onFinish: () => setProcessing(false) }
        );
    }

    return (
        <Dialog open modal={false} onOpenChange={() => {}}>
            <DialogContent showCloseButton={false}>
                <DialogHeader>
                    <DialogTitle>Catat Modal Awal Outlet</DialogTitle>
                    <DialogDescription>
                        Catat modal kas awal untuk outlet ini sekali saja. Shift berikutnya akan otomatis memakai modal dari tutup shift.
                    </DialogDescription>
                </DialogHeader>
                <div className="flex gap-2">
                    <Button variant="outline" className="flex-1" onClick={() => setModal('100000')}>
                        Rp100.000
                    </Button>
                    <Button variant="outline" className="flex-1" onClick={() => setModal('300000')}>
                        Rp300.000
                    </Button>
                </div>
                <div className="flex flex-col gap-2">
                    <Label htmlFor="modal">Atau nominal lain</Label>
                    <Input
                        id="modal"
                        inputMode="numeric"
                        value={modal}
                        onChange={(e) => setModal(e.target.value.replace(/\D/g, ''))}
                    />
                </div>
                <DialogFooter>
                    <Button disabled={!modal || Number(modal) <= 0 || processing} onClick={submit}>
                        Mulai Shift
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function AddConfirmDialog({ product, maxQty = null, onConfirm, onClose }) {
    const [qty, setQty] = useState(1);

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <div className="flex items-center gap-3">
                        {product.imageUrl && (
                            <img
                                src={product.imageUrl}
                                alt={product.name}
                                className="size-12 shrink-0 rounded-lg object-cover ring-1 ring-border"
                            />
                        )}
                        <div>
                            <DialogTitle>Konfirmasi Tambah Item</DialogTitle>
                            <DialogDescription>
                                {product.name} &middot; {fmt(product.price)}
                            </DialogDescription>
                        </div>
                    </div>
                </DialogHeader>
                <div className="flex items-center justify-between">
                    <span className="text-sm text-muted-foreground">Jumlah</span>
                    <div className="flex items-center gap-3">
                        <Button variant="outline" size="icon-touch" onClick={() => setQty((q) => Math.max(1, q - 1))}>
                            -
                        </Button>
                        <span className="w-6 text-center font-semibold">{qty}</span>
                        <Button variant="outline" size="icon-touch" disabled={maxQty !== null && qty >= maxQty} onClick={() => setQty((q) => q + 1)}>
                            +
                        </Button>
                    </div>
                </div>
                {maxQty !== null && (
                    <p className="text-[13px] text-muted-foreground">Stok bahan cukup untuk {maxQty} porsi lagi.</p>
                )}
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        onClick={() => {
                            onConfirm(product, qty);
                            onClose();
                        }}
                    >
                        Ya, Tambahkan &mdash; {fmt(product.price * qty)}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

/**
 * Numpad besar khusus layar sentuh — dipakai untuk nominal tunai (input paling
 * sering diketik tiap transaksi) supaya kasir tidak bolak-balik ke keyboard OS.
 */
function Numpad({ value, onChange }) {
    function press(key) {
        if (key === 'back') {
            onChange(value.slice(0, -1));
        } else if (key === 'clear') {
            onChange('');
        } else {
            onChange((value + key).replace(/^0+(?=\d)/, ''));
        }
    }

    const keys = ['1', '2', '3', '4', '5', '6', '7', '8', '9', 'clear', '0', 'back'];

    return (
        <div className="grid grid-cols-3 gap-2 short:gap-1.5">
            {keys.map((k) => (
                <Button
                    key={k}
                    type="button"
                    variant="outline"
                    className="h-12 text-lg short:h-10"
                    onClick={() => press(k)}
                >
                    {k === 'back' ? '⌫' : k === 'clear' ? 'C' : k}
                </Button>
            ))}
        </div>
    );
}

function PaymentDialog({ open, initialMethod = 'tunai', total, onClose, onSubmit, errors, processing, receiptFormat = null }) {
    const [method, setMethod] = useState(initialMethod);
    const [tunai, setTunai] = useState('');
    const [kupon, setKupon] = useState('');

    const paid = tunai === '' ? null : Number(tunai);
    const kembalian = paid !== null ? paid - total : null;
    const canPay =
        method === 'kupon'
            ? /^\d{4}$/.test(kupon.trim())
            : method === 'qris'
              ? total > 0
              : paid !== null && paid >= total;
    const quickAmounts = [50000, 100000, 150000, 200000].filter((v) => v > total).slice(0, 3);

    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            {/*
              * Tinggi dialog ini ~768 px: di layar pendek (tablet landscape + bilah peramban, 540-720 px) dulu terpotong atas-bawah tanpa
              * bisa digulir. Kini: isi bisa digulir, tombol "Selesaikan Pembayaran" menempel di dasar (selalu terlihat), jarak/tombol
              * dipadatkan di `short:` (<=760 px), dan di `tiny:` (<=620 px) disusun dua kolom (ringkasan kiri, numpad kanan).
              */}
            <DialogContent data-testid="dialog-bayar" className="flex flex-col gap-0 overflow-hidden p-0 tiny:sm:max-w-2xl">
                <div className="flex min-h-0 flex-1 flex-col gap-3 overflow-y-auto p-4 short:gap-2 short:p-3">
                    <DialogHeader>
                        <DialogTitle>{method === 'kupon' ? 'Pembayaran Kupon' : method === 'qris' ? 'Pembayaran QRIS' : 'Pembayaran Tunai'}</DialogTitle>
                        <DialogDescription className="sr-only">Total belanja {fmt(total)}</DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-col gap-3 short:gap-2 tiny:flex-row">
                        {/* Kolom kiri: di layar biasa "contents" (anak-anaknya ikut urutan `order-*` di kolom tunggal). */}
                        <div className="contents tiny:flex tiny:flex-1 tiny:flex-col tiny:gap-2">
                            <div className="order-1 flex items-baseline justify-between rounded-xl bg-primary/10 px-4 py-3 short:py-2">
                                <span className="text-sm font-medium text-primary">Total belanja</span>
                                <span className="text-3xl font-extrabold tracking-tight text-primary short:text-2xl">{fmt(total)}</span>
                            </div>
                            <div className="order-2 grid grid-cols-3 gap-2">
                                <Button className="short:h-10" variant={method === 'tunai' ? 'default' : 'outline'} onClick={() => setMethod('tunai')}>
                                    <BanknoteIcon className="size-4" />
                                    Tunai
                                </Button>
                                <Button className="short:h-10" variant={method === 'qris' ? 'default' : 'outline'} onClick={() => setMethod('qris')}>
                                    <QrCodeIcon className="size-4" />
                                    QRIS
                                </Button>
                                <Button className="short:h-10" variant={method === 'kupon' ? 'default' : 'outline'} onClick={() => setMethod('kupon')}>
                                    <TicketIcon className="size-4" />
                                    Kupon
                                </Button>
                            </div>
                            {method === 'tunai' ? (
                                <>
                                    <div className="order-3 grid grid-cols-2 gap-2 short:grid-cols-4 tiny:grid-cols-2">
                                        <Button className="short:h-10" variant="outline" onClick={() => setTunai(String(total))}>
                                            Uang Pas
                                        </Button>
                                        {quickAmounts.map((v) => (
                                            <Button className="short:h-10" key={v} variant="outline" onClick={() => setTunai(String(v))}>
                                                {fmt(v)}
                                            </Button>
                                        ))}
                                    </div>
                                    <div className="order-4 flex flex-col gap-2 short:gap-1">
                                        <Label htmlFor="tunai">Atau nominal lain</Label>
                                        <Input
                                            id="tunai"
                                            className="short:h-10"
                                            inputMode="numeric"
                                            value={tunai}
                                            onChange={(e) => setTunai(e.target.value.replace(/\D/g, ''))}
                                            readOnly
                                            autoFocus
                                        />
                                    </div>
                                    <div className="order-6 flex items-baseline justify-between border-t border-border pt-3 short:pt-2">
                                        <span className="text-sm text-muted-foreground">Kembalian</span>
                                        <span className={`text-2xl font-bold short:text-xl ${paid !== null && kembalian < 0 ? 'text-destructive' : 'text-success'}`}>
                                            {paid === null ? '-' : kembalian < 0 ? `Kurang ${fmt(Math.abs(kembalian))}` : fmt(kembalian)}
                                        </span>
                                    </div>
                                    {errors.tunai_dibayar && <p className="order-7 text-sm text-destructive">{errors.tunai_dibayar}</p>}
                                </>
                            ) : method === 'qris' ? (
                                <div className="order-3 flex flex-col gap-3 rounded-xl border border-border bg-muted/40 p-4">
                                    <div className="flex items-center justify-between gap-2">
                                        <div className="flex items-center gap-2 font-semibold">
                                            <QrCodeIcon className="size-5 text-primary" />
                                            <span>QRIS lain-lain</span>
                                        </div>
                                        <span className="rounded-full bg-amber-500/15 px-2.5 py-0.5 text-xs font-semibold text-amber-700">
                                            Sebelum integrasi Midtrans
                                        </span>
                                    </div>
                                    {receiptFormat?.qrisImageUrl && (
                                        <div className="flex justify-center rounded-lg border border-border bg-white p-3">
                                            <img
                                                src={receiptFormat.qrisImageUrl}
                                                alt="QRIS pembayaran"
                                                className="max-h-56 max-w-full object-contain short:max-h-40"
                                            />
                                        </div>
                                    )}
                                    <div className="flex items-baseline justify-between border-t border-border pt-3 text-sm">
                                        <span className="text-muted-foreground">Nominal QRIS</span>
                                        <span className="text-lg font-bold tabular-nums">{fmt(total)}</span>
                                    </div>
                                    {errors.payment_method && <p className="text-sm text-destructive">{errors.payment_method}</p>}
                                </div>
                            ) : (
                                <div className="order-3 flex flex-col gap-2">
                                    <Label htmlFor="kupon">Kode kupon</Label>
                                    <Input
                                        id="kupon"
                                        autoFocus
                                        inputMode="numeric"
                                        maxLength={4}
                                        autoComplete="off"
                                        placeholder="1234"
                                        value={kupon}
                                        onChange={(e) => setKupon(e.target.value.replace(/\D/g, '').slice(0, 4))}
                                    />
                                    <p className="text-[13px] text-muted-foreground">
                                        Kupon menggantikan seluruh total ({fmt(total)}) sesuai batas jumlah menu dan kuota pakai pada kode kupon, tampil Rp0 di kas.
                                    </p>
                                    {errors.coupon_code && <p className="text-sm text-destructive">{errors.coupon_code}</p>}
                                </div>
                            )}
                        </div>
                        {method === 'tunai' && (
                            <div className="order-5 tiny:w-5/12 tiny:shrink-0">
                                <Numpad value={tunai} onChange={setTunai} />
                            </div>
                        )}
                    </div>
                </div>
                <div className="flex shrink-0 flex-col-reverse gap-2 rounded-b-xl border-t bg-muted/50 p-4 sm:flex-row sm:justify-end short:p-3">
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        size="lg"
                        className="flex-1 sm:flex-none"
                        disabled={!canPay || processing}
                        onClick={() =>
                            method === 'kupon'
                                ? onSubmit({ method, coupon: kupon })
                                : method === 'qris'
                                  ? onSubmit({ method, detail: 'QRIS lain-lain' })
                                  : onSubmit({ method, tunai: paid })
                        }
                    >
                        <CircleCheckIcon className="size-4" />
                        Selesaikan Pembayaran
                    </Button>
                </div>
            </DialogContent>
        </Dialog>
    );
}

function ReceiptDialog({ receipt, outletId, outletName, outletAddress, printerDefault, receiptFormat, isOnline = true, onNewTransaction, onOpenPrinterSettings }) {
    const [printed, setPrinted] = useState(false);
    const [printing, setPrinting] = useState(false);
    const [printError, setPrintError] = useState(null);
    const [showPreview, setShowPreview] = useState(false);

    if (!receipt) return null;

    // Dibaca ulang tiap render: pilihan bisa berubah lewat Pengaturan Printer saat dialog ini terbuka.
    const settings = loadPrinterSettings(printerDefault);
    // Tanpa printer (masa review): struk tampil di layar dan "Transaksi Baru" langsung aktif; aturan "cetak dulu" hanya untuk printer asli.
    const preview = settings.mode === 'preview';

    async function doPrint() {
        setPrinting(true);
        setPrintError(null);
        try {
            await printReceipt(receipt, outletName, settings, receiptFormat, outletAddress);
            setPrinted(true);
            toast.success('Struk dicetak.');
        } catch (e) {
            // Dialog cetak yang dibatalkan bukan kegagalan printer; selain itu tampilkan pesannya.
            setPrintError(e?.message || 'Struk gagal dicetak.');
        } finally {
            setPrinting(false);
        }
    }

    async function doOpenDrawer() {
        setPrinting(true);
        setPrintError(null);
        try {
            await openCashDrawer(settings);
            toast.success('Perintah buka laci dikirim.');
        } catch (e) {
            if (e?.name !== 'NotFoundError') setPrintError(e?.message || 'Gagal membuka laci kas.');
        } finally {
            setPrinting(false);
        }
    }

    function skipPrint() {
        // Printer rusak/habis kertas: boleh lanjut, tetapi tercatat di log agar bisa ditinjau Pusat.
        if (receipt.isOffline || !isOnline) {
            enqueueOfflinePrintSkip({ outletId, invoiceNo: receipt.invoiceNo, reason: printError ?? '' });
            setPrinted(true);
            return;
        }
        router.post(route('pos.print-skip'), { invoice_no: receipt.invoiceNo, reason: printError ?? '' }, { preserveScroll: true, preserveState: true, only: [] });
        setPrinted(true);
    }

    return (
        <>
        <Dialog open onOpenChange={() => {}}>
            <DialogContent showCloseButton={false} className={!preview ? 'sm:max-w-md' : undefined}>
                <DialogHeader>
                    <DialogTitle>{receipt.isOffline ? 'Transaksi Disimpan Offline' : 'Pembayaran Berhasil'}</DialogTitle>
                    <DialogDescription>
                        {receipt.invoiceNo}
                        {receipt.isOffline ? ' · Menunggu sinkronisasi internet' : ''}
                    </DialogDescription>
                </DialogHeader>
                <div className="flex flex-col items-center gap-1 rounded-xl bg-primary/10 py-3">
                    <span className="text-[13px] font-medium text-primary">Nomor Antrian</span>
                    <span className="text-3xl font-extrabold text-primary">
                        #{String(receipt.queueNo).padStart(3, '0')}
                    </span>
                </div>
                <div className="flex flex-col gap-0.5 text-[13px] text-muted-foreground">
                    <div>
                        {new Date(receipt.createdAt).toLocaleDateString('id-ID', {
                            day: 'numeric',
                            month: 'long',
                            year: 'numeric',
                        })}{' '}
                        &middot;{' '}
                        {new Date(receipt.createdAt).toLocaleTimeString('id-ID', {
                            hour: '2-digit',
                            minute: '2-digit',
                        })}{' '}
                        &middot; Kasir: {receipt.kasir}
                    </div>
                </div>
                <div className="flex flex-col gap-1 border-t border-dashed border-border pt-3 text-sm">
                    {receipt.items.map((it, idx) => (
                        <div key={idx} className="flex justify-between">
                            <span className="text-muted-foreground">
                                {it.name} &times;{it.qty}
                            </span>
                            <span className="font-medium">{fmt(it.price * it.qty)}</span>
                        </div>
                    ))}
                </div>
                <div className="flex flex-col gap-1 border-t border-dashed border-border pt-3 text-sm">
                    <div className="flex justify-between font-semibold">
                        <span>Total</span>
                        <span>{fmt(receipt.total)}</span>
                    </div>
                    {receipt.paymentMethod === 'kupon' ? (
                        <div className="flex justify-between text-muted-foreground">
                            <span>Kupon {receipt.couponCode}</span>
                            <span>Rp0 tunai</span>
                        </div>
                    ) : receipt.paymentMethod === 'qris' ? (
                        <div className="flex justify-between text-muted-foreground">
                            <span>Metode Bayar</span>
                            <span>{receipt.paymentDetail || 'QRIS lain-lain'}</span>
                        </div>
                    ) : (
                        <>
                            <div className="flex justify-between text-muted-foreground">
                                <span>Tunai Dibayar</span>
                                <span>{fmt(receipt.tunaiDibayar)}</span>
                            </div>
                            <div className="flex justify-between font-semibold">
                                <span>Kembalian</span>
                                <span>{fmt(receipt.kembalian)}</span>
                            </div>
                        </>
                    )}
                </div>
                {!preview && printError && (
                    <div className="rounded-lg bg-destructive/10 p-3 text-sm text-destructive">
                        {printError}
                        <div className="mt-2 flex flex-wrap gap-2">
                            <Button size="sm" variant="outline" onClick={onOpenPrinterSettings}>
                                Pengaturan Printer
                            </Button>
                            <Button size="sm" variant="outline" onClick={skipPrint}>
                                Printer bermasalah — lanjut tanpa struk
                            </Button>
                        </div>
                    </div>
                )}
                {preview && (
                    <p className="text-[13px] text-muted-foreground" data-testid="preview-note">
                        Printer belum terhubung: struk ditampilkan sebagai pratinjau di layar.
                    </p>
                )}
                {!preview && !printed && !printError && (
                    <p className="text-[13px] text-muted-foreground">Cetak struk dulu sebelum transaksi baru.</p>
                )}
                <DialogFooter className={!preview ? 'flex-wrap' : undefined}>
                    {preview ? (
                        <Button variant="outline" data-testid="lihat-struk" onClick={() => setShowPreview(true)}>
                            <PrinterIcon className="size-4" />
                            Lihat Struk
                        </Button>
                    ) : (
                        <>
                            <Button variant="outline" disabled={printing} onClick={doPrint}>
                                <PrinterIcon className="size-4" />
                                {printing ? 'Mencetak…' : printed ? 'Cetak Ulang' : 'Cetak Struk'}
                            </Button>
                        </>
                    )}
                    <Button disabled={!preview && !printed} onClick={onNewTransaction}>
                        Transaksi Baru
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog open={showPreview} onOpenChange={setShowPreview}>
            <DialogContent data-testid="struk-preview" className="max-h-[90vh] overflow-y-auto sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Pratinjau Struk</DialogTitle>
                    <DialogDescription>Seperti inilah struk yang akan tercetak di printer thermal {settings.width} mm.</DialogDescription>
                </DialogHeader>
                <StrukPaper receipt={receipt} outletName={outletName} outletAddress={outletAddress} width={settings.width} format={receiptFormat} />
                <DialogFooter>
                    <Button onClick={() => setShowPreview(false)}>Tutup</Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
        </>
    );
}

/**
 * Menu "Lainnya" (tombol ikon) di header: pengaturan printer dan keluar akun, dipisah dari tombol harian supaya
 * aksi berisiko (Keluar) tidak berdampingan dengan Antrian/Cuaca. Item "danger" tampil merah di bagian bawah.
 */
function MoreMenu({ items, label = 'Lainnya', icon: MenuIcon = EllipsisIcon, dataSorot }) {
    const [open, setOpen] = useState(false);
    const ref = useRef(null);

    useEffect(() => {
        if (!open) return undefined;
        const close = (e) => {
            if (e.type === 'keydown' ? e.key === 'Escape' : !ref.current?.contains(e.target)) setOpen(false);
        };
        document.addEventListener('pointerdown', close);
        document.addEventListener('keydown', close);

        return () => {
            document.removeEventListener('pointerdown', close);
            document.removeEventListener('keydown', close);
        };
    }, [open]);

    return (
        <div ref={ref} className="relative">
            <Button
                variant="outline"
                size="icon-xs"
                className="sm:size-11"
                aria-label={label}
                title={label}
                data-sorot={dataSorot ?? (label === 'Lainnya' ? 'menu-lainnya' : undefined)}
                aria-haspopup="menu"
                aria-expanded={open}
                onClick={() => setOpen((o) => !o)}
            >
                <MenuIcon className="size-4 sm:size-5" />
            </Button>
            {open && (
                <div role="menu" className="absolute right-0 top-full z-40 mt-2 w-64 rounded-xl border border-border bg-card p-1.5 shadow-lg">
                    {items.map((it, idx) => (
                        <div key={it.label}>
                            {it.danger && idx > 0 && <div className="my-1.5 border-t border-border" />}
                            <button
                                role="menuitem"
                                type="button"
                                data-sorot={it.dataSorot}
                                onClick={() => {
                                    setOpen(false);
                                    it.onSelect();
                                }}
                                className={`flex h-12 w-full items-center gap-3 rounded-lg px-3 text-left text-[15px] font-medium hover:bg-muted ${it.danger ? 'text-destructive' : ''}`}
                            >
                                <it.icon className="size-5 shrink-0" />
                                {it.label}
                            </button>
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

function fmtClock(iso) {
    return iso
        ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
        : '';
}

function AttendanceButton({ onClick }) {
    return (
        <Button
            variant="outline"
            size="icon-xs"
            className="shrink-0 sm:h-9 sm:w-auto sm:gap-1.5 sm:px-2"
            aria-label="Presensi outlet"
            title="Presensi outlet (daftar bertugas, ganti kasir, tambah presensi)"
            data-sorot="tombol-absensi"
            onClick={onClick}
        >
            <UserRoundPlusIcon className="size-4" />
            <span className="hidden sm:inline">Presensi</span>
        </Button>
    );
}

function OtherKasirAttendanceDialog({
    open,
    onOpenChange,
    shiftCrew = [],
    availableStaff = [],
    kasirs = [],
    selfAttendance = null,
}) {
    const { props } = usePage();
    const [selectedDutyId, setSelectedDutyId] = useState('');
    const [selectedAddId, setSelectedAddId] = useState('');
    const [processing, setProcessing] = useState(false);
    const errors = props.errors ?? {};

    const dutyList = shiftCrew.length > 0
        ? shiftCrew
        : [
              ...(selfAttendance ? [{ ...selfAttendance, shiftRole: 'kasir', isSelf: true }] : []),
              ...kasirs.map((k) => ({ ...k, shiftRole: 'barista' })),
          ];

    const selectedDuty = dutyList.find((employee) => String(employee.id) === selectedDutyId);
    const selectedAdd = availableStaff.find((employee) => String(employee.id) === selectedAddId);
    const canSwitchToKasir = Boolean(
        selectedDuty && selectedDuty.shiftRole === 'barista' && selectedDuty.checkedIn && !selectedDuty.checkedOut
    );

    useEffect(() => {
        if (!open) {
            setSelectedDutyId('');
            setSelectedAddId('');
        }
    }, [open]);

    function submitCheckIn(photo) {
        if (!selectedAdd) return;
        setProcessing(true);
        const payload = { kasir_id: Number(selectedAddId) };
        if (photo) payload.photo = photo;
        router.post(
            route('pos.attendance.store'),
            payload,
            {
                forceFormData: Boolean(photo),
                onSuccess: () => {
                    setSelectedAddId('');
                    toast.success(`${selectedAdd.name} berhasil ditambahkan sebagai Barista.`);
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    function submitSwitchKasir() {
        if (!selectedDuty) return;
        setProcessing(true);
        router.post(
            route('pos.presensi.switch-kasir'),
            { kasir_id: Number(selectedDutyId) },
            {
                onSuccess: () => {
                    setSelectedDutyId('');
                    toast.success(`Kasir aktif diganti ke ${selectedDuty.name}.`);
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    return (
        <Dialog open={open} onOpenChange={onOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                <DialogHeader>
                    <DialogTitle>Menu Presensi</DialogTitle>
                    <DialogDescription>
                        Daftar karyawan bertugas pada shift ini. Ketuk Barista untuk ganti kasir atau tambah presensi karyawan. Absen pulang dilakukan setelah Tutup Shift.
                    </DialogDescription>
                </DialogHeader>

                <div className="flex flex-col gap-2">
                    <div className="text-sm font-medium">Daftar Karyawan Bertugas</div>
                    {dutyList.length > 0 ? (
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            {dutyList.map((employee) => {
                                const isSelected = String(employee.id) === selectedDutyId;
                                const isDone = Boolean(employee.checkedOut);
                                const isKasir = employee.shiftRole === 'kasir';

                                return (
                                    <button
                                        key={employee.id}
                                        type="button"
                                        disabled={processing || isDone}
                                        aria-pressed={isSelected}
                                        onClick={() => {
                                            setSelectedDutyId(isSelected ? '' : String(employee.id));
                                            setSelectedAddId('');
                                        }}
                                        className={`flex min-h-32 flex-col items-center justify-center gap-2 rounded-xl border px-3 py-4 text-center transition disabled:cursor-not-allowed disabled:opacity-60 ${
                                            isSelected
                                                ? 'border-primary bg-primary/5 ring-2 ring-primary'
                                                : isDone
                                                  ? 'border-emerald-500 bg-emerald-50 dark:bg-emerald-950'
                                                  : 'border-border bg-card hover:bg-muted'
                                        }`}
                                    >
                                        <span className={`flex size-11 items-center justify-center rounded-full text-base font-bold ${
                                            isKasir
                                                ? 'bg-primary text-primary-foreground'
                                                : isDone
                                                  ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100'
                                                  : 'bg-muted text-muted-foreground'
                                        }`}>
                                            {employee.name.charAt(0)}
                                        </span>
                                        <span className="line-clamp-2 text-sm font-medium leading-snug">
                                            {employee.name}
                                            {employee.isSelf ? ' (Anda)' : ''}
                                        </span>
                                        <div className="flex flex-wrap items-center justify-center gap-1">
                                            <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${
                                                isKasir
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100'
                                            }`}>
                                                {isKasir ? 'Kasir' : 'Barista'}
                                            </span>
                                            {employee.shiftLabel && (
                                                <span className="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-900 dark:bg-sky-900/50 dark:text-sky-100">
                                                    {employee.shiftLabel}
                                                </span>
                                            )}
                                        </div>
                                        {isDone ? (
                                            <span className="rounded-full bg-emerald-600 px-2 py-0.5 text-[11px] font-semibold text-white">
                                                Pulang {fmtClock(employee.checkedOutAt)}
                                            </span>
                                        ) : employee.checkedIn ? (
                                            <span className="text-[11px] text-muted-foreground">
                                                Hadir {fmtClock(employee.checkedInAt)}
                                            </span>
                                        ) : (
                                            <span className="text-[11px] text-muted-foreground">Belum absen foto</span>
                                        )}
                                    </button>
                                );
                            })}
                        </div>
                    ) : (
                        <p className="text-sm text-muted-foreground">Belum ada karyawan tercatat bertugas.</p>
                    )}
                </div>

                {selectedDuty && (
                    <div className="flex flex-col gap-3 rounded-xl border border-border bg-muted/30 p-3">
                        <div className="text-sm font-medium">
                            {selectedDuty.name} ({selectedDuty.shiftRole === 'kasir' ? 'Kasir' : 'Barista'})
                        </div>
                        {canSwitchToKasir ? (
                            <Button type="button" disabled={processing} onClick={submitSwitchKasir}>
                                Jadikan Kasir (Ganti Kasir)
                            </Button>
                        ) : (
                            <p className="text-xs text-muted-foreground">
                                Karyawan ini bertugas sebagai Kasir aktif. Absen pulang tersedia setelah Tutup Shift.
                            </p>
                        )}
                    </div>
                )}

                {availableStaff.length > 0 && (
                    <div className="flex flex-col gap-2 border-t border-border pt-3">
                        <div className="text-sm font-medium">Tambah Presensi Karyawan (Barista)</div>
                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-3">
                            {availableStaff.map((employee) => {
                                const isSelected = String(employee.id) === selectedAddId;

                                return (
                                    <button
                                        key={employee.id}
                                        type="button"
                                        disabled={processing}
                                        aria-pressed={isSelected}
                                        onClick={() => {
                                            setSelectedAddId(isSelected ? '' : String(employee.id));
                                            setSelectedDutyId('');
                                        }}
                                        className={`flex min-h-28 flex-col items-center justify-center gap-2 rounded-xl border px-3 py-3 text-center transition disabled:opacity-60 ${
                                            isSelected
                                                ? 'border-primary bg-primary/5 ring-2 ring-primary'
                                                : 'border-border bg-card hover:bg-muted'
                                        }`}
                                    >
                                        <span className="flex size-10 items-center justify-center rounded-full bg-muted text-sm font-bold text-muted-foreground">
                                            {employee.name.charAt(0)}
                                        </span>
                                        <span className="line-clamp-2 text-sm font-medium leading-snug">
                                            {employee.name}
                                        </span>
                                        {employee.shiftLabel && (
                                            <span className="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-900 dark:bg-sky-900/50 dark:text-sky-100">
                                                {employee.shiftLabel}
                                            </span>
                                        )}
                                        <span className="text-[11px] text-muted-foreground">
                                            {employee.checkedIn
                                                ? `Hadir ${fmtClock(employee.checkedInAt)}`
                                                : 'Belum hadir'}
                                        </span>
                                    </button>
                                );
                            })}
                        </div>
                        {selectedAdd && (
                            <div className="flex flex-col items-center gap-2 rounded-xl border border-border bg-muted/30 p-3 text-center">
                                {selectedAdd.checkedIn ? (
                                    <>
                                        <p className="text-xs text-muted-foreground">
                                            {selectedAdd.name} sudah presensi masuk pukul {fmtClock(selectedAdd.checkedInAt)}.
                                        </p>
                                        <Button type="button" disabled={processing} onClick={() => submitCheckIn()}>
                                            Tambahkan sebagai Barista
                                        </Button>
                                    </>
                                ) : (
                                    <>
                                        <p className="text-xs text-muted-foreground">
                                            Ambil foto kamera untuk mencatat presensi masuk <span className="font-medium text-foreground">{selectedAdd.name}</span>.
                                        </p>
                                        <FaceCapture
                                            key={`checkin-${selectedAdd.id}`}
                                            onCapture={submitCheckIn}
                                            buttonLabel="Ambil Foto Presensi"
                                            disabled={processing}
                                        />
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                )}

                {errors.kasir_id && <p className="text-sm text-destructive">{errors.kasir_id}</p>}
                {errors.photo && <p className="text-sm text-destructive">{errors.photo}</p>}
            </DialogContent>
        </Dialog>
    );
}

function OfflineStatusPill({ isOnline, pendingCount, syncing, authRequired, onClick }) {
    if (isOnline && pendingCount === 0 && !authRequired) {
        return null;
    }

    return (
        <Button
            type="button"
            variant="outline"
            size="xs"
            onClick={onClick}
            data-testid="offline-status-pill"
            className={`shrink-0 gap-1.5 sm:h-9 sm:px-2.5 ${
                !isOnline
                    ? 'border-destructive/50 bg-destructive/10 text-destructive hover:bg-destructive/15'
                    : authRequired
                      ? 'border-amber-500/60 bg-amber-500/15 text-amber-800 dark:text-amber-200'
                      : 'border-sky-500/50 bg-sky-500/10 text-sky-800 dark:text-sky-200'
            }`}
            title={
                !isOnline
                    ? `Mode offline${pendingCount > 0 ? ` · ${pendingCount} transaksi menunggu sinkronisasi` : ''}`
                    : `${pendingCount} transaksi offline menunggu sinkronisasi`
            }
        >
            {syncing ? (
                <RefreshCwIcon className="size-3.5 animate-spin" />
            ) : !isOnline ? (
                <WifiOffIcon className="size-3.5" />
            ) : (
                <CloudUploadIcon className="size-3.5" />
            )}
            <span>
                {!isOnline
                    ? pendingCount > 0
                        ? `Offline (${pendingCount})`
                        : 'Offline'
                    : syncing
                      ? 'Sinkron…'
                      : `${pendingCount} pending`}
            </span>
        </Button>
    );
}

function OfflineOrdersDialog({
    open,
    onOpenChange,
    pendingOrders,
    isOnline,
    syncing,
    authRequired,
    onSyncNow,
    outletName,
    outletAddress,
    printerDefault,
    receiptFormat,
}) {
    const [previewReceipt, setPreviewReceipt] = useState(null);
    const [printingKey, setPrintingKey] = useState(null);
    const settings = loadPrinterSettings(printerDefault);

    async function handlePrint(order) {
        if (settings.mode === 'preview') {
            setPreviewReceipt(order.receipt);
            return;
        }
        setPrintingKey(order.idempotencyKey);
        try {
            await printReceipt(order.receipt, outletName, settings, receiptFormat, outletAddress);
            toast.success('Struk transaksi offline dicetak.');
        } catch (err) {
            if (err?.name !== 'NotFoundError') {
                toast.error(err?.message || 'Gagal mencetak struk.');
            }
        } finally {
            setPrintingKey(null);
        }
    }

    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-xl">
                    <DialogHeader>
                        <DialogTitle>Antrian Transaksi Offline</DialogTitle>
                        <DialogDescription>
                            {isOnline
                                ? 'Koneksi internet tersedia. Transaksi offline akan dikirim otomatis ke server.'
                                : 'Perangkat sedang offline. Transaksi tunai, QRIS, dan kupon tetap tersimpan aman di perangkat.'}
                        </DialogDescription>
                    </DialogHeader>

                    {authRequired && (
                        <div className="rounded-lg border border-amber-500/50 bg-amber-500/10 p-3 text-sm text-amber-800 dark:text-amber-200">
                            Sesi kasir berakhir saat offline. Muat ulang atau login ulang untuk menyinkronkan transaksi tertunda — data transaksi Anda tetap aman tersimpan di perangkat.
                        </div>
                    )}

                    {pendingOrders.length === 0 ? (
                        <p className="py-6 text-center text-sm text-muted-foreground">
                            Semua transaksi offline sudah tersinkronkan dengan server.
                        </p>
                    ) : (
                        <div className="flex flex-col gap-2.5">
                            {pendingOrders.map((order) => (
                                <div key={order.idempotencyKey} className="flex flex-col gap-2 rounded-xl border border-border bg-card p-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <div>
                                            <div className="text-sm font-semibold">
                                                {order.clientInvoiceNo} &middot; #{String(order.localQueueNo).padStart(3, '0')}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {new Date(order.createdAt).toLocaleTimeString('id-ID', {
                                                    hour: '2-digit',
                                                    minute: '2-digit',
                                                })}{' '}
                                                &middot; {order.paymentMethod.toUpperCase()} &middot; {fmt(order.total)}
                                            </div>
                                        </div>
                                        <span
                                            className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                                order.status === 'failed'
                                                    ? 'bg-destructive/15 text-destructive'
                                                    : 'bg-amber-500/15 text-amber-800 dark:text-amber-200'
                                            }`}
                                        >
                                            {order.status === 'failed' ? 'Perlu perhatian' : 'Menunggu sync'}
                                        </span>
                                    </div>
                                    <div className="text-xs text-muted-foreground">
                                        {(order.items || []).map((it) => `${it.name} ×${it.qty}`).join(', ')}
                                    </div>
                                    {order.lastError && (
                                        <p className="rounded-md bg-destructive/10 px-2.5 py-1.5 text-xs text-destructive">
                                            {order.lastError}
                                        </p>
                                    )}
                                    <div className="flex justify-end gap-2">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            onClick={() => setPreviewReceipt(order.receipt)}
                                        >
                                            Lihat Struk
                                        </Button>
                                        {settings.mode !== 'preview' && (
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                disabled={printingKey === order.idempotencyKey}
                                                onClick={() => handlePrint(order)}
                                            >
                                                <PrinterIcon className="size-3.5" />
                                                {printingKey === order.idempotencyKey ? 'Mencetak…' : 'Cetak Struk'}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    <DialogFooter>
                        <Button variant="outline" onClick={() => onOpenChange(false)}>
                            Tutup
                        </Button>
                        {pendingOrders.length > 0 && (
                            <Button disabled={!isOnline || syncing} onClick={onSyncNow}>
                                <RefreshCwIcon className={`size-4 ${syncing ? 'animate-spin' : ''}`} />
                                {syncing ? 'Menyinkronkan…' : 'Sinkronkan Sekarang'}
                            </Button>
                        )}
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={Boolean(previewReceipt)} onOpenChange={(o) => !o && setPreviewReceipt(null)}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Pratinjau Struk Offline</DialogTitle>
                        <DialogDescription>{previewReceipt?.invoiceNo}</DialogDescription>
                    </DialogHeader>
                    {previewReceipt && (
                        <StrukPaper
                            receipt={previewReceipt}
                            outletName={outletName}
                            outletAddress={outletAddress}
                            width={settings.width}
                            format={receiptFormat}
                        />
                    )}
                    <DialogFooter>
                        <Button onClick={() => setPreviewReceipt(null)}>Tutup</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}

export default function Transaksi({ outlet, kasir, kasirShift = null, requiresClosingStock = true, shift, categories, recipes = {}, ingredientStocks = {}, maxQueueNoToday = 0, weather, cancelBadge, queueCount = 0, shiftCrew = [], availableStaff = [], attendanceKasirs = [], selfAttendance = null, serverNow, stockMode = 'block', printerDefault = 'preview', receiptFormat = null }) {
    const { props } = usePage();
    const [offlineSnapshot, setOfflineSnapshot] = useState(null);
    const [isOnline, setIsOnline] = useState(() => (typeof navigator !== 'undefined' ? navigator.onLine : true));
    const [pendingOrders, setPendingOrders] = useState([]);
    const [pendingDialogOpen, setPendingDialogOpen] = useState(false);
    const [syncing, setSyncing] = useState(false);
    const [authRequiredForSync, setAuthRequiredForSync] = useState(false);
    const [offlineReceipt, setOfflineReceipt] = useState(null);
    const [localMaxQueueNo, setLocalMaxQueueNo] = useState(maxQueueNoToday);
    const [activeCategory, setActiveCategory] = useState('all');
    const [searchQuery, setSearchQuery] = useState('');
    const [changelogFabVisible, setChangelogFabVisible] = useState(true);
    const [cart, setCart] = useState([]);
    const [addConfirmProduct, setAddConfirmProduct] = useState(null);
    const [paymentOpen, setPaymentOpen] = useState(false);
    const [paymentMethod, setPaymentMethod] = useState('tunai');
    const [processing, setProcessing] = useState(false);
    const [printerOpen, setPrinterOpen] = useState(false);
    const [attendanceOpen, setAttendanceOpen] = useState(false);
    const [flashId, setFlashId] = useState(null);   // baris keranjang yang baru bertambah (disorot sebentar, pengganti toast)
    const checkoutKeyRef = useRef(makeIdempotencyKey());
    const effectiveShift = shift ?? offlineSnapshot?.shift ?? null;
    const effectiveCategories = categories?.length ? categories : (offlineSnapshot?.categories ?? categories);
    const effectiveRecipes = Object.keys(recipes || {}).length > 0 ? recipes : (offlineSnapshot?.recipes ?? recipes);
    const effectiveIngredientStocks = Object.keys(ingredientStocks || {}).length > 0 ? ingredientStocks : (offlineSnapshot?.ingredientStocks ?? ingredientStocks);
    const effectiveReceiptFormat = receiptFormat ?? offlineSnapshot?.receiptFormat ?? null;
    const effectiveStockMode = stockMode ?? offlineSnapshot?.stockMode ?? 'block';
    const effectivePrinterDefault = printerDefault ?? offlineSnapshot?.printerDefault ?? 'preview';
    const effectiveServerNow = serverNow ?? offlineSnapshot?.serverNow;
    const serverOffsetMs = effectiveServerNow ? effectiveServerNow - Date.now() : 0;
    const serverOffsetRef = useRef(serverOffsetMs);
    serverOffsetRef.current = serverOffsetMs;
    const [wibClock, setWibClock] = useState(() => getWibClock(serverOffsetMs));

    const refreshPendingOrders = async () => {
        const list = await getPendingOrders(outlet.id);
        setPendingOrders(list);
        return list;
    };

    const runSync = async ({ quiet = false } = {}) => {
        if (!outlet?.id) return null;
        setSyncing(true);
        try {
            const res = await syncOfflineOrders({
                outletId: outlet.id,
                syncUrl: route('pos.orders.sync'),
                printSkipUrl: route('pos.print-skip'),
                refreshUrl: route('pos.home'),
            });

            await refreshPendingOrders();

            if (res.offline) {
                setIsOnline(false);
                if (!quiet) toast.error('Masih offline. Transaksi tetap tersimpan di perangkat.');
                return res;
            }

            if (res.authRequired) {
                setAuthRequiredForSync(true);
                if (!quiet) toast.error('Sesi berakhir. Login ulang untuk menyinkronkan transaksi offline.');
                return res;
            }

            setIsOnline(true);
            setAuthRequiredForSync(false);

            if (typeof res.maxQueueNoToday === 'number') {
                setLocalMaxQueueNo((prev) => Math.max(prev, res.maxQueueNoToday));
            }

            const totalSynced = (res.syncedCount || 0) + (res.duplicateCount || 0);
            if (totalSynced > 0) {
                toast.success(`${totalSynced} transaksi offline berhasil disinkronkan.`);
                router.reload({
                    only: ['cancelBadge', 'queueCount', 'categories', 'recipes', 'ingredientStocks', 'maxQueueNoToday', 'serverNow'],
                    onNetworkError: () => {
                        setIsOnline(false);
                        return false;
                    },
                });
            }

            if (Array.isArray(res.warnings) && res.warnings.length > 0) {
                toast.warning(res.warnings[0], { duration: 9000 });
            }

            if (res.failedCount > 0) {
                toast.error(`${res.failedCount} transaksi offline gagal disinkronkan. Cek antrian offline.`);
            }

            return res;
        } finally {
            setSyncing(false);
        }
    };

    useEffect(() => {
        setLocalMaxQueueNo((prev) => Math.max(prev, Number(maxQueueNoToday || 0)));
    }, [maxQueueNoToday]);

    // Muat antrian offline + snapshot saat halaman terbuka, dan simpan snapshot terbaru saat online.
    useEffect(() => {
        let mounted = true;
        (async () => {
            const pending = await refreshPendingOrders();
            if (!mounted) return;

            if (typeof navigator !== 'undefined' && !navigator.onLine) {
                markOfflineStarted();
                const snap = await loadPosSnapshot(outlet.id);
                if (mounted && snap) {
                    setOfflineSnapshot(snap);
                    if (typeof snap.maxQueueNoToday === 'number') {
                        setLocalMaxQueueNo((prev) => Math.max(prev, snap.maxQueueNoToday));
                    }
                }
                return;
            }

            await savePosSnapshot(outlet.id, {
                outlet,
                kasir,
                shift,
                categories,
                recipes,
                ingredientStocks,
                maxQueueNoToday,
                weather,
                stockMode,
                printerDefault,
                receiptFormat,
                serverNow,
            });

            const mediaUrls = [
                ...(categories || []).flatMap((cat) => (cat.products || []).map((p) => p.imageUrl)),
                receiptFormat?.headerImageUrl,
                receiptFormat?.qrisImageUrl,
            ].filter(Boolean);
            warmPosMedia(mediaUrls);

            if (pending.length > 0) {
                runSync({ quiet: true });
            } else if (getOfflineStartedAt()) {
                reportConnectivityEvent({
                    event: 'back_online',
                    url: route('pos.connectivity.store'),
                    refreshUrl: route('pos.home'),
                    pendingCount: 0,
                });
            }
        })();

        return () => {
            mounted = false;
        };
    }, [outlet.id, categories, recipes, ingredientStocks, maxQueueNoToday, receiptFormat]);

    // Pantau status koneksi browser + sinkronisasi otomatis saat kembali online.
    useEffect(() => {
        const handleOnline = async () => {
            setIsOnline(true);
            const currentPending = await refreshPendingOrders();
            if (currentPending.length > 0) {
                runSync({ quiet: true });
            } else if (getOfflineStartedAt()) {
                reportConnectivityEvent({
                    event: 'back_online',
                    url: route('pos.connectivity.store'),
                    refreshUrl: route('pos.home'),
                    pendingCount: 0,
                });
            }
        };
        const handleOffline = () => {
            markOfflineStarted();
            setIsOnline(false);
        };

        window.addEventListener('online', handleOnline);
        window.addEventListener('offline', handleOffline);

        return () => {
            window.removeEventListener('online', handleOnline);
            window.removeEventListener('offline', handleOffline);
        };
    }, [outlet.id]);

    // Coba sinkron berkala bila masih ada antrian offline (mengatasi kasus Wi-Fi lokal menyala tapi internet sempat putus).
    useEffect(() => {
        if (pendingOrders.length === 0) return undefined;
        const timer = setInterval(() => {
            if (typeof navigator === 'undefined' || navigator.onLine) {
                runSync({ quiet: true });
            }
        }, 15000);

        return () => clearInterval(timer);
    }, [pendingOrders.length, outlet.id]);

    // Pulihkan izin printer USB/Bluetooth yang sebelumnya sudah dipilih di perangkat ini.
    useEffect(() => {
        restoreUsbPrinter();
        restoreBluetoothPrinter();
    }, []);

    useEffect(() => {
        setChangelogFabVisible(localStorage.getItem(CHANGELOG_FAB_VISIBILITY_KEY) !== '0');
    }, []);

    // Sinkronkan jam WIB (untuk status "Habis" Menu Berjangka) agar berubah tepat saat jam jadwal tiba.
    useEffect(() => {
        const sync = () => {
            const next = getWibClock(serverOffsetRef.current);
            setWibClock((prev) => (prev.hhmm === next.hhmm && prev.dayIso === next.dayIso ? prev : next));
        };
        sync();
        const t = setInterval(sync, 1000);

        return () => clearInterval(t);
    }, [effectiveServerNow]);

    async function handleOpenDrawer() {
        const settings = loadPrinterSettings(effectivePrinterDefault);
        if (settings.mode === 'preview') {
            toast.error('Hubungkan printer di Pengaturan Printer terlebih dahulu.');
            setPrinterOpen(true);

            return;
        }
        try {
            await openCashDrawer(settings);
            toast.success('Perintah buka laci dikirim.');
        } catch (e) {
            if (e?.name !== 'NotFoundError') toast.error(e?.message || 'Gagal membuka laci kas.');
        }
    }

    // Keputusan Admin atas permintaan pembatalan, jumlah antrian, dan status menu berjangka
    // diperbarui secara berkala agar perubahan dari Admin atau jam operasional langsung sinkron.
    useEffect(() => {
        if (!isOnline) return undefined;
        const t = setInterval(() => {
            if (typeof navigator !== 'undefined' && !navigator.onLine) {
                markOfflineStarted();
                setIsOnline(false);
                return;
            }
            if (processing || paymentOpen) return;
            router.reload({
                only: ['cancelBadge', 'queueCount', 'categories', 'recipes', 'ingredientStocks', 'maxQueueNoToday', 'serverNow'],
                headers: { 'X-Pos-Pending-Count': String(pendingOrders.length) },
                onSuccess: () => {
                    setIsOnline(true);
                    if (pendingOrders.length === 0 && getOfflineStartedAt()) {
                        clearOfflineStartedAt();
                    }
                },
                onNetworkError: () => {
                    markOfflineStarted();
                    setIsOnline(false);
                    return false;
                },
                onHttpException: (response) => {
                    if (response?.status >= 500) {
                        markOfflineStarted();
                        setIsOnline(false);
                        return false;
                    }
                    return undefined;
                },
            });
        }, 10000);

        return () => clearInterval(t);
    }, [isOnline, processing, paymentOpen, pendingOrders.length]);

    // Dibaca ChangelogFab: pindah halaman dari tombol "Tunjukkan" saat keranjang terisi perlu konfirmasi
    // (keranjang hanya hidup di memori halaman ini).
    useEffect(() => {
        window.__posCartCount = cart.length;
        checkoutKeyRef.current = makeIdempotencyKey();

        return () => {
            window.__posCartCount = 0;
        };
    }, [cart]);

    // Pesan penolakan dari server (stok bahan tidak cukup, menu nonaktif, shift belum dibuka) tampil sebagai notifikasi.
    useEffect(() => {
        if (props.errors?.items) toast.error(props.errors.items, { duration: 9000 });
    }, [props.errors?.items]);

    const receipt = props.flash?.receipt ?? offlineReceipt ?? null;
    const total = cart.reduce((s, i) => s + i.price * i.qty, 0);
    const cancelTotal = (cancelBadge?.approved ?? 0) + (cancelBadge?.rejected ?? 0) + (cancelBadge?.pending ?? 0);

    function addToCart(product, qty) {
        setFlashId(product.id);
        setTimeout(() => setFlashId((cur) => (cur === product.id ? null : cur)), 700);
        setCart((prev) => {
            const existing = prev.find((i) => i.productId === product.id);
            if (existing) {
                return prev.map((i) =>
                    i.productId === product.id ? { ...i, qty: i.qty + qty } : i
                );
            }
            return [...prev, { productId: product.id, name: product.name, price: product.price, qty }];
        });
    }

    /**
     * Item yang belum ada di keranjang langsung masuk (tanpa dialog konfirmasi).
     * Dialog konfirmasi cuma muncul kalau menambah item yang SUDAH ada di
     * keranjang — supaya kasir tidak salah tambah qty tanpa sadar.
     */
    // Porsi yang masih bisa ditambahkan: stok bahan dikurangi transaksi offline tertunda + isi keranjang.
    function remainingFor(product) {
        return computeRemainingPortions({
            product,
            recipes: effectiveRecipes,
            ingredientStocks: effectiveIngredientStocks,
            pendingOrders,
            cart,
            stockMode: effectiveStockMode,
        });
    }

    function handleProductClick(product) {
        if (isProductScheduledOut(product, wibClock)) {
            toast.error(`${product.name}: tidak dapat dijual di luar jam tersedia.`);

            return;
        }

        if (remainingFor(product) === 0) {
            toast.error(`${product.name}: stok ${product.shortage ?? 'bahan'} tidak cukup`);

            return;
        }

        const alreadyInCart = cart.some((i) => i.productId === product.id);
        if (alreadyInCart) {
            setAddConfirmProduct(product);
            return;
        }
        addToCart(product, 1);
    }

    function confirmAddFromDialog(product, qty) {
        addToCart(product, qty);
    }

    function changeQty(productId, delta) {
        if (delta > 0) {
            const product = effectiveCategories.flatMap((c) => c.products).find((p) => p.id === productId);
            if (product && isProductScheduledOut(product, wibClock)) {
                toast.error(`${product.name}: tidak dapat dijual di luar jam tersedia.`);

                return;
            }
            if (product && remainingFor(product) === 0) {
                toast.error(`${product.name}: stok ${product.shortage ?? 'bahan'} tidak cukup untuk porsi tambahan`);

                return;
            }
        }

        setCart((prev) =>
            prev
                .map((i) => (i.productId === productId ? { ...i, qty: i.qty + delta } : i))
                .filter((i) => i.qty > 0)
        );
    }

    function removeFromCart(productId) {
        setCart((prev) => prev.filter((i) => i.productId !== productId));
    }

    async function completeOfflineCheckout(payment) {
        markOfflineStarted();
        const key = checkoutKeyRef.current;
        const record = await enqueueOfflineOrder({
            idempotencyKey: key,
            outletId: outlet.id,
            kasirId: kasir.id,
            kasirName: kasir.name,
            cart,
            payment,
            total,
            serverMaxQueueNoToday: localMaxQueueNo,
        });
        await refreshPendingOrders();
        checkoutKeyRef.current = makeIdempotencyKey();
        setCart([]);
        setPaymentOpen(false);
        setProcessing(false);
        setOfflineReceipt(record.receipt);
        toast.info(`Transaksi disimpan offline (${record.clientInvoiceNo}). Akan sinkron otomatis saat online.`);
    }

    function submitPayment(payment) {
        const allProducts = effectiveCategories.flatMap((c) => c.products);
        const scheduledOutNames = cart
            .map((item) => allProducts.find((p) => p.id === item.productId))
            .filter((product) => product && isProductScheduledOut(product, wibClock))
            .map((product) => product.name);

        if (scheduledOutNames.length > 0) {
            toast.error(`Menu tidak dapat dijual di luar jam tersedia: ${scheduledOutNames.join(', ')}. Hapus dari keranjang terlebih dahulu.`);

            return;
        }

        setProcessing(true);

        if (!isOnline || (typeof navigator !== 'undefined' && !navigator.onLine)) {
            setIsOnline(false);
            completeOfflineCheckout(payment);
            return;
        }

        const payload = {
            idempotency_key: checkoutKeyRef.current,
            items: cart.map((i) => ({ product_id: i.productId, qty: i.qty })),
            payment_method: payment.method,
            ...(payment.method === 'kupon'
                ? { coupon_code: payment.coupon }
                : payment.method === 'qris'
                  ? { payment_detail: payment.detail }
                  : { tunai_dibayar: payment.tunai }),
        };

        let settled = false;
        let cancelToken = null;
        const watchdog = setTimeout(() => {
            if (settled) return;
            settled = true;
            cancelToken?.cancel();
            setIsOnline(false);
            completeOfflineCheckout(payment);
        }, 7000);

        router.post(
            route('pos.orders.store'),
            payload,
            {
                onCancelToken: (token) => {
                    cancelToken = token;
                },
                onSuccess: () => {
                    if (settled) return;
                    settled = true;
                    clearTimeout(watchdog);
                    setIsOnline(true);
                    checkoutKeyRef.current = makeIdempotencyKey();
                    setCart([]);
                    setPaymentOpen(false);
                },
                onError: () => {
                    if (settled) return;
                    settled = true;
                    clearTimeout(watchdog);
                },
                onNetworkError: () => {
                    if (settled) return false;
                    settled = true;
                    clearTimeout(watchdog);
                    setIsOnline(false);
                    completeOfflineCheckout(payment);
                    return false;
                },
                onHttpException: (response) => {
                    if (settled) return false;
                    if (response?.status >= 500) {
                        settled = true;
                        clearTimeout(watchdog);
                        setIsOnline(false);
                        completeOfflineCheckout(payment);
                        return false;
                    }
                    settled = true;
                    clearTimeout(watchdog);
                    return undefined;
                },
                onFinish: () => {
                    clearTimeout(watchdog);
                    setProcessing(false);
                },
            }
        );
    }

    async function navigatePos(targetRouteName, { requiresSynced = false } = {}) {
        if (requiresSynced && pendingOrders.length > 0) {
            if (isOnline) {
                const res = await runSync();
                if (res && res.ok && (await getPendingOrders(outlet.id)).length === 0) {
                    router.visit(route(targetRouteName));
                    return;
                }
            }
            toast.error(`Sinkronkan ${pendingOrders.length} transaksi offline terlebih dahulu sebelum melanjutkan.`);
            setPendingDialogOpen(true);
            return;
        }

        if (!isOnline || (typeof navigator !== 'undefined' && !navigator.onLine)) {
            setIsOnline(false);
            toast.error('Sedang offline. Halaman ini membutuhkan koneksi internet.');
            return;
        }

        router.visit(route(targetRouteName));
    }

    async function handleLogout() {
        if (pendingOrders.length > 0) {
            toast.error(`Ada ${pendingOrders.length} transaksi offline yang belum tersinkronkan. Sinkronkan sebelum keluar.`);
            setPendingDialogOpen(true);
            return;
        }
        if (!isOnline || (typeof navigator !== 'undefined' && !navigator.onLine)) {
            toast.error('Tidak dapat keluar saat offline.');
            return;
        }
        clearSwPosShell();
        await clearPosSnapshot(outlet.id);
        router.post(route('pos.logout'));
    }

    const logoutMenuItem = {
        label: 'Keluar',
        icon: LogOutIcon,
        danger: true,
        onSelect: handleLogout,
    };
    const changelogFabMenuItem = {
        label: changelogFabVisible ? 'Sembunyikan Yang Baru' : 'Tampilkan Yang Baru',
        icon: changelogFabVisible ? EyeOffIcon : EyeIcon,
        onSelect: () => {
            const nextVisible = !changelogFabVisible;
            updateChangelogFabVisibility(nextVisible);
            setChangelogFabVisible(nextVisible);
        },
    };

    if (!effectiveShift) {
        return (
            <div className="flex h-screen min-h-[32rem] flex-col overflow-hidden bg-background">
                <header className="sticky top-0 z-[60] flex min-w-0 shrink-0 flex-nowrap items-center gap-1 border-b border-border bg-card px-2 py-2 sm:gap-2 sm:px-4 sm:py-3 xl:px-6">
                    <div className="flex min-w-0 items-center gap-2">
                        <div className="truncate text-sm font-semibold">{outlet.name}</div>
                        <AttendanceButton onClick={() => setAttendanceOpen(true)} />
                    </div>
                    <div className="ml-auto flex shrink-0 items-center gap-1">
                        <HeaderClock serverNow={serverNow} showDate={false} />
                        <MoreMenu items={[logoutMenuItem]} />
                    </div>
                </header>
                <OtherKasirAttendanceDialog
                    open={attendanceOpen}
                    onOpenChange={setAttendanceOpen}
                    shiftCrew={shiftCrew}
                    availableStaff={availableStaff}
                    kasirs={attendanceKasirs}
                    selfAttendance={selfAttendance}
                />
                <BukaShiftDialog />
            </div>
        );
    }

    const normalizedSearch = searchQuery.trim().toLowerCase();
    const activeProducts = (activeCategory === 'all' ? effectiveCategories : effectiveCategories.filter((category) => category.id === activeCategory))
        .flatMap((category) => category.products.map((product) => ({ ...product, categoryName: category.name })))
        .filter((product) => !normalizedSearch || product.name.toLowerCase().includes(normalizedSearch));

    return (
        <div className="flex h-screen min-h-[32rem] flex-col overflow-hidden bg-background">
            <header className="sticky top-0 z-30 flex min-w-0 shrink-0 flex-nowrap items-center gap-1 border-b border-border bg-card px-2 py-2 sm:gap-2 sm:px-4 sm:py-3 xl:px-6">
                <div className="flex min-w-0 shrink items-center gap-1.5 sm:gap-3">
                    <div
                        className="flex size-8 shrink-0 items-center justify-center rounded-xl bg-primary text-sm font-bold tracking-wide text-primary-foreground md:size-11 md:text-base"
                        aria-hidden="true"
                    >
                        {outlet.initials}
                    </div>
                    <div className="flex min-w-0 flex-col items-start gap-1">
                        <div className="max-w-12 truncate text-sm font-semibold leading-none sm:max-w-24 lg:max-w-36 sm:text-base max-[360px]:hidden">{outlet.name}</div>
                        <span className="hidden items-center gap-1.5 rounded-full bg-sky-100 px-2.5 py-0.5 text-sm font-medium leading-5 text-sky-900 dark:bg-sky-900 dark:text-sky-100 lg:inline-flex">
                            <UserIcon className="size-3.5" />
                            {kasir.name}
                            {kasirShift ? ` · Shift ${kasirShift}` : ''}
                        </span>
                    </div>
                    <AttendanceButton onClick={() => setAttendanceOpen(true)} />
                    <OfflineStatusPill
                        isOnline={isOnline}
                        pendingCount={pendingOrders.length}
                        syncing={syncing}
                        authRequired={authRequiredForSync}
                        onClick={() => setPendingDialogOpen(true)}
                    />
                </div>
                <div className="ml-auto flex shrink-0 flex-nowrap items-center gap-px sm:gap-1">
                    <Button
                        variant={weather === 'hujan' ? 'default' : 'outline'}
                        size="icon-xs"
                        className={`sm:h-11 sm:w-auto sm:gap-2 sm:px-3 ${weather === 'hujan' ? 'bg-sky-600 text-white hover:bg-sky-700' : ''}`}
                        aria-label={weather === 'hujan' ? 'Cuaca hujan' : 'Cuaca cerah'}
                        title="Cuaca"
                        data-sorot="tombol-cuaca"
                        onClick={() => navigatePos('pos.cuaca')}
                    >
                        {weather === 'hujan' ? (
                            <CloudRainIcon className="size-4 sm:hidden" />
                        ) : (
                            <SunIcon className="size-4 sm:hidden" />
                        )}
                        <span className="hidden sm:inline">Cuaca</span>
                    </Button>
                    <Button
                        variant="outline"
                        size="xs"
                        className="relative sm:h-11 sm:px-3"
                        aria-label={`Antrian: ${queueCount}; pembatalan menunggu ${cancelBadge?.pending ?? 0}, disetujui ${cancelBadge?.approved ?? 0}, ditolak ${cancelBadge?.rejected ?? 0}`}
                        title="Antrian"
                        data-sorot="tombol-antrian"
                        onClick={() => navigatePos('pos.antrian')}
                    >
                        Antrian
                        {queueCount > 0 && (
                            <span
                                data-testid="queue-count"
                                aria-label={`${queueCount} pesanan sedang diproses`}
                                title="Pesanan sedang diproses"
                                className="absolute -top-2 -right-2 flex h-[22px] min-w-[22px] items-center justify-center rounded-full bg-blue-600 px-1.5 text-[13px] font-semibold leading-none text-white ring-2 ring-background"
                            >
                                {queueCount > 99 ? '99+' : queueCount}
                            </span>
                        )}
                        {cancelTotal > 0 && (
                            <span className="absolute -right-1 -bottom-1 flex min-h-4 min-w-4 items-center justify-center rounded-full bg-amber-500 px-1 text-[10px] font-semibold leading-none text-white ring-2 ring-background xl:hidden" title={`Pembatalan: ${cancelBadge?.pending ?? 0} menunggu, ${cancelBadge?.approved ?? 0} disetujui, ${cancelBadge?.rejected ?? 0} ditolak`}>
                                {cancelTotal > 99 ? '99+' : cancelTotal}
                            </span>
                        )}
                        {cancelBadge?.approved > 0 && (
                            <span className="ml-1 rounded-full bg-green-600 px-2 text-[13px] font-semibold text-white" title="Pembatalan disetujui Admin">
                                {cancelBadge.approved}
                            </span>
                        )}
                        {cancelBadge?.rejected > 0 && (
                            <span className="ml-1 rounded-full bg-gray-500 px-2 text-[13px] font-semibold text-white" title="Pembatalan ditolak Admin">
                                {cancelBadge.rejected}
                            </span>
                        )}
                        {cancelBadge?.pending > 0 && (
                            <span className="ml-1 rounded-full bg-amber-500 px-2 text-[13px] font-semibold text-white" title="Menunggu keputusan Admin">
                                {cancelBadge.pending}
                            </span>
                        )}
                    </Button>
                    <div role="group" aria-label="Navigasi kasir" className="hidden items-center gap-1 xl:flex">
                        <Button variant="outline" onClick={() => navigatePos('pos.dashboard')}>
                            <LayoutDashboardIcon className="size-4" />
                            Dashboard
                        </Button>
                        <Button className="bg-emerald-600 text-white hover:bg-emerald-700" data-sorot="tombol-stok-masuk" onClick={() => navigatePos('pos.stok-masuk')}>
                            <PackagePlusIcon className="size-4" />
                            Stok Masuk
                        </Button>
                    </div>
                    <div role="group" aria-label="Stok dan shift" className="hidden items-center gap-1 xl:flex">
                        <Button className="bg-amber-500 text-amber-950 hover:bg-amber-600" onClick={() => navigatePos('pos.closing-stock', { requiresSynced: true })}>
                            <ArchiveIcon className="size-4" />
                            Closing Stock
                        </Button>
                        <Button className="bg-rose-600 text-white hover:bg-rose-700" data-sorot="tombol-tutup-shift" onClick={() => navigatePos('pos.tutup-shift', { requiresSynced: true })}>
                            <DoorClosedIcon className="size-4" />
                            Tutup Shift
                        </Button>
                    </div>
                    <div className="flex items-center gap-px xl:hidden">
                        <MoreMenu
                            label="Navigasi"
                            icon={LayoutDashboardIcon}
                            dataSorot="tombol-stok-masuk"
                            items={[
                                { label: 'Dashboard Kasir', icon: LayoutDashboardIcon, onSelect: () => navigatePos('pos.dashboard') },
                                { label: 'Stok Masuk', icon: PackagePlusIcon, dataSorot: 'tombol-stok-masuk', onSelect: () => navigatePos('pos.stok-masuk') },
                            ]}
                        />
                        <MoreMenu
                            label="Stok / Shift"
                            icon={ArchiveIcon}
                            dataSorot="tombol-tutup-shift"
                            items={[
                                { label: 'Closing Stock', icon: ArchiveIcon, onSelect: () => navigatePos('pos.closing-stock', { requiresSynced: true }) },
                                { label: 'Tutup Shift', icon: DoorClosedIcon, onSelect: () => navigatePos('pos.tutup-shift', { requiresSynced: true }) },
                            ]}
                        />
                    </div>
                    <MoreMenu
                        items={[
                            { label: `Antrian Offline (${pendingOrders.length})`, icon: CloudUploadIcon, onSelect: () => setPendingDialogOpen(true) },
                            { label: 'Buka Laci Kas', icon: BanknoteIcon, onSelect: handleOpenDrawer },
                            { label: 'Pengaturan Printer', icon: SettingsIcon, onSelect: () => setPrinterOpen(true) },
                            changelogFabMenuItem,
                            logoutMenuItem,
                        ]}
                    />
                </div>
                <div className="ml-1 shrink-0 sm:ml-2">
                    <HeaderClock serverNow={effectiveServerNow} />
                </div>
            </header>
            <div className="flex min-h-0 flex-1 overflow-hidden max-md:flex-col">
                <main className="flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden">
                    <div className="flex h-24 shrink-0 flex-col gap-1 border-b border-border bg-background/95 px-3 py-1.5 backdrop-blur">
                        <nav aria-label="Kategori menu" className="flex min-h-0 flex-1 items-center gap-1 overflow-x-auto">
                            <button
                                type="button"
                                aria-pressed={activeCategory === 'all'}
                                title="Semua kategori"
                                onClick={() => setActiveCategory('all')}
                                className={`sticky left-0 z-10 flex h-9 shrink-0 items-center gap-2 rounded-full border border-border px-3 text-left text-sm font-medium shadow-sm transition-colors ${activeCategory === 'all' ? 'bg-primary text-primary-foreground' : 'bg-background text-foreground hover:bg-muted'}`}
                            >
                                <LayoutGridIcon className="size-4 shrink-0" />
                                <span>Semua kategori</span>
                            </button>
                            {effectiveCategories.map((c) => {
                                const { Icon } = categoryVisual(c.name);

                                return (
                                    <button
                                        type="button"
                                        key={c.id}
                                        aria-pressed={c.id === activeCategory}
                                        title={c.name}
                                        onClick={() => setActiveCategory(c.id)}
                                        className={`flex h-9 shrink-0 items-center gap-2 rounded-full border border-border px-3 text-sm font-medium transition-colors ${c.id === activeCategory ? 'bg-primary text-primary-foreground' : 'bg-background text-foreground hover:bg-muted'}`}
                                    >
                                        <Icon className="size-4 shrink-0" />
                                        <span>{c.name}</span>
                                    </button>
                                );
                            })}
                        </nav>
                        <div className="flex h-9 shrink-0 items-center gap-2">
                            <div className="relative min-w-0 flex-1">
                                <SearchIcon className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(event) => setSearchQuery(event.target.value)}
                                    placeholder="Cari menu..."
                                    aria-label="Cari menu"
                                    className="h-9 pl-9 pr-10"
                                />
                                {searchQuery && (
                                    <button
                                        type="button"
                                        aria-label="Hapus pencarian"
                                        onClick={() => setSearchQuery('')}
                                        className="absolute right-1 top-1/2 flex size-7 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
                                    >
                                        <XIcon className="size-4" />
                                    </button>
                                )}
                            </div>
                            <span className="shrink-0 text-xs text-muted-foreground">{activeProducts.length} menu</span>
                        </div>
                    </div>
                    <div className="grid min-h-0 flex-1 auto-rows-min grid-cols-[repeat(auto-fill,minmax(10rem,1fr))] gap-3 overflow-y-auto p-3 pb-20">
                        {activeProducts.map((p) => {
                            const scheduledOut = isProductScheduledOut(p, wibClock);
                            const effectivePortions = computeRemainingPortions({
                                product: p,
                                recipes: effectiveRecipes,
                                ingredientStocks: effectiveIngredientStocks,
                                pendingOrders,
                                cart: [],
                                stockMode: effectiveStockMode,
                            });
                            const out = effectivePortions === 0;
                            const blocked = scheduledOut || (out && effectiveStockMode === 'block');
                            const low = !scheduledOut && !out && effectivePortions !== null && effectivePortions <= 5;
                            const { Icon: CategoryIcon, className: categoryTint } = categoryVisual(p.categoryName);

                            return (
                                <button
                                    key={p.id}
                                    onClick={() => handleProductClick(p)}
                                    disabled={scheduledOut}
                                    aria-disabled={blocked}
                                    className={`relative h-40 overflow-hidden rounded-xl border border-border bg-card p-3 text-left ${blocked ? 'cursor-not-allowed bg-muted/40' : 'hover:bg-muted active:scale-[0.98]'}`}
                                >
                                    <div className={`flex h-full flex-col justify-between gap-2 ${blocked ? 'opacity-45' : ''}`}>
                                        <ProductThumb product={p} CategoryIcon={CategoryIcon} categoryTint={categoryTint} />
                                        <div>
                                            <div className="line-clamp-2 text-[15px] font-semibold leading-tight">{p.name}</div>
                                            <div className="mt-0.5 text-sm text-muted-foreground">{fmt(p.price)}</div>
                                        </div>
                                    </div>
                                    {scheduledOut && (
                                        <span className="absolute right-2 top-2 rounded-full bg-destructive px-2 py-0.5 text-xs font-semibold text-white shadow-sm" title={formatScheduleTooltip(p.availableSchedules)}>
                                            Tidak Dapat Dijual
                                        </span>
                                    )}
                                    {!scheduledOut && out && (
                                        <span className="absolute right-2 top-2 rounded-full bg-destructive px-2 py-0.5 text-xs font-semibold text-white shadow-sm" title={p.shortage ? `Bahan habis: ${p.shortage}` : undefined}>
                                            {effectiveStockMode === 'block' ? 'Stok habis' : 'Stok kurang'}
                                        </span>
                                    )}
                                    {low && (
                                        <span className="absolute right-2 top-2 rounded-full bg-amber-500 px-2 py-0.5 text-xs font-semibold text-white shadow-sm">
                                            Sisa {effectivePortions}
                                        </span>
                                    )}
                                </button>
                            );
                        })}
                        {activeProducts.length === 0 && (
                            <div className="col-span-full flex min-h-40 flex-col items-center justify-center gap-1 text-center text-sm text-muted-foreground">
                                <SearchIcon className="mb-1 size-5" />
                                <p>{normalizedSearch ? 'Menu tidak ditemukan.' : 'Belum ada menu di kategori ini.'}</p>
                            </div>
                        )}
                    </div>
                </main>
                <aside className="flex min-h-0 w-full shrink-0 flex-col border-t border-border bg-muted/30 md:w-80 md:border-l md:border-t-0 max-md:max-h-[45%]">
                    <div className="flex h-24 shrink-0 items-center border-b border-border p-4 font-semibold">Keranjang</div>
                    <div className="min-h-0 flex-1 overflow-y-auto px-4 py-3">
                        {cart.length === 0 && (
                            <p className="text-sm text-muted-foreground">Belum ada item.</p>
                        )}
                        {cart.map((i) => (
                            <div
                                key={i.productId}
                                className={`mb-2 flex items-center justify-between gap-2 rounded-lg border bg-card p-2 transition-shadow ${flashId === i.productId ? 'border-primary ring-2 ring-primary/30' : 'border-border'}`}
                            >
                                <div className="min-w-0">
                                    <div className="line-clamp-2 text-[15px] font-semibold leading-tight">{i.name}</div>
                                    <div className="mt-0.5 text-[13px] text-muted-foreground">{fmt(i.price)} &times; {i.qty}</div>
                                    <div className="text-[15px] font-bold">{fmt(i.price * i.qty)}</div>
                                </div>
                                <div className="flex shrink-0 items-center gap-1.5">
                                    <Button size="icon-touch" variant="outline" aria-label={`Kurangi ${i.name}`} onClick={() => changeQty(i.productId, -1)}>
                                        &minus;
                                    </Button>
                                    <span className="w-6 text-center text-base font-semibold">{i.qty}</span>
                                    <Button size="icon-touch" variant="outline" aria-label={`Tambah ${i.name}`} onClick={() => changeQty(i.productId, 1)}>
                                        +
                                    </Button>
                                    <Button
                                        size="icon-xs"
                                        variant="ghost"
                                        className="text-destructive hover:text-destructive"
                                        aria-label={`Hapus ${i.name} dari keranjang`}
                                        onClick={() => removeFromCart(i.productId)}
                                    >
                                        <Trash2Icon className="size-4" />
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </div>
                    <div className="sticky bottom-0 z-10 flex shrink-0 flex-col gap-3 border-t border-border bg-card p-4">
                        <div className="flex justify-between font-semibold">
                            <span>Total</span>
                            <span>{fmt(total)}</span>
                        </div>
                        <Button
                            disabled={cart.length === 0}
                            onClick={() => {
                                setPaymentMethod('tunai');
                                setPaymentOpen(true);
                            }}
                        >
                            <BanknoteIcon className="size-4" />
                            Bayar {fmt(total)}
                        </Button>
                    </div>
                </aside>
            </div>

            {addConfirmProduct && (
                <AddConfirmDialog
                    product={addConfirmProduct}
                    maxQty={remainingFor(addConfirmProduct)}
                    onConfirm={confirmAddFromDialog}
                    onClose={() => setAddConfirmProduct(null)}
                />
            )}

            {paymentOpen && (
                <PaymentDialog
                    open
                    initialMethod={paymentMethod}
                    total={total}
                    onClose={() => setPaymentOpen(false)}
                    onSubmit={submitPayment}
                    errors={props.errors}
                    processing={processing}
                    receiptFormat={effectiveReceiptFormat}
                />
            )}

            <ReceiptDialog
                key={receipt?.invoiceNo ?? 'none'}
                receipt={receipt}
                outletId={outlet.id}
                outletName={outlet.name}
                outletAddress={outlet.address}
                printerDefault={effectivePrinterDefault}
                receiptFormat={effectiveReceiptFormat}
                isOnline={isOnline}
                onNewTransaction={() => {
                    if (offlineReceipt) {
                        setOfflineReceipt(null);
                        return;
                    }
                    if (isOnline) {
                        router.reload({ only: ['flash'] });
                    }
                }}
                onOpenPrinterSettings={() => setPrinterOpen(true)}
            />

            <OfflineOrdersDialog
                open={pendingDialogOpen}
                onOpenChange={setPendingDialogOpen}
                pendingOrders={pendingOrders}
                isOnline={isOnline}
                syncing={syncing}
                authRequired={authRequiredForSync}
                onSyncNow={() => runSync()}
                outletName={outlet.name}
                outletAddress={outlet.address}
                printerDefault={effectivePrinterDefault}
                receiptFormat={effectiveReceiptFormat}
            />

            <OtherKasirAttendanceDialog
                open={attendanceOpen}
                onOpenChange={setAttendanceOpen}
                shiftCrew={shiftCrew}
                availableStaff={availableStaff}
                kasirs={attendanceKasirs}
                selfAttendance={selfAttendance}
            />
            {printerOpen && <PrinterSettings open onClose={() => setPrinterOpen(false)} outletName={outlet.name} outletAddress={outlet.address} printerDefault={effectivePrinterDefault} receiptFormat={effectiveReceiptFormat} />}
            <ChangelogFab />
        </div>
    );
}
