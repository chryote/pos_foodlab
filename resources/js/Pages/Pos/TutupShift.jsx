import { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { ArrowLeftIcon, BanknoteIcon, CameraIcon, CheckIcon, TriangleAlertIcon, DoorClosedIcon, LogOutIcon } from 'lucide-react';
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
import { loadPrinterSettings, openCashDrawer, restoreUsbPrinter } from '@/lib/printer';
import ChangelogFab from '@/components/Pos/ChangelogFab';
import FaceCapture from '@/components/Pos/FaceCapture';

function fmt(n) {
    return 'Rp' + Math.round(n).toLocaleString('id-ID');
}

function fmtClock(iso) {
    return iso
        ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
        : '';
}

export default function TutupShift({ outlet, closingStockDone, shift, shiftCrew = [], selfAttendance = null, printerDefault = 'preview' }) {
    const { props } = usePage();
    const [fisik, setFisik] = useState('');
    const [modalBerikutnya, setModalBerikutnya] = useState(() =>
        shift.modalAwal !== undefined && shift.modalAwal !== null ? String(Math.round(shift.modalAwal)) : ''
    );
    const [processing, setProcessing] = useState(false);
    const [drawerBusy, setDrawerBusy] = useState(false);
    const [confirmCloseOpen, setConfirmCloseOpen] = useState(false);
    const [checkoutTarget, setCheckoutTarget] = useState(null);
    const [checkoutBusy, setCheckoutBusy] = useState(false);
    const printerSettings = loadPrinterSettings(printerDefault);

    const crewList = shiftCrew.length > 0 ? shiftCrew : (selfAttendance ? [{ ...selfAttendance, shiftRole: 'kasir' }] : []);
    const pendingCheckouts = crewList.filter((m) => m.checkedIn && !m.checkedOut);

    useEffect(() => {
        restoreUsbPrinter();
    }, []);

    useEffect(() => {
        setModalBerikutnya(
            shift.modalAwal !== undefined && shift.modalAwal !== null ? String(Math.round(shift.modalAwal)) : ''
        );
    }, [shift.id, shift.modalAwal]);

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

    const alreadyClosed = shift.status === 'ditutup';
    const fisikNum = fisik === '' ? null : Number(fisik);
    const modalBerikutnyaNum = modalBerikutnya === '' ? null : Number(modalBerikutnya);
    const selisihPreview = fisikNum !== null ? fisikNum - shift.kasSistem : null;
    const setoranPreview = fisikNum !== null && modalBerikutnyaNum !== null ? fisikNum - modalBerikutnyaNum : null;

    function closeShift() {
        setConfirmCloseOpen(false);
        setProcessing(true);
        router.post(
            route('pos.tutup-shift.store'),
            { kas_fisik: fisikNum, modal_berikutnya: modalBerikutnyaNum },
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

    const canSelfCheckout = Boolean(selfAttendance?.checkedIn && !selfAttendance?.checkedOut);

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
                    <div className="text-sm text-muted-foreground">Tutup Shift</div>
                </div>
                <div className="flex items-center gap-2">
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
                        <Button variant="outline" onClick={() => router.post(route('pos.logout'))}>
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
                                {fmt(shift.modalBerikutnya ?? shift.modalAwal)}) tercatat dengan selisih{' '}
                                {shift.selisih === 0
                                    ? 'Rp0'
                                    : `${shift.selisih > 0 ? 'lebih' : 'kurang'} ${fmt(Math.abs(shift.selisih))}`}
                                . Menunggu konfirmasi setoran oleh Admin Pusat.
                            </div>
                            {crewList.length > 0 && (
                                <div className="grid w-full max-w-lg grid-cols-2 gap-2.5 sm:grid-cols-3">
                                    {crewList.map((member) => (
                                        <div
                                            key={member.id}
                                            className="flex flex-col items-center gap-1.5 rounded-xl border border-border bg-muted/20 p-3 text-center"
                                        >
                                            <div className="text-sm font-medium">{member.name}</div>
                                            <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                                member.shiftRole === 'kasir'
                                                    ? 'bg-primary text-primary-foreground'
                                                    : 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100'
                                            }`}>
                                                {member.shiftRole === 'kasir' ? 'Kasir' : 'Barista'}
                                            </span>
                                            {member.checkedOut ? (
                                                <div className="flex flex-col items-center gap-1.5">
                                                    <span className="rounded-full bg-emerald-100 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-800">
                                                        Pulang {fmtClock(member.checkedOutAt)}
                                                    </span>
                                                    {!member.hasCheckoutPhoto && (
                                                        <Button size="sm" variant="outline" onClick={() => setCheckoutTarget(member)}>
                                                            <CameraIcon className="size-3.5" />
                                                            Foto Pulang
                                                        </Button>
                                                    )}
                                                </div>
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
                            <div className="flex flex-wrap items-center justify-center gap-2">
                                <Button onClick={() => router.post(route('pos.logout'))}>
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
                        {!closingStockDone && (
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

                        {pendingCheckouts.length > 0 && (
                            <Card>
                                <CardContent className="flex flex-col gap-3 pt-4">
                                    <div className="text-sm font-semibold">Presensi Pulang Karyawan Shift Ini</div>
                                    <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                        {crewList.map((member) => (
                                            <div
                                                key={member.id}
                                                className="flex flex-col items-center justify-between gap-2 rounded-xl border border-border p-3 text-center"
                                            >
                                                <div className="text-sm font-medium">{member.name}</div>
                                                <span className={`rounded-full px-2 py-0.5 text-[11px] font-semibold ${
                                                    member.shiftRole === 'kasir'
                                                        ? 'bg-primary text-primary-foreground'
                                                        : 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100'
                                                }`}>
                                                    {member.shiftRole === 'kasir' ? 'Kasir' : 'Barista'}
                                                </span>
                                                {member.checkedOut ? (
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
                                </CardContent>
                            </Card>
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
                                            ['Kupon', shift.kuponSales],
                                        ].map(([label, value]) => (
                                            <div key={label} className="flex justify-between text-sm">
                                                <span className="text-muted-foreground">{label}</span>
                                                <span className="font-semibold">
                                                    {fmt(value)}
                                                    {label === 'Kupon' && shift.kuponCount > 0 ? ` (${shift.kuponCount} transaksi)` : ''}
                                                </span>
                                            </div>
                                        ))}
                                        <p className="text-[13px] text-muted-foreground">
                                            Kupon ditampilkan Rp0 di rekap kas — bukan kas fisik yang diterima.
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
                                            <Label htmlFor="modalBerikutnya">Modal untuk shift berikutnya</Label>
                                            <Input
                                                id="modalBerikutnya"
                                                inputMode="numeric"
                                                value={modalBerikutnya}
                                                onChange={(e) => setModalBerikutnya(e.target.value.replace(/\D/g, ''))}
                                            />
                                            <p className="text-[12px] text-muted-foreground">
                                                Ditinggal di laci dan otomatis dipakai saat shift berikutnya dibuka.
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
                                        {props.errors?.modal_berikutnya && <p className="text-sm text-destructive">{props.errors.modal_berikutnya}</p>}
                                        <Button
                                            disabled={fisikNum === null || modalBerikutnyaNum === null || !closingStockDone || processing}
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
                            Kas fisik {fmt(fisikNum)} dan modal shift berikutnya {fmt(modalBerikutnyaNum)} akan dicatat, lalu shift ini akan ditutup. Pastikan jumlah kas sudah benar.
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
            <ChangelogFab />
        </div>
    );
}
