import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const num = (n) => Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 });
const rp = (n) => 'Rp' + Math.round(n).toLocaleString('id-ID');

function PurchaseOrderCard({ po }) {
    const { props } = usePage();
    const [qtys, setQtys] = useState(() =>
        Object.fromEntries(po.items.map((it) => [it.id, String(it.qtyDiminta)]))
    );
    const [note, setNote] = useState('');
    const [rejecting, setRejecting] = useState(false);
    const [processing, setProcessing] = useState(false);

    const changed = po.items.some((it) => Math.abs((Number(qtys[it.id]) || 0) - it.qtyDiminta) > 1e-9);
    const allZero = po.items.every((it) => !(Number(qtys[it.id]) > 0));

    function approve() {
        setProcessing(true);
        router.post(
            route('pos.purchase-orders.approve', po.id),
            { items: po.items.map((it) => ({ id: it.id, qty_disetujui: Number(qtys[it.id]) || 0 })), note },
            { preserveScroll: true, onFinish: () => setProcessing(false) }
        );
    }

    function reject() {
        setProcessing(true);
        router.post(route('pos.purchase-orders.reject', po.id), { note }, { preserveScroll: true, onFinish: () => setProcessing(false) });
    }

    return (
        <div className="mb-2 flex flex-col gap-2 rounded-lg border border-border bg-card p-3">
            <div className="flex items-center justify-between text-sm">
                <div className="font-semibold">{po.poNo}</div>
                <span className="text-[13px] text-muted-foreground">
                    {po.source === 'auto' ? 'Otomatis (stok menipis)' : 'Manual'} &middot; nilai {rp(po.total)}
                </span>
            </div>
            <div className="flex flex-col gap-1.5">
                {po.items.map((it) => (
                    <div key={it.id} className="flex items-center justify-between gap-2 text-sm">
                        <Label htmlFor={`po-item-${it.id}`} className="flex-1 font-normal">
                            {it.ingredientName}
                            <span className="block text-[13px] text-muted-foreground">
                                diminta {num(it.qtyDiminta)} {it.unit} &middot; stok {num(it.stock)}
                                {it.min !== null && ` (min ${num(it.min)}`}
                                {it.min !== null && it.par !== null && `, par ${num(it.par)}`}
                                {it.min !== null && ')'} &middot; {rp(it.value)}
                            </span>
                        </Label>
                        <Input
                            id={`po-item-${it.id}`}
                            type="number"
                            step="0.01"
                            min="0"
                            className="w-28"
                            value={qtys[it.id]}
                            onChange={(e) => setQtys((prev) => ({ ...prev, [it.id]: e.target.value }))}
                        />
                    </div>
                ))}
            </div>
            {(changed || rejecting) && (
                <div className="flex flex-col gap-1">
                    <Label htmlFor={`po-note-${po.id}`}>{rejecting ? 'Alasan penolakan (wajib)' : 'Alasan jumlah diubah (wajib)'}</Label>
                    <Input id={`po-note-${po.id}`} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
                </div>
            )}
            {allZero && !rejecting && (
                <p className="text-[13px] text-destructive">Semua jumlah 0 — gunakan Tolak bila order ini tidak disetujui.</p>
            )}
            {props.errors?.poApprove && <p className="text-[13px] text-destructive">{props.errors.poApprove}</p>}
            {props.errors?.note && <p className="text-[13px] text-destructive">{props.errors.note}</p>}
            <div className="flex gap-2">
                {!rejecting && (
                    <Button size="sm" disabled={processing || allZero || (changed && !note.trim())} onClick={approve}>
                        Setujui
                    </Button>
                )}
                {!rejecting ? (
                    <Button size="sm" variant="outline" disabled={processing} onClick={() => { setRejecting(true); setNote(''); }}>
                        Tolak
                    </Button>
                ) : (
                    <>
                        <Button size="sm" variant="destructive" disabled={processing || !note.trim()} onClick={reject}>
                            Tolak Order
                        </Button>
                        <Button size="sm" variant="outline" disabled={processing} onClick={() => { setRejecting(false); setNote(''); }}>
                            Batal
                        </Button>
                    </>
                )}
            </div>
        </div>
    );
}

export default function PurchaseOrderApprovalList({ pendingPurchaseOrders, className = '' }) {
    return (
        <div className={className}>
            <div className="mb-2 text-sm font-semibold">Purchase Order Menunggu Approval</div>
            {pendingPurchaseOrders.length === 0 && (
                <p className="text-sm text-muted-foreground">Tidak ada PO menunggu.</p>
            )}
            {pendingPurchaseOrders.map((po) => (
                <PurchaseOrderCard key={po.id} po={po} />
            ))}
        </div>
    );
}
