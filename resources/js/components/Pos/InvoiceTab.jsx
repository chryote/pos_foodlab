import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import { ScanLineIcon, SearchIcon } from 'lucide-react';
import QrScanDialog from '@/components/Pos/QrScanDialog';
import { GroupHeading, groupItems } from '@/lib/groups';
import { makeIdempotencyKey } from '@/lib/idempotency';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

const selectClass = 'rounded-lg border border-border bg-card p-2 text-sm';

function fmtQty(n) {
    return Number(n).toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

function fmtDate(iso) {
    return new Date(iso).toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' });
}

/** Satu baris per bahan: jumlah diterima; bila beda dari jumlah dikirim muncul alasan selisih. */
function ReceivingFields({ items, qty, setQty, reasons, setReasons, rules, hasReference, groupOf = null, query = '' }) {
    const q = query.trim().toLowerCase();
    const shown = q ? items.filter((it) => it.name.toLowerCase().includes(q)) : items;
    const groups = groupOf ? groupItems(shown, (it) => groupOf(it.ingredientId)) : [{ label: null, order: 0, items: shown }];
    const isFilled = (it) => hasReference || Number(qty[it.ingredientId] || 0) > 0;

    return groups.map((g) => (
        <div key={g.label ?? 'semua'} className="flex flex-col gap-2">
            {g.label && groupOf && groups.length > 1 && (
                <GroupHeading label={g.label} filled={g.items.filter(isFilled).length} total={g.items.length} />
            )}
            {renderReceivingRows(g.items, qty, setQty, reasons, setReasons, rules, hasReference)}
        </div>
    ));
}

function renderReceivingRows(items, qty, setQty, reasons, setReasons, rules, hasReference) {
    return items.map((it) => {
        const q = qty[it.ingredientId] ?? '';
        const diff = hasReference ? Number(q || 0) - it.expected : 0;
        const hasVariance = hasReference && Math.abs(diff) > rules.tolerance + 1e-9;

        return (
            <div key={it.ingredientId} className="flex flex-col gap-2 rounded-lg border border-border p-2">
                <div className="flex items-center justify-between gap-3">
                    <Label className="flex-1">
                        {it.name} ({it.unit})
                        {hasReference && (
                            <span className="ml-1 text-[13px] font-normal text-muted-foreground">&middot; dikirim {fmtQty(it.expected)}</span>
                        )}
                        {it.expiry && (
                            <span className="ml-1 text-[13px] font-normal text-muted-foreground">&middot; kedaluwarsa {fmtDate(it.expiry)}</span>
                        )}
                    </Label>
                    <Input
                        className="w-28"
                        inputMode="numeric"
                        aria-label={`Jumlah diterima ${it.name}`}
                        value={q}
                        onChange={(e) => setQty((prev) => ({ ...prev, [it.ingredientId]: e.target.value.replace(/\D/g, '') }))}
                    />
                </div>
                {hasVariance && (
                    <div className="flex flex-wrap items-center gap-2">
                        <span className={`text-[13px] font-semibold ${diff < 0 ? 'text-destructive' : 'text-amber-700'}`}>
                            {diff < 0 ? 'Kurang' : 'Lebih'} {fmtQty(Math.abs(diff))} {it.unit}
                        </span>
                        <select
                            className={`${selectClass} min-w-48 flex-1`}
                            aria-label={`Alasan selisih ${it.name}`}
                            value={reasons[it.ingredientId] ?? ''}
                            onChange={(e) => setReasons((prev) => ({ ...prev, [it.ingredientId]: e.target.value }))}
                        >
                            <option value="">— pilih alasan selisih —</option>
                            {rules.reasons.map((r) => (
                                <option key={r.key} value={r.key}>
                                    {r.label}
                                </option>
                            ))}
                        </select>
                    </div>
                )}
            </div>
        );
    });
}

/** Bukti & catatan: tampil hanya bila ada selisih. */
function EvidenceFields({ rules, photos, setPhotos, fileKey, note, setNote, reasonsUsed }) {
    return (
        <div className="flex flex-col gap-2 rounded-lg border border-amber-500/40 bg-amber-500/5 p-3">
            <div className="text-sm font-semibold">Ada selisih jumlah — lampirkan bukti</div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="recvPhotos">Foto bukti (wajib minimal 1, maksimal {rules.maxPhotos} lembar)</Label>
                <Input
                    key={fileKey}
                    id="recvPhotos"
                    type="file"
                    accept="image/*"
                    multiple
                    onChange={(e) => setPhotos(Array.from(e.target.files ?? []).slice(0, rules.maxPhotos))}
                />
                {photos.length > 0 && <p className="text-[13px] text-muted-foreground">{photos.length} foto dipilih</p>}
            </div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="recvNote">Catatan{reasonsUsed.includes('lainnya') ? ' (wajib untuk alasan "Lainnya")' : ' (opsional)'}</Label>
                <Input id="recvNote" value={note} onChange={(e) => setNote(e.target.value)} />
            </div>
        </div>
    );
}

function statusBadge(inv) {
    if (inv.status === 'disetujui') {
        const excess = inv.hasReference && inv.items.some((it) => it.qtyReal > it.qtyKirim);

        return inv.validation === 'otomatis'
            ? { label: excess ? 'Sah otomatis · ada kelebihan' : 'Sah otomatis', cls: 'bg-success/15 text-success' }
            : { label: 'Divalidasi Pusat', cls: 'bg-success/15 text-success' };
    }
    if (inv.status === 'cek_ulang') return { label: 'Perlu dicek ulang', cls: 'bg-destructive/15 text-destructive' };
    return { label: 'Menunggu validasi Pusat', cls: 'bg-amber-500/15 text-amber-700' };
}

function problems(errors) {
    return Object.entries(errors ?? {}).filter(([k]) => k === 'invoice' || k.startsWith('items') || k.startsWith('photos'));
}

/** Koreksi invoice yang diminta cek ulang oleh Pusat. */
function InvoiceCorrection({ invoice, rules, errors, onDone }) {
    const items = invoice.items.map((it) => ({ ingredientId: it.ingredientId, name: it.ingredientName, unit: it.unit, expected: it.qtyKirim, expiry: null }));
    const [qty, setQty] = useState(Object.fromEntries(invoice.items.map((it) => [it.ingredientId, String(it.qtyReal)])));
    const [reasons, setReasons] = useState(Object.fromEntries(invoice.items.map((it) => [it.ingredientId, it.varianceReason ?? ''])));
    const [photos, setPhotos] = useState([]);
    const [fileKey, setFileKey] = useState(0);
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);

    const varied = invoice.hasReference ? items.filter((it) => Math.abs(Number(qty[it.ingredientId] || 0) - it.expected) > rules.tolerance + 1e-9) : [];
    const reasonsUsed = varied.map((it) => reasons[it.ingredientId]);
    const incomplete = varied.some((it) => !reasons[it.ingredientId]) || (varied.length > 0 && invoice.photoCount + photos.length === 0);

    function submit() {
        setProcessing(true);
        router.post(
            route('pos.dashboard.delivery-invoices.correct', invoice.id),
            {
                note: note || null,
                items: items.map((it) => ({ ingredient_id: it.ingredientId, qty_real: Number(qty[it.ingredientId] || 0), variance_reason: reasons[it.ingredientId] || null })),
                photos,
            },
            {
                forceFormData: true,
                onSuccess: () => {
                    setPhotos([]);
                    setFileKey((k) => k + 1);
                    onDone();
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    return (
        <div className="mt-3 flex w-full flex-col gap-2 border-t border-border pt-3">
            <div className="rounded-lg bg-destructive/10 p-2 text-sm">
                <span className="font-semibold">Permintaan Pusat:</span> {invoice.recheckNote}
            </div>
            <ReceivingFields items={items} qty={qty} setQty={setQty} reasons={reasons} setReasons={setReasons} rules={rules} hasReference={invoice.hasReference} />
            {varied.length > 0 && (
                <EvidenceFields rules={rules} photos={photos} setPhotos={setPhotos} fileKey={fileKey} note={note} setNote={setNote} reasonsUsed={reasonsUsed} />
            )}
            {problems(errors).map(([k, v]) => (
                <p key={k} className="text-sm text-destructive">{v}</p>
            ))}
            <Button disabled={processing || incomplete} onClick={submit}>
                Kirim Koreksi
            </Button>
        </div>
    );
}

export default function InvoiceTab({ invoices, ingredients, incomingShipments, recentPurchaseOrders = [], receivingRules, errors }) {
    const rules = receivingRules;
    const [invoiceNo, setInvoiceNo] = useState('');
    const [query, setQuery] = useState('');
    const [qty, setQty] = useState({});
    const [reasons, setReasons] = useState({});
    const [shipmentId, setShipmentId] = useState('');
    const [photos, setPhotos] = useState([]);
    const [fileKey, setFileKey] = useState(0);
    const [note, setNote] = useState('');
    const [processing, setProcessing] = useState(false);
    const [correcting, setCorrecting] = useState(null);
    const [scanOpen, setScanOpen] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [invoiceNo, shipmentId, qty, reasons, note]);

    const selectedShipment = incomingShipments.find((s) => s.id === Number(shipmentId));
    const hasReference = !!selectedShipment;

    function fillFromShipment(id) {
        setShipmentId(id);
        setReasons({});
        const shipment = incomingShipments.find((s) => s.id === Number(id));

        if (!shipment) {
            setQty({});
            return;
        }

        setInvoiceNo(shipment.poNo ?? '');
        setQty(Object.fromEntries(shipment.items.map((it) => [it.ingredientId, String(it.qty)])));
    }

    /**
     * Hasil pindai QR Surat Jalan: "CBMS|KIRIM|<id pengiriman>|<batch>|<no PO>". Pengiriman yang cocok langsung dipilih;
     * QR lain (mis. invoice pihak lain) tidak diterima diam-diam: nomornya hanya diisikan, kasir tetap memeriksa.
     */
    function handleScan(text) {
        setScanOpen(false);
        const parts = String(text).split('|');

        if (parts[0] === 'CBMS' && parts[1] === 'KIRIM') {
            const shipment = incomingShipments.find((s) => s.id === Number(parts[2]));
            if (!shipment) {
                toast.error('Surat jalan ini tidak ada di daftar pengiriman masuk outlet ini. Periksa apakah ditujukan ke outlet lain.');

                return;
            }
            fillFromShipment(String(shipment.id));
            toast.success(`Surat jalan dipindai: ${shipment.poNo ?? 'pengiriman #' + shipment.id}`);

            return;
        }

        if (parts[0] === 'CBMS') {
            toast.error('QR ini bukan Surat Jalan pengiriman (mungkin label lot atau paket).');

            return;
        }

        setInvoiceNo(String(text).slice(0, 60));
        toast.message('QR dibaca dan diisikan sebagai nomor invoice. Pilih pengiriman masuk bila ada, lalu periksa jumlahnya.');
    }

    // Pengiriman dipilih: hanya bahan di kiriman itu (dengan jumlah dikirim sebagai acuan).
    // Input manual (tanpa pengiriman): semua bahan, tanpa acuan.
    const items = hasReference
        ? selectedShipment.items.map((it) => ({ ingredientId: it.ingredientId, name: it.ingredientName, unit: it.unit, expected: it.qty, expiry: it.expiry }))
        : ingredients.map((i) => ({ ingredientId: i.id, name: i.name, unit: i.unit, expected: 0, expiry: null }));

    const varied = hasReference ? items.filter((it) => Math.abs(Number(qty[it.ingredientId] || 0) - it.expected) > rules.tolerance + 1e-9) : [];
    const reasonsUsed = varied.map((it) => reasons[it.ingredientId]);
    const incomplete =
        varied.some((it) => !reasons[it.ingredientId]) ||
        (varied.length > 0 && photos.length === 0) ||
        (reasonsUsed.includes('lainnya') && !note.trim());
    const groupMap = Object.fromEntries(ingredients.map((i) => [i.id, i.group]));
    const groupOf = (id) => groupMap[id] ?? { label: 'Lainnya', order: 99 };
    const filledManual = items.filter((it) => Number(qty[it.ingredientId] || 0) > 0).length;
    const manualEmpty = !hasReference && items.every((it) => !Number(qty[it.ingredientId] || 0));

    function reset() {
        idempotencyKeyRef.current = makeIdempotencyKey();
        setInvoiceNo('');
        setQty({});
        setReasons({});
        setShipmentId('');
        setPhotos([]);
        setFileKey((k) => k + 1);
        setNote('');
    }

    function submit() {
        const rows = hasReference ? items : items.filter((it) => Number(qty[it.ingredientId] || 0) > 0);

        if (!invoiceNo || rows.length === 0) return;

        setProcessing(true);
        router.post(
            route('pos.dashboard.delivery-invoices.store'),
            {
                idempotency_key: idempotencyKeyRef.current,
                invoice_no: invoiceNo,
                shipment_id: shipmentId || null,
                note: note || null,
                items: rows.map((it) => ({ ingredient_id: it.ingredientId, qty_real: Number(qty[it.ingredientId] || 0), variance_reason: reasons[it.ingredientId] || null })),
                photos,
            },
            { forceFormData: true, onSuccess: reset, onFinish: () => setProcessing(false) }
        );
    }

    const buttonLabel = !hasReference
        ? 'Kirim untuk Validasi Pusat'
        : varied.length > 0
          ? 'Konfirmasi Penerimaan dengan Selisih'
          : 'Konfirmasi Penerimaan';

    return (
        <div className="flex flex-col gap-4 lg:grid lg:grid-cols-[minmax(0,40rem)_minmax(0,1fr)] lg:items-start">
            <QrScanDialog open={scanOpen} onClose={() => setScanOpen(false)} onResult={handleScan} title="Pindai Surat Jalan" />
            <Card>
                <CardContent className="flex flex-col gap-3 pt-4">
                    <div className="text-base font-semibold">Konfirmasi Penerimaan Barang</div>
                    {recentPurchaseOrders.length > 0 && (
                        <div className="rounded-lg border border-border bg-muted/30 p-2 text-[13px]">
                            <div className="mb-1 font-semibold">Order bahan terakhir (keputusan Admin)</div>
                            {recentPurchaseOrders.map((po) => (
                                <div key={po.id} className="flex flex-col py-0.5">
                                    <span>
                                        {po.poNo} &middot; <span className={po.status === 'ditolak_spv' ? 'font-semibold text-destructive' : 'font-medium'}>{po.statusLabel}</span>
                                    </span>
                                    {po.note && <span className="text-muted-foreground">Catatan Admin: {po.note}</span>}
                                </div>
                            ))}
                        </div>
                    )}
                    {incomingShipments.length > 0 && (
                        <div className="flex flex-col gap-1">
                            <Label htmlFor="incomingShipment">Pengiriman Masuk (sudah tiba)</Label>
                            <select id="incomingShipment" className={selectClass} value={shipmentId} onChange={(e) => fillFromShipment(e.target.value)}>
                                <option value="">— pilih pengiriman —</option>
                                {incomingShipments.map((s) => (
                                    <option key={s.id} value={s.id}>
                                        {s.poNo} ({s.items.length} bahan{s.boxes ? `, ${s.boxes} kardus` : ''}){s.inTransit ? ' — masih di jalan' : ''}
                                    </option>
                                ))}
                            </select>
                        </div>
                    )}
                    <div className="flex flex-col gap-1">
                        <Label htmlFor="invoiceNo">No. Invoice / Surat Jalan</Label>
                        <div className="flex gap-2">
                            <Input id="invoiceNo" value={invoiceNo} onChange={(e) => setInvoiceNo(e.target.value)} />
                            <Button type="button" onClick={() => setScanOpen(true)}>
                                <ScanLineIcon className="size-4" />
                                Scan Invoice
                            </Button>
                        </div>
                    </div>
                    {hasReference ? (
                        <p className="text-[13px] text-muted-foreground">
                            Hitung barang yang benar-benar diterima. Jumlah sesuai kiriman atau LEBIH → langsung sah dan stok bertambah (kelebihan dicatat). KURANG → isi alasan dan foto; stok bertambah sesuai yang ada, lalu Pusat meninjau dan menetapkan penanggung.
                        </p>
                    ) : (
                        <p className="text-[13px] text-muted-foreground">
                            Input manual (tanpa pengiriman): isi hanya bahan yang diterima. Karena tidak ada acuan jumlah kirim, penerimaan menunggu validasi Pusat. Pilih pengiriman masuk di atas bila ada.
                        </p>
                    )}
                    {!hasReference && (
                        <div className="sticky top-0 z-10 -mx-1 flex items-center gap-3 bg-card/95 px-1 py-2 backdrop-blur">
                            <div className="relative flex-1">
                                <SearchIcon className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                                <Input className="pl-9" placeholder="Cari bahan…" aria-label="Cari bahan" value={query} onChange={(e) => setQuery(e.target.value)} />
                            </div>
                            <span className="whitespace-nowrap text-sm font-semibold">{filledManual} bahan terisi</span>
                        </div>
                    )}
                    <ReceivingFields items={items} qty={qty} setQty={setQty} reasons={reasons} setReasons={setReasons} rules={rules} hasReference={hasReference} groupOf={groupOf} query={hasReference ? '' : query} />
                    {varied.length > 0 && (
                        <EvidenceFields rules={rules} photos={photos} setPhotos={setPhotos} fileKey={fileKey} note={note} setNote={setNote} reasonsUsed={reasonsUsed} />
                    )}
                    {problems(errors).map(([k, v]) => (
                        <p key={k} className="text-sm text-destructive">{v}</p>
                    ))}
                    <Button disabled={processing || !invoiceNo || incomplete || manualEmpty} onClick={submit}>
                        {buttonLabel}
                    </Button>
                </CardContent>
            </Card>
            <div>
                <div className="mb-2 text-base font-semibold">Riwayat Penerimaan</div>
                {invoices.length === 0 && <p className="text-sm text-muted-foreground">Belum ada penerimaan.</p>}
                {invoices.map((inv) => {
                    const badge = statusBadge(inv);

                    return (
                        <div key={inv.id} className="mb-2 flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border bg-card p-3">
                            <div>
                                <div className="text-sm font-medium">
                                    {inv.invoiceNo} &middot; {inv.tanggal}
                                </div>
                                <div className="text-[13px] text-muted-foreground">
                                    {inv.items
                                        .map((it) => {
                                            const diff = it.qtyReal - it.qtyKirim;
                                            return `${it.ingredientName}: ${fmtQty(it.qtyReal)} ${it.unit}${inv.hasReference && Math.abs(diff) > 1e-9 ? ` (dikirim ${fmtQty(it.qtyKirim)})` : ''}`;
                                        })
                                        .join(' · ')}
                                </div>
                                {inv.responsible && <div className="text-[13px] text-muted-foreground">Penanggung selisih: {inv.responsible}</div>}
                            </div>
                            <div className="flex items-center gap-2">
                                <span className={`rounded-full px-3 py-1 text-[13px] font-semibold ${badge.cls}`}>{badge.label}</span>
                                {inv.status === 'cek_ulang' && (
                                    <Button variant="outline" size="sm" onClick={() => setCorrecting(correcting === inv.id ? null : inv.id)}>
                                        {correcting === inv.id ? 'Tutup' : 'Koreksi'}
                                    </Button>
                                )}
                            </div>
                            {inv.status === 'cek_ulang' && correcting === inv.id && (
                                <InvoiceCorrection invoice={inv} rules={rules} errors={errors} onDone={() => setCorrecting(null)} />
                            )}
                        </div>
                    );
                })}
            </div>
        </div>
    );
}
