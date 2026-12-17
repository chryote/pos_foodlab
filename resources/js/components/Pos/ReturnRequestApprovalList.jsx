import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

function typeLabel(type) {
    return type === 'barang_rusak' ? 'Barang Rusak' : 'Kelebihan Stok';
}

function ReturnRequestCard({ rr }) {
    const { props } = usePage();
    const [processing, setProcessing] = useState(false);
    const [rejecting, setRejecting] = useState(false);
    const [note, setNote] = useState('');

    function approve() {
        setProcessing(true);
        router.post(route('pos.return-requests.approve', rr.id), {}, { onFinish: () => setProcessing(false) });
    }

    function reject() {
        setProcessing(true);
        router.post(route('pos.return-requests.reject', rr.id), { note }, { preserveScroll: true, onFinish: () => setProcessing(false) });
    }

    return (
        <div className="mb-2 flex flex-col gap-1 rounded-lg border border-border bg-card p-3">
            <div className="flex items-center justify-between text-sm">
                <span className="font-semibold">{typeLabel(rr.type)}</span>
                <span className="text-[13px] text-muted-foreground">diajukan {rr.requestedBy}</span>
            </div>
            {rr.deliveryInvoiceNo && (
                <div className="text-[13px] text-muted-foreground">Terkait invoice: {rr.deliveryInvoiceNo}</div>
            )}
            {(rr.items ?? []).length > 0 && (
                <ul className="text-sm">
                    {rr.items.map((it, i) => (
                        <li key={i}>
                            {it.name} &mdash; {Number(it.qty).toLocaleString('id-ID', { maximumFractionDigits: 2 })} {it.unit}
                            {it.reason && <span className="text-[13px] text-muted-foreground"> ({it.reason})</span>}
                        </li>
                    ))}
                </ul>
            )}
            {rr.note && <div className="text-sm">{rr.note}</div>}
            {(rr.photos ?? []).length > 0 && (
                <div className="flex gap-2 pt-1">
                    {rr.photos.map((url) => (
                        <a key={url} href={url} target="_blank" rel="noreferrer">
                            <img src={url} alt="Foto bukti retur" className="h-16 w-16 rounded-md border border-border object-cover" />
                        </a>
                    ))}
                </div>
            )}
            {rejecting && (
                <div className="mt-1 flex flex-col gap-1">
                    <Label htmlFor={`rr-note-${rr.id}`}>Alasan penolakan (wajib)</Label>
                    <Input id={`rr-note-${rr.id}`} value={note} maxLength={500} onChange={(e) => setNote(e.target.value)} />
                </div>
            )}
            {(props.errors?.returReject || props.errors?.returApprove || props.errors?.note) && (
                <p className="text-[13px] text-destructive">{props.errors.returReject || props.errors.returApprove || props.errors.note}</p>
            )}
            <div className="mt-1 flex gap-2">
                {!rejecting ? (
                    <>
                        <Button size="sm" disabled={processing} onClick={approve}>
                            Setujui
                        </Button>
                        <Button size="sm" variant="outline" disabled={processing} onClick={() => { setRejecting(true); setNote(''); }}>
                            Tolak
                        </Button>
                    </>
                ) : (
                    <>
                        <Button size="sm" variant="destructive" disabled={processing || !note.trim()} onClick={reject}>
                            Tolak Retur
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

export default function ReturnRequestApprovalList({ pendingReturnRequests, className = '' }) {
    return (
        <div className={className}>
            <div className="mb-2 text-sm font-semibold">Retur Menunggu Approval</div>
            {pendingReturnRequests.length === 0 && (
                <p className="text-sm text-muted-foreground">Tidak ada retur menunggu.</p>
            )}
            {pendingReturnRequests.map((rr) => (
                <ReturnRequestCard key={rr.id} rr={rr} />
            ))}
        </div>
    );
}
