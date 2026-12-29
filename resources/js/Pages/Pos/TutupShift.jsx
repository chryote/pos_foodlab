import { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { ArrowLeftIcon, BanknoteIcon, CameraIcon, CheckIcon, TriangleAlertIcon, DoorClosedIcon, LogOutIcon, PrinterIcon, RefreshCwIcon, SettingsIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { closingReceiptLines, loadPrinterSettings, openCashDrawer, printClosingReceipt, restoreBluetoothPrinter, restoreUsbPrinter } from '@/lib/printer';
import { clearPosSnapshot, clearSwPosShell, getPendingOrderCount, syncOfflineOrders } from '@/lib/offlinePos';
import ChangelogFab from '@/components/Pos/ChangelogFab';
import FaceCapture from '@/components/Pos/FaceCapture';
import PrinterSettings from '@/components/Pos/PrinterSettings';
import StrukPaper from '@/components/Pos/StrukPaper';

function fmt(n) {
    return 'Rp' + Math.round(n).toLocaleString('id-ID');
}

function fmtClock(iso) {
    return iso
        ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
        : '';
}

export default function TutupShift({ outlet, cashierName, kasirShift = null, requiresClosingStock = true, closingStockDone, shift, shiftCrew = [], selfAttendance = null, printerDefault = 'preview', receiptFormat = null }) {
    const { props } = usePage();
    const [fisik, setFisik] = useState('');
    const [processing, setProcessing] = useState(false);
    const [drawerBusy, setDrawerBusy] = useState(false);
    const [confirmCloseOpen, setConfirmCloseOpen] = useState(false);
    const [checkoutTarget, setCheckoutTarget] = useState(null);
    const [checkoutBusy, setCheckoutBusy] = useState(false);
    const [printBusy, setPrintBusy] = useState(false);
    const [printPreviewOpen, setPrintPreviewOpen] = useState(false);
    const [printerOpen, setPrinterOpen] = useState(false);
    const [pendingOfflineCount, setPendingOfflineCount] = useState(0);
    const [syncingOffline, setSyncingOffline] = useState(false);
    const printerSettings = loadPrinterSettings(printerDefault);

    useEffect(() => {
        let mounted = true;
        const refresh = async () => {
            const count = await getPendingOrderCount(outlet.id);
            if (mounted) setPendingOfflineCount(count);
        };
        refresh();
        window.addEventListener('online', refresh);
        window.addEventListener('focus', refresh);

        return () => {
            mounted = false;
            window.removeEventListener('online', refresh);
            window.removeEventListener('focus', refresh);
        };
    }, [outlet.id]);

    async function handleSyncOffline() {
        setSyncingOffline(true);
        try {
            const res = await syncOfflineOrders({
                outletId: outlet.id,
                syncUrl: route('pos.orders.sync'),
                printSkipUrl: route('pos.print-skip'),
                refreshUrl: route('pos.tutup-shift'),
            });
            const remaining = await getPendingOrderCount(outlet.id);
            setPendingOfflineCount(remaining);
            if (res.offline) {
                toast.error('Perangkat masih offline. Coba lagi setelah terhubung internet.');
                return;
            }
            if ((res.syncedCount || 0) + (res.duplicateCount || 0) > 0) {
                toast.success('Transaksi offline disinkronkan. Ringkasan shift diperbarui.');
                router.reload();
            } else if (res.failedCount > 0) {
                toast.error('Ada transaksi offline yang gagal disinkronkan. Periksa di halaman Transaksi.');
            }
        } finally {
            setSyncingOffline(false);
        }
    }

    async function handleLogout() {
        clearSwPosShell();
        await clearPosSnapshot(outlet.id);
        router.post(route('pos.logout'));
    }

    const crewList = shiftCrew.length > 0 ? shiftCrew : (selfAttendance ? [{ ...selfAttendance, shiftRole: 'kasir' }] : []);
    const closingReceiptRows = closingReceiptLines(
        shift,
        outlet.name,
        cashierName,
        printerSettings.width === 80 ? 48 : 32,
        receiptFormat,
        outlet.address,
    );

    useEffect(() => {
        restoreUsbPrinter();
        restoreBluetoothPrinter();
    }, []);

    async function handleOpenDrawer() {
        setDrawerBusy(true);
        try {
            await openCashDrawer(printerSettings);
            toast.success('Perintah buka laci dikirim.');
        } catch (e) {
            if (e?.name !== 'NotFoundError') toast.error(e?.message || 'Gagal membuka laci kas.');
        } finally {
            setDrawerBusy(false);
        }
    }

    async function handlePrintClosingReceipt() {
        const settings = loadPrinterSettings(printerDefault);
        if (settings.mode === 'preview') {
            setPrintPreviewOpen(true);

            return;
        }

        setPrintBusy(true);
        try {
            await printClosingReceipt(shift, outlet.name, cashierName, settings, receiptFormat, outlet.address);
            toast.success('Struk tutup shift dikirim ke printer.');
        } catch (e) {
            if (e?.name !== 'NotFoundError') toast.error(e?.message || 'Gagal mencetak struk tutup shift.');
        } finally {
            setPrintBusy(false);
        }
    }

    const alreadyClosed = shift.status === 'ditutup';
    const fisikNum = fisik === '' ? null : Number(fisik);
    const modalBerikutnyaNum = Number(outlet.modalAwal ?? shift.modalAwal);
    const selisihPreview = fisikNum !== null ? fisikNum - shift.kasSistem : null;
    const setoranPreview = fisikNum !== null ? fisikNum - modalBerikutnyaNum : null;

    function closeShift() {
        setConfirmCloseOpen(false);
        setProcessing(true);
        router.post(
            route('pos.tutup-shift.store'),
            { kas_fisik: fisikNum },
            { onFinish: () => setProcessing(false) }
        );
    }

    function submitCheckout(photo) {
        if (!checkoutTarget?.id) return;
        setCheckoutBusy(true);
        router.post(
            route('pos.attendance.checkout'),
            { kasir_id: checkoutTarget.id, shift_id: shift.id, photo },
            {
                forceFormData: true,
                onSuccess: () => {
                    toast.success(`Absen pulang ${checkoutTarget.name} berhasil dicatat.`);
                    setCheckoutTarget(null);
                },
                onFinish: () => setCheckoutBusy(false),
            }
        );
    }

    const canSelfCheckout = Boolean(alreadyClosed && selfAttendance?.checkedIn && (!selfAttendance?.checkedOut || !selfAttendance?.hasCheckoutPhoto));

    function selisihLabel(selisih) {
        if (selisih === 0) return <span className="font-semibold text-success">Sesuai (Rp0)</span>;
        if (selisih > 0) return <span className="font-semibold text-success">Lebih {fmt(selisih)}</span>;
        return <span className="font-semibold text-destructive">Kurang {fmt(Math.abs(selisih))}</span>;
    }

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">
                        Tutup Shift{kasirShift ? ` · Shift ${kasirShift}` : ''}
                    </div>
                </div>
                <div className="flex items-center gap-2">
                    {alreadyClosed && (
                        <>
                            <Button variant="outline" onClick={() => setPrinterOpen(true)}>
                                <SettingsIcon className="size-4" />
                                Pengaturan Printer
                            </Button>
                            <Button variant="outline" disabled={printBusy} onClick={handlePrintClosingReceipt}>
                                <PrinterIcon className="size-4" />
                                Cetak Struk
                            </Button>
                        </>
                    )}
                    {canSelfCheckout && (
                        <Button variant="outline" onClick={() => setCheckoutTarget(selfAttendance)}>
                            <CameraIcon className="size-4" />
                            Absen Pulang
                        </Button>
                    )}
                    {selfAttendance?.checkedOut && (
                        <span className="hidden rounded-full bg-emerald-100 px-3 py-1 text-xs font-semibold text-emerald-800 sm:inline-flex">
                            Pulang {fmtClock(selfAttendance.checkedOutAt)}
                        </span>
                    )}
                    {alreadyClosed ? (
                        <Button variant="outline" onClick={handleLogout}>
                            <LogOutIcon className="size-4" />
                            Keluar
                        </Button>
                    ) : (
                        <Button variant="outline" onClick={() => router.visit(route('pos.home'))}>
                            <ArrowLeftIcon className="size-4" />
                            Kembali ke Transaksi
                        </Button>
                    )}
                </div>
            </header>

            <div className="mx-auto flex w-full max-w-4xl flex-1 flex-col justify-center gap-4 p-6">
                {alreadyClosed ? (
                    <Card>
                        <CardContent className="flex flex-col items-center gap-4 pt-6 text-center">
                            <div className="flex size-14 items-center justify-center rounded-full bg-success/15 text-success">
                                <CheckIcon className="size-7" />
                            </div>
                            <div className="text-lg font-bold">Shift Ditutup</div>
                            <div className="text-sm text-muted-foreground">
                                Kas fisik {fmt(shift.kasFisik)} (setoran {fmt(shift.setoran)}, modal shift berikutnya{' '}
                                {fmt(shift.modalBerikutnya ?? outlet.modalAwal ?? shift.modalAwal)}) tercatat dengan selisih{' '}
                                {shift.selisih === 0
                                    ? 'Rp0'
                                    : `${shift.selisih > 0 ? 'lebih' : 'kurang'} ${fmt(Math.abs(shift.selisih))}`}
                                . Menunggu konfirmasi setoran oleh Admin Pusat.
                            </div>
                            <div className="w-full max-w-sm">
                                <StrukPaper
                                    rows={closingReceiptRows}
                                    outletName={outlet.name}
                                    outletAddress={outlet.address}
                                    width={printerSettings.width}
                                    format={receiptFormat}
                                />
                            </div>
                            {crewList.length > 0 && (
                                <div className="grid w-full max-w-lg grid-cols-2 gap-2.5 sm:grid-cols-3">
                                    {crewList.map((member) => (
                                        <div
                                            key={member.id}
                                            className="flex flex-col items-center gap-1.5 rounded-xl border border-border bg-muted/20 p-3 text-center"
                                        >
                                            <div className="text-sm font-medium">{member.name}</div>
                                            <div className="flex flex-wrap items-center justify-center gap-1">
                                                <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                                    member.shiftRole === 'kasir'
                                                        ? 'bg-primary text-primary-foreground'
                                                        : 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100'
                                                }`}>
                                                    {member.shiftRole === 'kasir' ? 'Kasir' : 'Barista'}
                                                </span>
                                                {member.shiftLabel && (
                                                    <span className="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-900 dark:bg-sky-900/50 dark:text-sky-100">
                                                        {member.shiftLabel}
                                                    </span>
                                                )}
                                            </div>
                                            {member.checkedOut && member.hasCheckoutPhoto ? (
                                                <span className="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800">
                                                    Pulang {fmtClock(member.checkedOutAt)}
                                                </span>
                                            ) : member.checkedIn ? (
                                                <Button size="sm" variant="outline" onClick={() => setCheckoutTarget(member)}>
                                                    <CameraIcon className="size-3.5" />
                                                    Absen Pulang
                                                </Button>
                                            ) : (
                                                <span className="text-[11px] text-muted-foreground">Belum check-in</span>
                                            )}
                                        </div>
                                    ))}
                                </div>
                            )}
                            {canSelfCheckout && (
                                <p className="text-xs font-medium text-amber-700 dark:text-amber-300">
                                    Silakan lakukan Absen Pulang (foto check-out) sebelum memulai shift berikutnya atau keluar.
                                </p>
                            )}
                            <div className="flex flex-wrap items-center justify-center gap-2">
                                <Button onClick={handleLogout}>
                                    <LogOutIcon className="size-4" />
                                    Keluar
                                </Button>
                                <Button variant="outline" onClick={() => router.post(route('pos.switch-kasir'))}>
                                    Mulai Shift Baru
                                </Button>
                            </div>
                        </CardContent>
                    </Card>
                ) : (
                    <>
                        {pendingOfflineCount > 0 && (
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4">
                                <span className="flex items-center gap-2 text-sm font-semibold text-amber-800 dark:text-amber-200">
                                    <TriangleAlertIcon className="size-4 shrink-0" />
                                    Ada {pendingOfflineCount} transaksi offline yang belum tersinkronkan. Sinkronkan sebelum menutup shift agar kas &amp; setoran sesuai.
                                </span>
                                <Button size="sm" disabled={syncingOffline} onClick={handleSyncOffline}>
                                    <RefreshCwIcon className={`size-4 ${syncingOffline ? 'animate-spin' : ''}`} />
                                    {syncingOffline ? 'Menyinkronkan…' : 'Sinkronkan Sekarang'}
                                </Button>
                            </div>
                        )}
                        {requiresClosingStock && !closingStockDone && (
                            <div className="flex items-center justify-between rounded-xl bg-amber-500/10 p-4">
                                <span className="flex items-center gap-2 text-sm font-semibold text-amber-700">
                                    <TriangleAlertIcon className="size-4" />
                                    Selesaikan Closing Stock terlebih dahulu sebelum menutup shift.
                                </span>
                                <Button
                                    size="sm"
                                    onClick={() => router.visit(route('pos.closing-stock'))}
                                >
                                    Ke Closing Stock
                                </Button>
                            </div>
                        )}
                        {!requiresClosingStock && !closingStockDone && (
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-sky-500/40 bg-sky-500/10 p-4">
                                <span className="text-sm font-medium text-sky-900 dark:text-sky-100">
                                    Anda bertugas di Shift 1 — Closing Stock tidak wajib dilakukan. Tutup shift untuk mencatat kas, lalu lakukan Absen Pulang dan pilih Mulai Shift Baru untuk pergantian ke Shift 2.
                                </span>
                            </div>
                        )}

                        <div className="flex flex-col gap-4 md:flex-row">
                            <div className="flex flex-1 flex-col gap-4">
                                <Card>
                                    <CardContent className="flex flex-col gap-3 pt-4">
                                        <div className="text-base font-semibold">Ringkasan Shift</div>
                                        <div className="text-[13px] text-muted-foreground">
                                            {new Date(shift.openedAt).toLocaleTimeString('id-ID', {
                                                hour: '2-digit',
                                                minute: '2-digit',
                                            })}{' '}
                                            &ndash; sekarang
                                        </div>
                                        <div className="flex flex-col divide-y divide-border">
                                            {[
                                                ['Jumlah Transaksi', `${shift.jumlahTransaksi} transaksi`],
                                                ['Transaksi Dibatalkan', `${shift.jumlahDibatalkan} transaksi`],
                                                ['Total Penjualan', fmt(shift.totalPenjualan)],
                                            ].map(([label, value]) => (
                                                <div key={label} className="flex justify-between py-2 text-sm">
                                                    <span className="text-muted-foreground">{label}</span>
                                                    <span className="font-semibold">{value}</span>
                                                </div>
                                            ))}
                                        </div>
                                    </CardContent>
                                </Card>
                                <Card>
                                    <CardContent className="flex flex-col gap-2 pt-4">
                                        <div className="text-base font-semibold">Rincian Metode Bayar</div>
                                        {[
                                            ['Tunai', shift.tunaiSales],
                                            ['QRIS', shift.qrisSales],
                                        ].map(([label, value]) => (
                                            <div key={label} className="flex justify-between text-sm">
                                                <span className="text-muted-foreground">{label}</span>
                                                <span className="font-semibold">{fmt(value)}</span>
                                            </div>
                                        ))}
                                        <div className="flex flex-col gap-1.5">
                                            <div className="flex justify-between text-sm">
                                                <span className="text-muted-foreground">Kupon</span>
                                                <span className="font-semibold">
                                                    {fmt(shift.kuponNominal ?? 0)}
                                                    {shift.kuponCount > 0 ? ` (${shift.kuponCount} transaksi)` : ''}
                                                </span>
                                            </div>
                                            {(shift.kuponItems?.length ?? 0) > 0 && (
                                                <div className="flex flex-col gap-1 border-l-2 border-border pl-3 text-[13px]">
                                                    {shift.kuponItems.map((item) => (
                                                        <div key={item.orderId} className="flex justify-between gap-2 text-muted-foreground">
                                                            <span>{item.name}</span>
                                                            <span className="font-medium tabular-nums text-foreground">
                                                                {fmt(item.total)}
                                                            </span>
                                                        </div>
                                                    ))}
                                                </div>
                                            )}
                                        </div>
                                        <p className="text-[13px] text-muted-foreground">
                                            Nilai kupon dihitung dari harga menu dan tidak dimasukkan ke total penjualan maupun kas fisik yang diterima.
                                        </p>
                                    </CardContent>
                                </Card>
                            </div>
                            <div className="w-full md:w-80">
                                <Card>
                                    <CardContent className="flex flex-col gap-3 pt-4">
                                        <div className="flex items-center justify-between gap-2">
                                            <div className="text-base font-semibold">Serah Terima Kas Tunai</div>
                                            {printerSettings.mode !== 'preview' && (
                                                <Button size="sm" variant="outline" disabled={drawerBusy} onClick={handleOpenDrawer}>
                                                    <BanknoteIcon className="size-4" />
                                                    Buka Laci
                                                </Button>
                                            )}
                                        </div>
                                        <div className="flex justify-between text-sm">
                                            <span className="text-muted-foreground">Modal awal</span>
                                            <span className="font-semibold">{fmt(shift.modalAwal)}</span>
                                        </div>
                                        <div className="flex justify-between text-sm">
                                            <span className="text-muted-foreground">Penjualan tunai</span>
                                            <span className="font-semibold">+ {fmt(shift.tunaiSales)}</span>
                                        </div>
                                        <div className="flex justify-between text-sm">
                                            <span className="text-muted-foreground">Pengeluaran dari laci</span>
                                            <span className="font-semibold">&minus; {fmt(shift.pengeluaran)}</span>
                                        </div>
                                        <div className="flex justify-between border-t border-border pt-2 text-sm">
                                            <span className="text-muted-foreground">Kas seharusnya di laci</span>
                                            <span className="font-semibold">{fmt(shift.kasSistem)}</span>
                                        </div>
                                        <div className="flex flex-col gap-1">
                                            <Label htmlFor="fisik">Kas fisik dihitung</Label>
                                            <Input
                                                id="fisik"
                                                inputMode="numeric"
                                                value={fisik}
                                                onChange={(e) => setFisik(e.target.value.replace(/\D/g, ''))}
                                            />
                                        </div>
                                        <div className="flex flex-col gap-1">
                                            <div className="flex justify-between text-sm">
                                                <span className="text-muted-foreground">Modal Awal shift berikutnya</span>
                                                <span className="font-semibold">{fmt(modalBerikutnyaNum)}</span>
                                            </div>
                                            <p className="text-[12px] text-muted-foreground">
                                                Otomatis menggunakan Modal Awal yang ditetapkan Admin Pusat untuk outlet ini.
                                            </p>
                                        </div>
                                        <div className="flex justify-between border-t border-border pt-2 text-sm">
                                            <span className="text-muted-foreground">Selisih</span>
                                            {selisihPreview === null ? (
                                                <span className="text-muted-foreground">-</span>
                                            ) : (
                                                selisihLabel(selisihPreview)
                                            )}
                                        </div>
                                        {setoranPreview !== null && (
                                            <div className="flex justify-between text-sm">
                                                <span className="text-muted-foreground">
                                                    Setoran (modal {fmt(modalBerikutnyaNum)} tetap di laci)
                                                </span>
                                                <span className="font-semibold">{fmt(setoranPreview)}</span>
                                            </div>
                                        )}
                                        <p className="text-[13px] text-muted-foreground">
                                            Ada selisih pun shift tetap bisa ditutup — selisih otomatis tercatat
                                            untuk ditinjau Pusat.
                                        </p>
                                        {props.errors?.kas_fisik && <p className="text-sm text-destructive">{props.errors.kas_fisik}</p>}
                                        <Button
                                            disabled={fisikNum === null || (requiresClosingStock && !closingStockDone) || pendingOfflineCount > 0 || processing}
                                            onClick={() => setConfirmCloseOpen(true)}
                                        >
                                            <DoorClosedIcon className="size-4" />
                                            Konfirmasi Tutup Shift
                                        </Button>
                                    </CardContent>
                                </Card>
                            </div>
                        </div>
                    </>
                )}
            </div>
            <Dialog open={confirmCloseOpen} onOpenChange={setConfirmCloseOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Tutup shift sekarang?</DialogTitle>
                        <DialogDescription>
                            Kas fisik {fmt(fisikNum)} dan Modal Awal outlet {fmt(modalBerikutnyaNum)} untuk shift berikutnya akan dicatat, lalu shift ini akan ditutup. Pastikan jumlah kas sudah benar.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" disabled={processing} onClick={() => setConfirmCloseOpen(false)}>
                            Periksa Kembali
                        </Button>
                        <Button disabled={processing} onClick={closeShift}>
                            Ya, Tutup Shift
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <Dialog open={Boolean(checkoutTarget)} onOpenChange={(nextOpen) => { if (!nextOpen) setCheckoutTarget(null); }}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Absen Pulang (Check-Out)</DialogTitle>
                        <DialogDescription>
                            Ambil foto kamera untuk mencatat waktu pulang {checkoutTarget?.name ?? 'karyawan'}.
                        </DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-col items-center gap-3">
                        <FaceCapture
                            key={checkoutTarget?.id ?? 'checkout'}
                            onCapture={submitCheckout}
                            buttonLabel="Ambil Foto Pulang"
                            disabled={checkoutBusy}
                        />
                        {(props.errors?.photo || props.errors?.kasir_id) && (
                            <p className="text-sm text-destructive">{props.errors?.photo || props.errors?.kasir_id}</p>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
            <Dialog open={printPreviewOpen} onOpenChange={setPrintPreviewOpen}>
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Pratinjau Struk Tutup Shift</DialogTitle>
                        <DialogDescription>
                            Mode printer saat ini hanya pratinjau. Pilih printer pada Pengaturan Printer untuk mencetak secara fisik.
                        </DialogDescription>
                    </DialogHeader>
                    <StrukPaper
                        rows={closingReceiptRows}
                        outletName={outlet.name}
                        outletAddress={outlet.address}
                        width={printerSettings.width}
                        format={receiptFormat}
                    />
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setPrintPreviewOpen(false)}>Tutup</Button>
                        <Button onClick={() => { setPrintPreviewOpen(false); setPrinterOpen(true); }}>
                            <PrinterIcon className="size-4" />
                            Pengaturan Printer
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            {printerOpen && (
                <PrinterSettings
                    open
                    onClose={() => setPrinterOpen(false)}
                    outletName={outlet.name}
                    outletAddress={outlet.address}
                    printerDefault={printerDefault}
                    receiptFormat={receiptFormat}
                />
            )}
            <ChangelogFab />
        </div>
    );
}
