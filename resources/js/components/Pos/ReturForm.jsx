import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { PlusIcon, Trash2Icon } from 'lucide-react';
import { makeIdempotencyKey } from '@/lib/idempotency';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const selectClass = 'h-12 w-full rounded-lg border border-input bg-transparent px-3 text-base';
const numberFmt = (n) => Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 });

const STATUS_BADGE = {
    diajukan: ['Menunggu Admin', 'bg-muted text-muted-foreground'],
    disetujui_spv: ['Disetujui, diproses pusat', 'bg-amber-100 text-amber-800'],
    diambil_pengiriman: ['Sudah diambil, menunggu pemeriksaan', 'bg-amber-100 text-amber-800'],
    selesai: ['Selesai', 'bg-emerald-100 text-emerald-800'],
    ditolak: ['Ditolak', 'bg-red-100 text-red-800'],
};

function statusInfo(r) {
    const [label, cls] = STATUS_BADGE[r.status] ?? [r.status, 'bg-muted text-muted-foreground'];
    let detail = null;

    if (r.disposition === 'ganti_baru') detail = `Diganti baru${r.replacementPo ? ` (PO ${r.replacementPo})` : ''}`;
    else if (r.disposition === 'kredit') detail = 'Dikreditkan (dicatat susut)';
    else if (r.disposition === 'diterima_kembali') detail = 'Barang diterima kembali di gudang';
    else if (r.disposition === 'tolak_klaim') detail = `Klaim ditolak PT Produksi${r.dispositionNote ? `: ${r.dispositionNote}` : ''}`;

    return { label, cls, detail };
}

export default function ReturForm({ ingredients, invoices, returnRules, returns, errors }) {
    const emptyLine = { ingredientId: '', qty: '', reason: '' };
    const [type, setType] = useState('kelebihan_stok');
    const [invoiceId, setInvoiceId] = useState('');
    const [note, setNote] = useState('');
    const [lines, setLines] = useState([emptyLine]);
    const [photos, setPhotos] = useState([]);
    const [fileKey, setFileKey] = useState(0);
    const [processing, setProcessing] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [type, invoiceId, note, lines]);

    const rusak = type === 'barang_rusak';
    const invoice = invoices.find((i) => i.id === Number(invoiceId));

    // Barang rusak + invoice dipilih: hanya bahan di invoice itu. Selain itu: bahan yang stoknya ada di outlet.
    const options = (rusak && invoice
        ? invoice.items.map((it) => ({ id: it.ingredientId, name: it.ingredientName, unit: it.unit, max: it.qtyReal }))
        : ingredients.filter((i) => i.currentStock > 0).map((i) => ({ id: i.id, name: i.name, unit: i.unit, max: i.currentStock }))
    ).sort((a, b) => a.name.localeCompare(b.name));

    const setLine = (idx, patch) => setLines((prev) => prev.map((l, i) => (i === idx ? { ...l, ...patch } : l)));
    const valid =
        lines.some((l) => l.ingredientId && Number(l.qty) > 0) &&
        lines.every((l) => !l.ingredientId || !rusak || l.reason) &&
        (!rusak || photos.length > 0);

    function reset() {
        idempotencyKeyRef.current = makeIdempotencyKey();
        setLines([emptyLine]);
        setNote('');
        setInvoiceId('');
        setPhotos([]);
        setFileKey((k) => k + 1);
    }

    function changeType(value) {
        setType(value);
        setInvoiceId('');
        setLines([emptyLine]);
    }

    function submit() {
        const items = lines
            .filter((l) => l.ingredientId && Number(l.qty) > 0)
            .map((l) => ({ ingredient_id: l.ingredientId, qty: Number(l.qty), reason: rusak ? l.reason : null }));

        setProcessing(true);
        router.post(
            route('pos.dashboard.return-requests.store'),
            { idempotency_key: idempotencyKeyRef.current, type, delivery_invoice_id: invoiceId || null, note: note || null, items, photos },
            { forceFormData: true, onSuccess: reset, onFinish: () => setProcessing(false) }
        );
    }

    const fieldErrors = Object.entries(errors ?? {}).filter(([k]) => k === 'retur' || k.startsWith('items') || k.startsWith('photos'));

    return (
        <div className="flex flex-col gap-4 lg:grid lg:grid-cols-[minmax(0,40rem)_minmax(0,1fr)] lg:items-start">
            <Card>
                <CardContent className="flex flex-col gap-3 pt-4">
                    <div className="text-base font-semibold">Ajukan Retur</div>
                    <div className="flex flex-col gap-1">
                        <Label htmlFor="returType">Jenis Retur</Label>
                        <select id="returType" className={selectClass} value={type} onChange={(e) => changeType(e.target.value)}>
                            <option value="kelebihan_stok">Kelebihan Stok (diambil pusat)</option>
                            <option value="barang_rusak">Barang Rusak / Tidak Sesuai (diganti atau dikreditkan)</option>
                        </select>
                    </div>

                    {invoices.length > 0 && (
                        <div className="flex flex-col gap-1">
                            <Label htmlFor="returInvoice">Terkait Invoice (opsional)</Label>
                            <select
                                id="returInvoice"
                                className={selectClass}
                                value={invoiceId}
                                onChange={(e) => {
                                    setInvoiceId(e.target.value);
                                    setLines([emptyLine]);
                                }}
                            >
                                <option value="">— tidak terkait invoice tertentu —</option>
                                {invoices.map((inv) => (
                                    <option key={inv.id} value={inv.id}>
                                        {inv.invoiceNo} &middot; {inv.tanggal}
                                    </option>
                                ))}
                            </select>
                            {rusak && invoice && (
                                <p className="text-[13px] text-muted-foreground">Pilihan bahan dibatasi pada isi invoice ini.</p>
                            )}
                        </div>
                    )}

                    <div className="flex flex-col gap-2">
                        <Label>Bahan yang diretur</Label>
                        {lines.map((line, idx) => {
                            const opt = options.find((o) => o.id === Number(line.ingredientId));

                            return (
                                <div key={idx} className="flex flex-col gap-2 rounded-lg border border-border p-2 sm:flex-row sm:items-center">
                                    <select
                                        aria-label="Bahan"
                                        className={selectClass}
                                        value={line.ingredientId}
                                        onChange={(e) => setLine(idx, { ingredientId: e.target.value })}
                                    >
                                        <option value="">Pilih bahan…</option>
                                        {options.map((o) => (
                                            <option key={o.id} value={o.id}>
                                                {o.name} ({rusak && invoice ? 'diterima' : 'stok'} {numberFmt(o.max)} {o.unit})
                                            </option>
                                        ))}
                                    </select>
                                    <Input
                                        aria-label="Jumlah"
                                        className="sm:w-28"
                                        inputMode="decimal"
                                        placeholder={opt ? `Jumlah (${opt.unit})` : 'Jumlah'}
                                        value={line.qty}
                                        onChange={(e) => setLine(idx, { qty: e.target.value.replace(/[^0-9.]/g, '') })}
                                    />
                                    {rusak && (
                                        <select
                                            aria-label="Alasan"
                                            className={selectClass}
                                            value={line.reason}
                                            onChange={(e) => setLine(idx, { reason: e.target.value })}
                                        >
                                            <option value="">Alasan…</option>
                                            {Object.entries(returnRules.reasons).map(([k, v]) => (
                                                <option key={k} value={k}>
                                                    {v}
                                                </option>
                                            ))}
                                        </select>
                                    )}
                                    {lines.length > 1 && (
                                        <Button type="button" variant="ghost" size="icon" aria-label="Hapus baris" onClick={() => setLines((p) => p.filter((_, i) => i !== idx))}>
                                            <Trash2Icon className="size-4" />
                                        </Button>
                                    )}
                                </div>
                            );
                        })}
                        <Button type="button" variant="outline" size="sm" className="self-start" onClick={() => setLines((p) => [...p, emptyLine])}>
                            <PlusIcon className="size-4" /> Tambah bahan
                        </Button>
                    </div>

                    <div className="flex flex-col gap-1">
                        <Label htmlFor="returPhotos">
                            Foto bukti {rusak ? '(wajib, maksimal ' : '(opsional, maksimal '}
                            {returnRules.maxPhotos} lembar)
                        </Label>
                        <Input
                            key={fileKey}
                            id="returPhotos"
                            type="file"
                            accept="image/*"
                            multiple
                            onChange={(e) => setPhotos(Array.from(e.target.files ?? []).slice(0, returnRules.maxPhotos))}
                        />
                        {photos.length > 0 && <p className="text-[13px] text-muted-foreground">{photos.length} foto dipilih</p>}
                    </div>

                    <div className="flex flex-col gap-1">
                        <Label htmlFor="returNote">Keterangan (opsional)</Label>
                        <Input id="returNote" placeholder="mis. kardus basah saat diterima" value={note} onChange={(e) => setNote(e.target.value)} />
                    </div>

                    {fieldErrors.map(([k, v]) => (
                        <p key={k} className="text-sm text-destructive">{v}</p>
                    ))}
                    {errors?.returApprove && <p className="text-sm text-destructive">{errors.returApprove}</p>}

                    <Button disabled={processing || !valid} onClick={submit}>
                        Ajukan ke SPV
                    </Button>
                </CardContent>
            </Card>

            <div>
                <div className="mb-2 text-base font-semibold">Riwayat Retur</div>
                {returns.length === 0 && <p className="text-sm text-muted-foreground">Belum ada pengajuan retur.</p>}
                {returns.map((r) => {
                    const s = statusInfo(r);

                    return (
                        <div key={r.id} className="mb-2 flex flex-col gap-1 rounded-lg border border-border bg-card p-3">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="text-sm font-medium">
                                    {r.type === 'barang_rusak' ? 'Barang rusak' : 'Kelebihan stok'} &middot; {r.createdAt}
                                </div>
                                <span className={`rounded-md px-2 py-0.5 text-[13px] font-semibold ${s.cls}`}>{s.label}</span>
                            </div>
                            <div className="text-[13px] text-muted-foreground">{r.summary}</div>
                            {s.detail && <div className="text-[13px]">{s.detail}</div>}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
