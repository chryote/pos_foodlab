import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { LockIcon, LogOutIcon } from 'lucide-react';
import PurchaseOrderApprovalList from '@/components/Pos/PurchaseOrderApprovalList';
import ReturnRequestApprovalList from '@/components/Pos/ReturnRequestApprovalList';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';

function fmt(n) {
    return 'Rp' + Math.round(n).toLocaleString('id-ID');
}

function fmtDate(iso) {
    return iso ? new Date(iso).toLocaleString('id-ID') : '-';
}

/**
 * KAS Fase 10 — pengambilan kas dari shift yang sudah ditutup, bisa
 * mencakup beberapa shift sekaligus (keputusan sesi perencanaan). SPV masuk
 * lewat halaman login (tidak ada lagi overlay SPV di layar kasir).
 */
function CashHandoverPanel({ closedShiftsAwaitingHandover, myHandovers, errors }) {
    const [selected, setSelected] = useState([]);
    const [totalKasFisik, setTotalKasFisik] = useState('');
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    // Setoran per shift = kas fisik − modal awal (modal tetap di outlet).
    // Total terisi otomatis dari shift terpilih; SPV tetap bisa menimpanya
    // dengan hasil hitung fisik sungguhan.
    function toggle(id) {
        const next = selected.includes(id) ? selected.filter((x) => x !== id) : [...selected, id];
        setSelected(next);
        setTotalKasFisik(next.length ? String(Math.round(expectedFor(next))) : '');
        setNote('');
    }

    // Jumlah menurut sistem untuk shift terpilih; bila SPV mengubahnya, alasan wajib (dicatat dan terlihat Admin Pusat).
    function expectedFor(ids) {
        return closedShiftsAwaitingHandover.filter((s) => ids.includes(s.id)).reduce((acc, s) => acc + (s.setoran ?? 0), 0);
    }
    const expected = Math.round(expectedFor(selected));
    const differs = selected.length > 0 && totalKasFisik !== '' && Math.abs(Number(totalKasFisik) - expected) > 0.5;

    function submitHandover() {
        if (selected.length === 0 || !totalKasFisik) return;
        setProcessing(true);
        router.post(
            route('pos.spv.handovers.take'),
            { shift_ids: selected, total_kas_fisik: totalKasFisik, note: differs ? note : '' },
            {
                onSuccess: () => {
                    setSelected([]);
                    setTotalKasFisik('');
                    setNote('');
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    function markDeposited(id) {
        setProcessing(true);
        router.post(route('pos.spv.handovers.deposit', id), {}, { onFinish: () => setProcessing(false) });
    }

    return (
        <div className="flex flex-col gap-3">
            <div className="text-base font-semibold">Pengambilan Kas</div>
            {closedShiftsAwaitingHandover.length === 0 ? (
                <p className="text-sm text-muted-foreground">Tidak ada shift tertutup yang menunggu diambil.</p>
            ) : (
                <>
                    <div className="flex flex-col gap-1">
                        {closedShiftsAwaitingHandover.map((s) => (
                            <div key={s.id} className="rounded-lg border border-border bg-card p-2 text-sm">
                                <label className="flex items-center justify-between gap-2">
                                    <span className="flex items-center gap-2">
                                        <input type="checkbox" checked={selected.includes(s.id)} onChange={() => toggle(s.id)} />
                                        Shift ditutup {fmtDate(s.closedAt)}
                                    </span>
                                    <span className="font-semibold">Setoran {fmt(s.setoran ?? 0)}</span>
                                </label>
                                <div className="mt-1 pl-6 text-[13px] text-muted-foreground">
                                    Selisih kas {s.selisih === 0 ? 'Rp0' : fmt(s.selisih ?? 0)}
                                    {' · '}Pengeluaran dari laci {fmt(s.pengeluaran ?? 0)}
                                </div>
                                {s.expenses?.length > 0 && (
                                    <ul className="mt-1 pl-6 text-[13px] text-muted-foreground">
                                        {s.expenses.map((e) => (
                                            <li key={e.id}>
                                                {fmt(e.nominal)} &middot; {e.category ?? 'Tanpa kategori'}
                                                {e.needs ? ` (${e.needs})` : ''}
                                                {e.note ? ` · ${e.note}` : ''}
                                                {e.photoUrl && (
                                                    <>
                                                        {' · '}
                                                        <a href={e.photoUrl} target="_blank" rel="noreferrer" className="underline">
                                                            foto nota
                                                        </a>
                                                    </>
                                                )}
                                            </li>
                                        ))}
                                    </ul>
                                )}
                            </div>
                        ))}
                    </div>
                    <Input
                        type="number"
                        min="0"
                        placeholder="Total setoran yang diambil SPV (kas fisik − modal awal)"
                        value={totalKasFisik}
                        onChange={(e) => setTotalKasFisik(e.target.value)}
                    />
                    {selected.length > 0 && (
                        <p className="text-[13px] text-muted-foreground">Menurut sistem: {fmt(expected)} (kas fisik − modal awal, dijumlahkan per shift).</p>
                    )}
                    {differs && (
                        <Input
                            placeholder="Alasan jumlah berbeda dari sistem (wajib)"
                            value={note}
                            maxLength={500}
                            onChange={(e) => setNote(e.target.value)}
                        />
                    )}
                    {errors.handover && <p className="text-sm text-destructive">{errors.handover}</p>}
                    <Button disabled={processing || selected.length === 0 || !totalKasFisik || (differs && !note.trim())} onClick={submitHandover}>
                        Ambil Setoran dari Shift Terpilih
                    </Button>
                </>
            )}

            {myHandovers.length > 0 && (
                <div className="border-t border-border pt-3">
                    <div className="mb-2 text-sm font-semibold">Handover Berjalan</div>
                    {myHandovers.map((h) => (
                        <div key={h.id} className="mb-2 flex items-center justify-between rounded-lg border border-border bg-card p-2 text-sm">
                            <div>
                                <div>{fmt(h.totalKasFisik)} &middot; {h.shiftCount} shift</div>
                                <div className="text-[13px] text-muted-foreground">diambil {fmtDate(h.takenAt)}</div>
                            </div>
                            {h.status === 'diambil' ? (
                                <Button size="sm" disabled={processing} onClick={() => markDeposited(h.id)}>
                                    Tandai Sudah Disetor
                                </Button>
                            ) : (
                                <span className="text-[13px] text-amber-600">Menunggu konfirmasi Pusat</span>
                            )}
                        </div>
                    ))}
                </div>
            )}
        </div>
    );
}

/**
 * Halaman SPV berdiri sendiri — dipakai kalau SPV login lewat pintu depan
 * (device belum ada kasir yang aktif sama sekali). Data panel (`props.spv.panel`)
 * sudah di-share global lewat HandleInertiaRequests, sama persis dengan yang
 * dipakai overlay SPV di dalam Transaksi — jadi actionnya (setujui/tolak/ambil
 * setoran) juga sama, cuma bungkusnya halaman penuh, bukan dialog.
 */
export default function SpvDashboard({ outlet }) {
    const { props } = usePage();
    const panel = props.spv?.panel ?? {
        shift: null,
        pendingCancellations: [],
        pendingPurchaseOrders: [],
        pendingReturnRequests: [],
        closedShiftsAwaitingHandover: [],
        myHandovers: [],
    };
    const errors = props.errors ?? {};

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Panel SPV Regional</div>
                </div>
                <Button variant="outline" onClick={() => router.post(route('pos.spv.logout'))}>
                    <LogOutIcon className="size-4" />
                    Keluar
                </Button>
            </header>
            <div className="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-4 p-6">
                <Card>
                    <CardContent className="flex flex-col gap-4 pt-4">
                        {panel.shift ? (
                            <div className="flex flex-col gap-2 rounded-lg border border-border bg-muted/30 p-3">
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">Modal Awal</span>
                                    <span className="flex items-center gap-1 font-semibold">
                                        {fmt(panel.shift.modalAwal)} <LockIcon className="size-3.5" />
                                    </span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">Total Penjualan</span>
                                    <span className="font-semibold">{fmt(panel.shift.totalPenjualan)}</span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">Pengeluaran dari Laci</span>
                                    <span className="font-semibold">{fmt(panel.shift.pengeluaran)}</span>
                                </div>
                                <div className="flex justify-between text-sm">
                                    <span className="text-muted-foreground">Kas Sistem (modal + tunai − pengeluaran)</span>
                                    <span className="font-semibold">{fmt(panel.shift.kasSistem)}</span>
                                </div>
                                <p className="text-[13px] text-muted-foreground">
                                    Nominal modal terkunci — tidak dapat diubah kasir selama sesi SPV aktif.
                                </p>
                            </div>
                        ) : (
                            <p className="text-sm text-muted-foreground">Tidak ada shift yang sedang berjalan.</p>
                        )}

                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="flex flex-col gap-2 pt-4">
                        <div className="text-base font-semibold">Permintaan Pembatalan Menunggu</div>
                        {panel.pendingCancellations.length === 0 && (
                            <p className="text-sm text-muted-foreground">Tidak ada permintaan menunggu.</p>
                        )}
                        {panel.pendingCancellations.map((cr) => (
                            <div
                                key={cr.id}
                                className="flex items-center justify-between rounded-lg border border-border bg-card p-3"
                            >
                                <div className="text-sm">
                                    <div className="font-semibold">#{String(cr.queueNo).padStart(3, '0')}</div>
                                    <div className="text-[13px] text-muted-foreground">
                                        {fmt(cr.total)} &middot; diajukan {cr.requestedBy}
                                    </div>
                                </div>
                                <div className="flex gap-2">
                                    <Button
                                        size="sm"
                                        onClick={() => router.post(route('pos.antrian.cancellation.approve', cr.id))}
                                    >
                                        Setujui
                                    </Button>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        onClick={() => router.post(route('pos.antrian.cancellation.reject', cr.id))}
                                    >
                                        Tolak
                                    </Button>
                                </div>
                            </div>
                        ))}
                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="pt-4">
                        <PurchaseOrderApprovalList pendingPurchaseOrders={panel.pendingPurchaseOrders} />
                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="pt-4">
                        <ReturnRequestApprovalList pendingReturnRequests={panel.pendingReturnRequests} />
                    </CardContent>
                </Card>

                <Card>
                    <CardContent className="pt-4">
                        <CashHandoverPanel
                            closedShiftsAwaitingHandover={panel.closedShiftsAwaitingHandover}
                            myHandovers={panel.myHandovers}
                            errors={errors}
                        />
                    </CardContent>
                </Card>
            </div>
        </div>
    );
}
