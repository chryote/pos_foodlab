import { useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { toast } from 'sonner';
import { ArrowLeftIcon, RefreshCwIcon, SearchIcon, TriangleAlertIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { GroupHeading, groupItems } from '@/lib/groups';
import { makeIdempotencyKey } from '@/lib/idempotency';
import { getPendingOrderCount, syncOfflineOrders } from '@/lib/offlinePos';
import ChangelogFab from '@/components/Pos/ChangelogFab';

function fmtQty(n) {
    return Number(n).toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

function rugiDisplay(stokAkhir, realValue, unit) {
    if (realValue === undefined || realValue === '' || realValue === null) {
        return <span className="text-muted-foreground">-</span>;
    }

    const diff = Number(realValue) - Number(stokAkhir);

    if (diff < -1e-9) {
        return <span className="font-semibold text-destructive">{fmtQty(Math.abs(diff))} {unit}</span>;
    }

    if (diff > 1e-9) {
        return (
            <span className="font-medium text-success">
                0 <span className="text-xs font-normal">(+{fmtQty(diff)})</span>
            </span>
        );
    }

    return <span className="font-medium text-success">0</span>;
}

function ClosingStockTable({ rows, editable, values, onChangeReal, onFocusReal, onBlurReal }) {
    return (
        <div className="overflow-x-auto rounded-lg border border-border bg-card">
            <table className="w-full border-collapse text-sm">
                <thead>
                    <tr className="border-b border-border bg-muted/40 text-xs font-semibold uppercase tracking-wide text-muted-foreground">
                        <th className="px-4 py-2.5 text-left">Item</th>
                        <th className="px-4 py-2.5 text-right">Stok Awal</th>
                        <th className="px-4 py-2.5 text-right">Penjualan</th>
                        <th className="px-4 py-2.5 text-right">Stock Akhir</th>
                        <th className="px-4 py-2.5 text-right">Real</th>
                        <th className="px-4 py-2.5 text-right">Rugi</th>
                    </tr>
                </thead>
                <tbody className="divide-y divide-border">
                    {rows.map((row, idx) => {
                        const stokAkhir = row.stokAkhir ?? row.stokSistem ?? 0;
                        const realVal = editable ? values[row.id] : row.stokReal;
                        const isLoss =
                            realVal !== undefined &&
                            realVal !== '' &&
                            realVal !== null &&
                            Number(realVal) < Number(stokAkhir) - 1e-9;

                        return (
                            <tr key={row.id ?? idx} className={isLoss ? 'bg-destructive/5' : 'hover:bg-muted/20'}>
                                <td className="px-4 py-2.5">
                                    <div className="font-semibold text-foreground">{row.name}</div>
                                    <div className="text-xs text-muted-foreground">{row.unit}</div>
                                </td>
                                <td className="px-4 py-2.5 text-right tabular-nums">
                                    <div>{fmtQty(row.stokAwal ?? 0)}</div>
                                    {editable && Number(row.addedToday) > 0 && (
                                        <div className="text-[11px] text-emerald-700 dark:text-emerald-400">
                                            +{fmtQty(row.addedToday)} masuk
                                        </div>
                                    )}
                                </td>
                                <td className="px-4 py-2.5 text-right tabular-nums text-muted-foreground">
                                    {fmtQty(row.penjualan ?? 0)}
                                </td>
                                <td className="px-4 py-2.5 text-right font-medium tabular-nums">
                                    {fmtQty(stokAkhir)}
                                </td>
                                <td className="px-4 py-2.5 text-right tabular-nums">
                                    {editable ? (
                                        <Input
                                            className="ml-auto h-9 w-28 text-right tabular-nums"
                                            inputMode="decimal"
                                            placeholder="0"
                                            aria-label={`Stok real ${row.name}`}
                                            value={realVal ?? ''}
                                            onChange={(e) => onChangeReal(row.id, e.target.value)}
                                            onFocus={() => onFocusReal(row.id)}
                                            onBlur={() => onBlurReal(row.id)}
                                        />
                                    ) : (
                                        <span className="font-medium">{fmtQty(row.stokReal)}</span>
                                    )}
                                </td>
                                <td className="px-4 py-2.5 text-right tabular-nums">
                                    {rugiDisplay(stokAkhir, realVal, row.unit)}
                                </td>
                            </tr>
                        );
                    })}
                </tbody>
            </table>
        </div>
    );
}

export default function ClosingStock({ outlet, kasirShift = null, requiresClosingStock = true, hasOpenShift, ingredients, done, result }) {
    const { props } = usePage();
    const [values, setValues] = useState({});
    const [processing, setProcessing] = useState(false);
    const [query, setQuery] = useState('');
    const [onlyEmpty, setOnlyEmpty] = useState(false);
    const [activeInputId, setActiveInputId] = useState(null);
    const [confirmSaveOpen, setConfirmSaveOpen] = useState(false);
    const [pendingOfflineCount, setPendingOfflineCount] = useState(0);
    const [syncingOffline, setSyncingOffline] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [values]);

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
                refreshUrl: route('pos.closing-stock'),
            });
            const remaining = await getPendingOrderCount(outlet.id);
            setPendingOfflineCount(remaining);
            if (res.offline) {
                toast.error('Perangkat masih offline. Coba lagi setelah terhubung internet.');
                return;
            }
            if ((res.syncedCount || 0) + (res.duplicateCount || 0) > 0) {
                toast.success('Transaksi offline disinkronkan. Data stok diperbarui.');
                router.reload();
            } else if (res.failedCount > 0) {
                toast.error('Ada transaksi offline yang gagal disinkronkan. Periksa di halaman Transaksi.');
            }
        } finally {
            setSyncingOffline(false);
        }
    }

    const isFilled = (id) => values[id] !== undefined && values[id] !== '';
    const filledCount = ingredients.filter((i) => isFilled(i.id)).length;
    const allFilled = filledCount === ingredients.length;
    const percent = ingredients.length ? Math.round((filledCount / ingredients.length) * 100) : 0;

    // Kelompok tetap dihitung dari SELURUH bahan (progres tidak ikut berubah saat dicari/disaring).
    const groups = useMemo(() => groupItems(ingredients, (i) => i.group), [ingredients]);
    const q = query.trim().toLowerCase();
    const visible = (i) =>
        (!q || i.name.toLowerCase().includes(q)) &&
        (!onlyEmpty || !isFilled(i.id) || activeInputId === i.id);

    function updateReal(id, raw) {
        const cleaned = raw.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1');
        setValues((prev) => ({ ...prev, [id]: cleaned }));
    }

    function finishEditingReal(id) {
        setActiveInputId((activeId) => (activeId === id ? null : activeId));
    }

    function save() {
        setConfirmSaveOpen(false);
        setProcessing(true);
        router.post(
            route('pos.closing-stock.store'),
            {
                idempotency_key: idempotencyKeyRef.current,
                items: ingredients.map((i) => ({
                    ingredient_id: i.id,
                    stok_real: Number(values[i.id] || 0),
                })),
            },
            {
                onSuccess: () => {
                    idempotencyKeyRef.current = makeIdempotencyKey();
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">
                        Closing Stock Harian{kasirShift ? ` · Shift ${kasirShift}` : ''}
                    </div>
                </div>
                <div className="flex items-center gap-3">
                    <span
                        className={`rounded-full px-3 py-1 text-[13px] font-semibold ${
                            done ? 'bg-success/15 text-success' : 'bg-amber-500/15 text-amber-700'
                        }`}
                    >
                        {done ? 'Sudah Disimpan' : 'Belum Disimpan'}
                    </span>
                    <Button variant="outline" onClick={() => router.visit(route('pos.home'))}>
                        <ArrowLeftIcon className="size-4" />
                        Kembali ke Transaksi
                    </Button>
                </div>
            </header>

            {done ? (
                <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-4 p-6">
                    <p className="text-sm text-muted-foreground">
                        Closing stock shift ini sudah tersimpan dan tidak bisa diubah lagi.
                    </p>
                    {groupItems(result.items, (it) => it.group).map((g) => (
                        <section key={g.label} className="flex flex-col gap-2">
                            <h3 className="pt-2 text-[15px] font-bold">{g.label}</h3>
                            <ClosingStockTable rows={g.items} editable={false} values={values} onChangeReal={updateReal} />
                        </section>
                    ))}
                </div>
            ) : (
                <>
                    {/* Penghitung progres + pencarian: menempel di atas saat daftar digulir */}
                    <div className="sticky top-0 z-10 border-b border-border bg-background/95 backdrop-blur">
                        <div className="mx-auto flex w-full max-w-6xl flex-col gap-3 px-6 py-3">
                            <div>
                                <div className="flex items-baseline justify-between">
                                    <span className="text-sm font-semibold">{filledCount}/{ingredients.length} bahan terisi</span>
                                    <span className="text-[13px] text-muted-foreground">{percent}%</span>
                                </div>
                                <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-muted" role="progressbar" aria-valuenow={percent} aria-valuemin={0} aria-valuemax={100}>
                                    <div className={`h-full rounded-full transition-all ${allFilled ? 'bg-success' : 'bg-primary'}`} style={{ width: `${percent}%` }} />
                                </div>
                            </div>
                            <div className="flex gap-2">
                                <div className="relative flex-1">
                                    <SearchIcon className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                                    <Input className="pl-9" placeholder="Cari bahan…" value={query} onChange={(e) => setQuery(e.target.value)} />
                                </div>
                                <Button variant={onlyEmpty ? 'default' : 'outline'} onClick={() => setOnlyEmpty((v) => !v)} aria-pressed={onlyEmpty}>
                                    Belum diisi
                                </Button>
                            </div>
                        </div>
                    </div>

                    <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-4 p-6 pb-4">
                        {pendingOfflineCount > 0 && (
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-500/40 bg-amber-500/10 p-4">
                                <span className="flex items-center gap-2 text-sm font-semibold text-amber-800 dark:text-amber-200">
                                    <TriangleAlertIcon className="size-4 shrink-0" />
                                    Ada {pendingOfflineCount} transaksi offline yang belum tersinkronkan. Sinkronkan terlebih dahulu agar pemakaian stok akurat.
                                </span>
                                <Button size="sm" disabled={syncingOffline} onClick={handleSyncOffline}>
                                    <RefreshCwIcon className={`size-4 ${syncingOffline ? 'animate-spin' : ''}`} />
                                    {syncingOffline ? 'Menyinkronkan…' : 'Sinkronkan Sekarang'}
                                </Button>
                            </div>
                        )}
                        {!requiresClosingStock && (
                            <div className="flex flex-wrap items-center justify-between gap-3 rounded-xl border border-sky-500/40 bg-sky-500/10 p-4">
                                <span className="text-sm font-medium text-sky-900 dark:text-sky-100">
                                    Anda bertugas di Shift 1 — Closing Stock tidak wajib dilakukan. Langsung ke Tutup Shift jika ingin mengakhiri shift dan berganti ke Shift 2.
                                </span>
                                <Button size="sm" variant="outline" onClick={() => router.visit(route('pos.tutup-shift'))}>
                                    Ke Tutup Shift
                                </Button>
                            </div>
                        )}
                        {!hasOpenShift && <p className="text-sm text-destructive">Buka shift dulu di halaman Transaksi.</p>}
                        {props.errors?.items && <p className="text-sm text-destructive">{props.errors.items}</p>}
                        <p className="text-sm text-muted-foreground">
                            Stok Awal adalah stok kemarin ditambah stok masuk hari ini di outlet. Masukkan stok fisik riil (Real) — jika Real lebih kecil dari Stock Akhir akan tercatat sebagai Rugi.
                        </p>

                        {groups.map((g) => {
                            const rows = g.items.filter(visible);
                            if (rows.length === 0) return null;

                            return (
                                <section key={g.label} className="flex flex-col gap-2">
                                    <GroupHeading label={g.label} filled={g.items.filter((i) => isFilled(i.id)).length} total={g.items.length} />
                                    <ClosingStockTable
                                        rows={rows}
                                        editable
                                        values={values}
                                        onChangeReal={updateReal}
                                        onFocusReal={setActiveInputId}
                                        onBlurReal={finishEditingReal}
                                    />
                                </section>
                            );
                        })}

                        {groups.every((g) => g.items.filter(visible).length === 0) && (
                            <p className="py-8 text-center text-sm text-muted-foreground">
                                {onlyEmpty && !q ? 'Semua bahan sudah terisi.' : 'Tidak ada bahan yang cocok.'}
                            </p>
                        )}
                    </div>

                    {/* Bar simpan menempel di bawah */}
                    <div className="sticky bottom-0 z-10 border-t border-border bg-card">
                        <div className="mx-auto flex w-full max-w-6xl items-center justify-between gap-4 px-6 py-3">
                            <span className="text-sm text-muted-foreground">
                                {allFilled ? 'Semua bahan sudah dihitung.' : `${ingredients.length - filledCount} bahan belum diisi.`}
                            </span>
                            <Button size="lg" disabled={!allFilled || !hasOpenShift || pendingOfflineCount > 0 || processing} onClick={() => setConfirmSaveOpen(true)}>
                                Simpan Closing Stock
                            </Button>
                        </div>
                    </div>
                </>
            )}
            <Dialog open={confirmSaveOpen} onOpenChange={setConfirmSaveOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Simpan Closing Stock?</DialogTitle>
                        <DialogDescription>
                            Stok riil akan disimpan untuk shift ini. Pastikan semua jumlah sudah benar sebelum melanjutkan.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" disabled={processing} onClick={() => setConfirmSaveOpen(false)}>
                            Periksa Kembali
                        </Button>
                        <Button disabled={processing} onClick={save}>
                            Ya, Simpan Closing Stock
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
            <ChangelogFab lifted />
        </div>
    );
}
