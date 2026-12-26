import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { makeIdempotencyKey } from '@/lib/idempotency';

const selectClass = 'h-12 w-full rounded-lg border border-input bg-transparent px-3 text-base';
const num = (n) => Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 });
const dateFmt = (iso) => new Date(iso).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });

const STATUS = {
    lewat: ['Sudah kedaluwarsa', 'bg-red-100 text-red-800'],
    segera: ['Segera kedaluwarsa', 'bg-amber-100 text-amber-800'],
    aman: ['Aman', 'bg-emerald-100 text-emerald-800'],
};

function LotCard({ lot, reasons, errors }) {
    const [open, setOpen] = useState(false);
    const [qty, setQty] = useState(String(lot.qty));
    const [reason, setReason] = useState(lot.status === 'lewat' ? 'kedaluwarsa' : 'rusak');
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);
    const [label, cls] = STATUS[lot.status];
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [qty, reason, note]);

    function submit() {
        setProcessing(true);
        router.post(
            route('pos.dashboard.outlet-lots.discard', lot.id),
            { idempotency_key: idempotencyKeyRef.current, qty: Number(qty), reason, note: note || null },
            {
                preserveScroll: true,
                onFinish: () => setProcessing(false),
                onSuccess: () => {
                    idempotencyKeyRef.current = makeIdempotencyKey();
                    setOpen(false);
                },
            }
        );
    }

    return (
        <div className="flex flex-col gap-2 rounded-lg border border-border bg-card p-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <div className="text-sm font-semibold">{lot.name}</div>
                    <div className="text-[13px] text-muted-foreground">
                        Lot {lot.lotNo} &middot; sisa {num(lot.qty)} {lot.unit}
                    </div>
                </div>
                <div className="text-right">
                    <span className={`rounded-md px-2 py-0.5 text-[13px] font-semibold ${cls}`}>{label}</span>
                    <div className="mt-1 text-[13px] text-muted-foreground">
                        {dateFmt(lot.expiry)} &middot; {lot.days < 0 ? `lewat ${Math.abs(lot.days)} hari` : `${lot.days} hari lagi`}
                    </div>
                </div>
            </div>

            {!open && (
                <Button size="sm" variant="outline" className="self-start" onClick={() => setOpen(true)}>
                    Buang
                </Button>
            )}

            {open && (
                <div className="flex flex-col gap-2 rounded-md border border-border bg-muted/40 p-2">
                    <div className="grid grid-cols-2 gap-2">
                        <div className="flex flex-col gap-1">
                            <Label>Jumlah dibuang ({lot.unit})</Label>
                            <Input inputMode="decimal" value={qty} onChange={(e) => setQty(e.target.value.replace(/[^0-9.]/g, ''))} />
                        </div>
                        <div className="flex flex-col gap-1">
                            <Label>Alasan</Label>
                            <select className={selectClass} value={reason} onChange={(e) => setReason(e.target.value)}>
                                {Object.entries(reasons).map(([k, v]) => (
                                    <option key={k} value={k}>
                                        {v}
                                    </option>
                                ))}
                            </select>
                        </div>
                    </div>
                    {reason === 'lainnya' && <Input placeholder="Keterangan (wajib)" value={note} onChange={(e) => setNote(e.target.value)} />}
                    {errors?.lot && <p className="text-sm text-destructive">{errors.lot}</p>}
                    <div className="flex gap-2">
                        <Button size="sm" disabled={processing || !Number(qty)} onClick={submit}>
                            Buang &amp; catat susut
                        </Button>
                        <Button size="sm" variant="ghost" onClick={() => setOpen(false)}>
                            Batal
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}

export default function ExpiryTab({ lots, reasons, errors }) {
    const overdue = lots.filter((l) => l.status === 'lewat').length;

    return (
        <div className="flex flex-col gap-3">
            <p className="max-w-4xl text-sm text-muted-foreground">
                Lot bahan di outlet yang punya tanggal kedaluwarsa, urut yang paling dulu. Lot yang sudah lewat tidak dipakai
                penjualan selama masih ada stok layak &mdash; buang di sini agar tercatat sebagai susut.
            </p>
            {overdue > 0 && (
                <p className="rounded-md bg-red-50 px-3 py-2 text-sm font-medium text-red-800">
                    {overdue} lot sudah kedaluwarsa dan perlu dibuang.
                </p>
            )}
            {lots.length === 0 && <p className="text-sm text-muted-foreground">Tidak ada lot berkedaluwarsa di outlet ini.</p>}
            <div className="grid items-start gap-3 lg:grid-cols-2 xl:grid-cols-3">
                {lots.map((lot) => (
                    <LotCard key={lot.id} lot={lot} reasons={reasons} errors={errors} />
                ))}
            </div>
        </div>
    );
}
