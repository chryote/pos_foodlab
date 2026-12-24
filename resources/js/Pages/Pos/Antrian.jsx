import { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { TriangleAlertIcon, TvIcon, CheckIcon, XIcon, CheckCheckIcon, ArrowLeftIcon, CircleCheckIcon, InfoIcon, EyeIcon, PrinterIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from '@/components/ui/dialog';
import ChangelogFab from '@/components/Pos/ChangelogFab';
import StrukPaper from '@/components/Pos/StrukPaper';
import { loadPrinterSettings, printReceipt, restoreBluetoothPrinter, restoreUsbPrinter } from '@/lib/printer';

function fmt(n) {
    return 'Rp' + Math.round(n).toLocaleString('id-ID');
}

function waitMinutes(createdAt) {
    return Math.max(0, Math.floor((Date.now() - new Date(createdAt).getTime()) / 60000));
}

// Batas tunggu (menit) sebelum durasi ditandai merah — angka visual saja, bukan SLA resmi.
const WAIT_WARN_MINUTES = 10;

function ReceiptButton({ order, onOpen }) {
    const queueNo = '#' + String(order.queueNo).padStart(3, '0');

    return (
        <Button
            type="button"
            variant="outline"
            size="icon-xs"
            aria-label={`Lihat struk transaksi ${queueNo}`}
            title={`Lihat struk transaksi ${queueNo}`}
            onClick={() => onOpen(order.receipt)}
        >
            <EyeIcon className="size-4" />
        </Button>
    );
}

function OrderCard({ order, children, showWait = true, onViewReceipt }) {
    const wait = waitMinutes(order.createdAt);

    return (
        <div className="flex flex-col gap-3 rounded-xl border border-border bg-card p-4">
            <div className="flex items-center gap-4">
                <div className="flex size-16 flex-shrink-0 items-center justify-center rounded-xl bg-muted text-xl font-extrabold">
                    #{String(order.queueNo).padStart(3, '0')}
                </div>
                <div className="min-w-0 flex-1">
                    <div className="line-clamp-2 text-[15px] font-semibold leading-snug">{order.itemsSummary || order.invoiceNo}</div>
                    <div className="mt-0.5 text-[13px] text-muted-foreground">
                        {order.invoiceNo} &middot; {fmt(order.total)} &middot; {order.paymentMethod.toUpperCase()}
                    </div>
                    {showWait && (
                        <div className={`mt-1 text-base font-bold ${wait >= WAIT_WARN_MINUTES ? 'text-destructive' : 'text-primary'}`}>
                            ⏱ Menunggu {wait} menit
                        </div>
                    )}
                </div>
                <ReceiptButton order={order} onOpen={onViewReceipt} />
            </div>
            {children && <div className="flex gap-2 [&>*]:flex-1">{children}</div>}
        </div>
    );
}

function ReceiptDetailsDialog({ receipt, outletName, outletAddress, receiptFormat, printerDefault, onClose }) {
    const [printing, setPrinting] = useState(false);

    async function reprint() {
        const settings = loadPrinterSettings(printerDefault);
        if (settings.mode === 'preview') {
            toast.error('Mode printer masih pratinjau. Atur printer sebelum mencetak ulang.');

            return;
        }

        setPrinting(true);
        try {
            await printReceipt(receipt, outletName, settings, receiptFormat, outletAddress);
            toast.success('Struk dicetak ulang.');
        } catch (error) {
            if (error?.name !== 'NotFoundError') {
                toast.error(error?.message || 'Gagal mencetak ulang struk.');
            }
        } finally {
            setPrinting(false);
        }
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Detail Transaksi</DialogTitle>
                    <DialogDescription>{receipt.invoiceNo}</DialogDescription>
                </DialogHeader>
                <StrukPaper
                    receipt={receipt}
                    outletName={outletName}
                    outletAddress={outletAddress}
                    format={receiptFormat}
                />
                <DialogFooter>
                    <Button disabled={printing} onClick={reprint}>
                        <PrinterIcon className="size-4" />
                        {printing ? 'Mencetak…' : 'Cetak Ulang'}
                    </Button>
                    <Button variant="outline" onClick={onClose}>
                        Tutup
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function StatusDialog({ confirm, onClose, onConfirm }) {
    const siap = confirm.type === 'siap';
    const no = '#' + String(confirm.order.queueNo).padStart(3, '0');

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{siap ? 'Tandai pesanan siap?' : 'Pesanan sudah diambil?'}</DialogTitle>
                    <DialogDescription>
                        Nomor antrian {no} &middot; {confirm.order.itemsSummary}
                    </DialogDescription>
                </DialogHeader>
                <p className="text-sm text-muted-foreground">
                    {siap
                        ? 'Pesanan akan pindah ke "Siap Diambil" dan tampil di layar TV untuk pelanggan.'
                        : 'Pastikan pelanggan sudah menerima pesanannya. Pesanan akan masuk riwayat dan tidak bisa dikembalikan ke antrian.'}
                </p>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        onClick={() => {
                            onConfirm(confirm);
                            onClose();
                        }}
                    >
                        {siap ? <CheckIcon className="size-4" /> : <CheckCheckIcon className="size-4" />}
                        {siap ? 'Ya, Siap' : 'Ya, Sudah Diambil'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

function CancelDialog({ order, onClose, onConfirm }) {
    const [note, setNote] = useState('');

    return (
        <Dialog open onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>Ajukan Pembatalan Transaksi</DialogTitle>
                    <DialogDescription>Nomor Antrian #{String(order.queueNo).padStart(3, '0')}</DialogDescription>
                </DialogHeader>
                <p className="text-sm text-muted-foreground">
                    Transaksi ini sudah dibayar. Permintaan pembatalan akan dikirim ke Admin Pusat untuk
                    ditinjau dan disetujui sebelum benar-benar dibatalkan. Transaksi lain tetap bisa
                    berjalan seperti biasa.
                </p>
                <div className="flex flex-col gap-1.5">
                    <Label htmlFor="cancel-note">Catatan untuk Admin (opsional)</Label>
                    <Input
                        id="cancel-note"
                        placeholder="Mis. salah input menu atau pelanggan batal..."
                        maxLength={500}
                        value={note}
                        onChange={(e) => setNote(e.target.value)}
                    />
                </div>
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Batal
                    </Button>
                    <Button
                        className="bg-destructive text-white hover:bg-destructive/90 dark:bg-destructive dark:hover:bg-destructive/90"
                        onClick={() => {
                            onConfirm(order, note);
                            onClose();
                        }}
                    >
                        <TriangleAlertIcon className="size-4" />
                        Ajukan Pembatalan
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

export default function Antrian({ outlet, diproses, siap, pendingCancel, riwayat, decisions = [], receiptFormat = null, printerDefault = 'preview' }) {
    const { props } = usePage();
    const [cancelTarget, setCancelTarget] = useState(null);
    const [statusConfirm, setStatusConfirm] = useState(null);
    const [receiptTarget, setReceiptTarget] = useState(null);

    useEffect(() => {
        restoreUsbPrinter();
        restoreBluetoothPrinter();

        const interval = setInterval(() => {
            router.reload({ only: ['diproses', 'siap', 'pendingCancel', 'riwayat', 'decisions'] });
        }, 7000);
        return () => clearInterval(interval);
    }, []);

    function requestCancel(order, note = '') {
        router.post(route('pos.antrian.cancel', order.id), { note });
    }

    function applyStatus({ type, order }) {
        router.post(route(type === 'siap' ? 'pos.antrian.siap' : 'pos.antrian.diambil', order.id));
    }

    function acknowledge() {
        router.post(route('pos.antrian.decisions.ack'), {}, { preserveScroll: true });
    }

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex flex-wrap items-center justify-between gap-3 border-b border-border bg-card px-3 py-3 sm:px-6 sm:py-4">
                <div className="min-w-0">
                    <div className="truncate font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Antrian Pesanan</div>
                </div>
                <div className="ml-auto flex shrink-0 gap-2">
                    <Button variant="outline" onClick={() => window.open(route('pos.tv-board', { outlet: outlet.id }), '_blank')}>
                        <TvIcon className="size-4" />
                        Tampilan Layar TV
                    </Button>
                    <Button
                        variant="outline"
                        aria-label="Kembali ke Transaksi"
                        title="Kembali ke Transaksi"
                        onClick={() => router.visit(route('pos.home'))}
                    >
                        <ArrowLeftIcon className="size-4" />
                        <span className="hidden sm:inline">Kembali ke Transaksi</span>
                    </Button>
                </div>
            </header>
            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-6 overflow-y-auto p-6">
                {props.errors?.cancel && <p className="text-sm text-destructive">{props.errors.cancel}</p>}

                {decisions.length > 0 && (
                    <section className="flex flex-col gap-2">
                        {decisions.map((d) => (
                            <div
                                key={d.id}
                                className={`flex items-center gap-3 rounded-xl border p-4 ${
                                    d.status === 'disetujui'
                                        ? 'border-green-300 bg-green-50 text-green-900'
                                        : 'border-border bg-muted text-foreground'
                                }`}
                            >
                                {d.status === 'disetujui' ? <CircleCheckIcon className="size-5 flex-shrink-0" /> : <InfoIcon className="size-5 flex-shrink-0" />}
                                <div className="flex-1 text-sm font-medium">
                                    <div>
                                        {d.status === 'disetujui'
                                            ? `Pembatalan #${String(d.queueNo).padStart(3, '0')} disetujui Admin — pesanan dibatalkan.`
                                            : `Pembatalan #${String(d.queueNo).padStart(3, '0')} ditolak Admin — pesanan dilanjutkan.`}
                                    </div>
                                    {d.decisionNote && (
                                        <div className="mt-0.5 text-xs font-normal opacity-80">Catatan: {d.decisionNote}</div>
                                    )}
                                </div>
                            </div>
                        ))}
                        <Button size="sm" variant="outline" className="self-end" onClick={acknowledge}>
                            Mengerti
                        </Button>
                    </section>
                )}

                <div className="grid items-start gap-6 md:grid-cols-2">
                <section>
                    <div className="mb-2 text-lg font-bold">Sedang Diproses</div>
                    <div className="flex flex-col gap-2">
                        {diproses.length === 0 && (
                            <p className="text-sm text-muted-foreground">Tidak ada pesanan diproses.</p>
                        )}
                        {diproses.map((o) => (
                            <OrderCard key={o.id} order={o} onViewReceipt={setReceiptTarget}>
                                <Button size="sm" onClick={() => setStatusConfirm({ type: 'siap', order: o })}>
                                    <CheckIcon className="size-4" />
                                    Tandai Siap
                                </Button>
                                <Button size="sm" variant="outline" onClick={() => setCancelTarget(o)}>
                                    <XIcon className="size-4" />
                                    Batalkan
                                </Button>
                            </OrderCard>
                        ))}
                    </div>
                </section>

                <section>
                    <div className="mb-2 text-lg font-bold">Siap Diambil</div>
                    <div className="flex flex-col gap-2">
                        {siap.length === 0 && (
                            <p className="text-sm text-muted-foreground">Tidak ada pesanan siap diambil.</p>
                        )}
                        {siap.map((o) => (
                            <OrderCard key={o.id} order={o} onViewReceipt={setReceiptTarget}>
                                <Button size="sm" onClick={() => setStatusConfirm({ type: 'diambil', order: o })}>
                                    <CheckCheckIcon className="size-4" />
                                    Sudah Diambil
                                </Button>
                                <Button size="sm" variant="outline" onClick={() => setCancelTarget(o)}>
                                    <XIcon className="size-4" />
                                    Batalkan
                                </Button>
                            </OrderCard>
                        ))}
                    </div>
                </section>

                </div>
                <div className='grid items-start gap-6 md:grid-cols-2'>
                    <section>
                        <div className="mb-1 text-lg font-bold">Menunggu Persetujuan Pembatalan</div>
                        <p className="mb-2 text-[13px] text-muted-foreground">
                            Permintaan sudah dikirim ke Admin Pusat untuk ditinjau.
                        </p>
                        <div className="flex flex-col gap-2">
                            {pendingCancel.length === 0 && (
                                <p className="text-sm text-muted-foreground">Tidak ada permintaan pembatalan menunggu.</p>
                            )}
                            {pendingCancel.map((o) => (
                                <OrderCard key={o.id} order={o} showWait={false} onViewReceipt={setReceiptTarget}>
                                    <span className="max-w-48 text-right text-[13px] italic text-muted-foreground">
                                        Menunggu keputusan Admin Pusat melalui panel Admin.
                                    </span>
                                </OrderCard>
                            ))}
                        </div>
                    </section>
                    <section>
                        <div className="mb-2 text-lg font-bold">Riwayat Hari Ini</div>
                        <div className="flex flex-col divide-y divide-border">
                            {riwayat.length === 0 && (
                                <p className="text-sm text-muted-foreground">Belum ada riwayat.</p>
                            )}
                            {riwayat.map((o) => (
                                <div key={o.id} className="flex items-center justify-between py-2 text-sm">
                                    <span>
                                        #{String(o.queueNo).padStart(3, '0')} &middot; {fmt(o.total)}
                                    </span>
                                    <div className="flex items-center gap-2">
                                        <ReceiptButton order={o} onOpen={setReceiptTarget} />
                                        <span
                                            className={`font-semibold ${
                                                o.status === 'dibatalkan' ? 'text-destructive' : 'text-success'
                                            }`}
                                        >
                                            {o.status === 'dibatalkan' ? 'Dibatalkan' : 'Diambil'}
                                        </span>
                                    </div>
                                </div>
                            ))}
                        </div>
                    </section>
                </div>
            </div>

            {statusConfirm && (
                <StatusDialog confirm={statusConfirm} onClose={() => setStatusConfirm(null)} onConfirm={applyStatus} />
            )}

            {receiptTarget && (
                <ReceiptDetailsDialog
                    receipt={receiptTarget}
                    outletName={outlet.name}
                    outletAddress={outlet.address}
                    receiptFormat={receiptFormat}
                    printerDefault={printerDefault}
                    onClose={() => setReceiptTarget(null)}
                />
            )}

            {cancelTarget && (
                <CancelDialog
                    order={cancelTarget}
                    onClose={() => setCancelTarget(null)}
                    onConfirm={requestCancel}
                />
            )}
            <ChangelogFab />
        </div>
    );
}
