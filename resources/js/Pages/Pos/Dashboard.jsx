import { useEffect, useMemo, useRef, useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, BanknoteIcon, CameraIcon, ClockIcon, ReceiptIcon, TrendingUpIcon, PaperclipIcon, PlusIcon, SearchIcon, ShoppingBasketIcon, TriangleAlertIcon, WrenchIcon, XIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { GroupHeading, groupItems } from '@/lib/groups';
import { makeIdempotencyKey } from '@/lib/idempotency';
import ChangelogFab from '@/components/Pos/ChangelogFab';

function fmt(n) {
    return 'Rp' + Math.round(n).toLocaleString('id-ID');
}

function fmtQty(n) {
    return Number(n).toLocaleString('id-ID', { maximumFractionDigits: 2 });
}

/** Ringkasan shift berjalan (pindahan dari header kasir): jam mulai, modal awal, jumlah transaksi, penjualan. */
function ShiftSummary({ info }) {
    if (!info) return null;

    const cards = [
        { label: 'Shift mulai', value: new Date(info.openedAt).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' }), icon: ClockIcon },
        { label: 'Modal awal', value: fmt(info.modalAwal), icon: BanknoteIcon },
        { label: 'Transaksi hari ini', value: `${info.jumlahTransaksi}${info.kuponCount > 0 ? ` (${info.kuponCount} kupon)` : ''}`, icon: ReceiptIcon },
        { label: 'Total penjualan', value: fmt(info.totalPenjualan), icon: TrendingUpIcon },
    ];

    return (
        <section aria-label="Ringkasan shift" className="grid grid-cols-2 gap-3 px-4 pt-4 lg:grid-cols-4">
            {cards.map((c) => (
                <div key={c.label} className="flex items-center gap-3 rounded-xl border border-border bg-card px-4 py-3">
                    <div className="flex size-10 shrink-0 items-center justify-center rounded-lg bg-sky-100 text-sky-900 dark:bg-sky-900 dark:text-sky-100">
                        <c.icon className="size-5" />
                    </div>
                    <div className="min-w-0">
                        <div className="text-sm text-muted-foreground">{c.label}</div>
                        <div className="truncate text-lg font-bold tabular-nums">{c.value}</div>
                    </div>
                </div>
            ))}
        </section>
    );
}

const selectClass = 'h-12 w-full rounded-lg border border-input bg-transparent px-3 text-base';

function RequiredMark() {
    return <span aria-hidden="true" className="text-destructive">*</span>;
}

function defaultExpiry(shelfLifeDays) {
    const d = new Date();
    d.setDate(d.getDate() + (shelfLifeDays || 0));

    return d.toISOString().slice(0, 10);
}

function FileField({ id, label, hint, file, onChange }) {
    return (
        <div className="flex flex-col gap-1">
            <Label htmlFor={id}>
                {label} <RequiredMark />
            </Label>
            <Input id={id} type="file" accept="image/*" capture="environment" onChange={(e) => onChange(e.target.files[0] ?? null)} />
            {hint && !file && <p className="text-[13px] text-muted-foreground">{hint}</p>}
        </div>
    );
}

/** Belanja bahan: satu nota, satu nominal total, beberapa bahan; stok outlet bertambah dan pengeluaran tercatat sekaligus. */
function PurchaseForm({ purchasable, expenseRules, hasOpenShift, errors }) {
    const emptyRow = () => ({ ingredient_id: '', qty: '', unit_cost: '', expiry_date: '' });
    const [rows, setRows] = useState([emptyRow()]);
    const [nominal, setNominal] = useState('');
    const [note, setNote] = useState('');
    const [notaFile, setNotaFile] = useState(null);
    const [goodsFile, setGoodsFile] = useState(null);
    const [fileKey, setFileKey] = useState(0);
    const [processing, setProcessing] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [rows, nominal, note]);

    const byId = useMemo(() => Object.fromEntries(purchasable.map((i) => [String(i.id), i])), [purchasable]);
    const used = rows.map((r) => r.ingredient_id).filter(Boolean);
    const rowValid = (r) => r.ingredient_id && Number(r.qty) > 0 && Number(r.unit_cost) > 0 && (!byId[r.ingredient_id]?.trackExpiry || r.expiry_date);
    const itemTotal = rows.reduce((sum, row) => sum + Number(row.qty || 0) * Number(row.unit_cost || 0), 0);
    const matchesNominal = Math.abs(Math.round(itemTotal * 100) - Math.round(Number(nominal || 0) * 100)) <= 1;
    const valid = rows.every(rowValid) && Number(nominal) > 0 && matchesNominal && notaFile && goodsFile;

    function setRow(idx, patch) {
        setRows((prev) => prev.map((r, i) => (i === idx ? { ...r, ...patch } : r)));
    }

    function pick(idx, id) {
        const ing = byId[id];
        setRow(idx, { ingredient_id: id, expiry_date: ing?.trackExpiry ? defaultExpiry(ing.shelfLifeDays) : '' });
    }

    function submit(e) {
        e.preventDefault();
        setProcessing(true);
        router.post(
            route('pos.dashboard.purchases.store'),
            {
                idempotency_key: idempotencyKeyRef.current,
                items: rows.map((r) => ({ ingredient_id: r.ingredient_id, qty: r.qty, unit_cost: r.unit_cost, expiry_date: byId[r.ingredient_id]?.trackExpiry ? r.expiry_date : null })),
                nominal,
                note,
                photo_nota: notaFile,
                photo_goods: goodsFile,
            },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    idempotencyKeyRef.current = makeIdempotencyKey();
                    setRows([emptyRow()]);
                    setNominal('');
                    setNote('');
                    setNotaFile(null);
                    setGoodsFile(null);
                    setFileKey((k) => k + 1);
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    const messages = Object.entries(errors ?? {}).filter(([k]) => k === 'purchase' || k === 'nominal' || k === 'items' || k.startsWith('items.') || k.startsWith('photo_'));

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <p className="text-[13px] text-muted-foreground">
                Untuk bahan yang dibeli outlet sendiri. Satu nota boleh untuk beberapa bahan; isi total nota. Stok bertambah otomatis setelah disimpan.
            </p>

            <div className="flex flex-col gap-3">
                {rows.map((r, idx) => {
                    const ing = byId[r.ingredient_id];

                    return (
                        <div key={idx} className="flex flex-col gap-2 rounded-xl border border-border bg-muted/30 p-3">
                            <div className="flex items-end gap-2">
                                <div className="flex flex-1 flex-col gap-1">
                                    <Label htmlFor={`purchase-ingredient-${idx}`}>Bahan <RequiredMark /></Label>
                                    <select id={`purchase-ingredient-${idx}`} className={selectClass} value={r.ingredient_id} onChange={(e) => pick(idx, e.target.value)}>
                                        <option value="">Pilih bahan…</option>
                                        {purchasable.map((i) => (
                                            <option key={i.id} value={i.id} disabled={used.includes(String(i.id)) && String(i.id) !== r.ingredient_id}>
                                                {i.name} ({i.unit})
                                            </option>
                                        ))}
                                    </select>
                                </div>
                                {rows.length > 1 && (
                                    <Button type="button" variant="outline" size="icon" aria-label={`Hapus baris ${idx + 1}`} onClick={() => setRows((prev) => prev.filter((_, i) => i !== idx))}>
                                        <XIcon className="size-5" />
                                    </Button>
                                )}
                            </div>
                            <div className="flex flex-wrap items-end gap-2">
                                <div className="flex flex-col gap-1">
                                    <Label htmlFor={`purchase-qty-${idx}`}>Jumlah <RequiredMark /></Label>
                                    <Input
                                        id={`purchase-qty-${idx}`}
                                        className="w-40"
                                        inputMode="decimal"
                                        placeholder={ing ? `Jumlah (${ing.unit})` : 'Jumlah'}
                                        value={r.qty}
                                        onChange={(e) => setRow(idx, { qty: e.target.value.replace(/[^0-9.]/g, '') })}
                                    />
                                </div>
                                <div className="flex flex-col gap-1">
                                    <Label htmlFor={`purchase-unit-cost-${idx}`}>Harga per unit (Rp) <RequiredMark /></Label>
                                    <Input
                                        id={`purchase-unit-cost-${idx}`}
                                        className="w-44"
                                        inputMode="decimal"
                                        placeholder="Harga sesuai nota"
                                        value={r.unit_cost}
                                        onChange={(e) => setRow(idx, { unit_cost: e.target.value.replace(/[^0-9.]/g, '') })}
                                    />
                                </div>
                                {ing?.trackExpiry && (
                                    <div className="flex flex-col gap-1">
                                        <Label htmlFor={`purchase-expiry-${idx}`}>
                                            Kedaluwarsa <RequiredMark />
                                        </Label>
                                        <Input id={`purchase-expiry-${idx}`} type="date" className="w-44" aria-label={`Kedaluwarsa ${ing.name}`} value={r.expiry_date} onChange={(e) => setRow(idx, { expiry_date: e.target.value })} />
                                    </div>
                                )}
                            </div>
                        </div>
                    );
                })}
                {rows.length < purchasable.length && (
                    <Button type="button" variant="outline" className="self-start" onClick={() => setRows((prev) => [...prev, emptyRow()])}>
                        <PlusIcon className="size-4" />
                        Tambah bahan
                    </Button>
                )}
            </div>

            <div className="flex flex-col gap-1">
                <Label htmlFor="nominal-beli">Total nota (Rp) <RequiredMark /></Label>
                <Input id="nominal-beli" inputMode="numeric" value={nominal} onChange={(e) => setNominal(e.target.value.replace(/\D/g, ''))} />
                <p className="text-[13px] text-muted-foreground">
                    Total rincian: {fmt(itemTotal)}. Harga tiap bahan harus mencakup persis total nota.
                </p>
            </div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="note-beli">Keterangan (opsional)</Label>
                <Input id="note-beli" value={note} onChange={(e) => setNote(e.target.value)} placeholder="Toko / alasan membeli" />
            </div>
            <div key={fileKey} className="grid gap-3 sm:grid-cols-2">
                <FileField id="photo-nota" label="Foto nota" file={notaFile} onChange={setNotaFile} hint="Pastikan nominal dan nama toko terbaca." />
                <FileField id="photo-goods" label="Foto barang" file={goodsFile} onChange={setGoodsFile} hint="Satu foto yang menunjukkan barang yang dibeli." />
            </div>

            {messages.map(([k, v]) => (
                <p key={k} className="text-sm text-destructive">{v}</p>
            ))}
            <Button type="submit" size="lg" disabled={!hasOpenShift || processing || !valid}>
                <ShoppingBasketIcon className="size-5" />
                Simpan Belanja Bahan
            </Button>
            {!hasOpenShift && <p className="text-sm text-destructive">Buka shift dulu di halaman Transaksi.</p>}
        </form>
    );
}

function OtherExpenseForm({ expenseRules, hasOpenShift, errors }) {
    const { data, setData, post, processing, reset, transform } = useForm({
        category: '',
        nominal: '',
        note: '',
        photo: null,
    });
    const [fileKey, setFileKey] = useState(0);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [data.category, data.nominal, data.note]);

    function submit(e) {
        e.preventDefault();
        transform((formData) => ({
            ...formData,
            idempotency_key: idempotencyKeyRef.current,
        }));
        post(route('pos.dashboard.expenses.store'), {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                idempotencyKeyRef.current = makeIdempotencyKey();
                reset();
                setFileKey((k) => k + 1);
            },
        });
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <p className="text-[13px] text-muted-foreground">Gas, kebersihan, transport, dan keperluan lain yang tidak menambah stok bahan.</p>
            <div className="flex flex-col gap-1">
                <Label htmlFor="category">Kategori <RequiredMark /></Label>
                <select id="category" value={data.category} onChange={(e) => setData('category', e.target.value)} className={selectClass}>
                    <option value="">Pilih kategori…</option>
                    {expenseRules.categories.map((c) => (
                        <option key={c.key} value={c.key}>
                            {c.label}
                        </option>
                    ))}
                </select>
            </div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="nominal">Nominal (Rp) <RequiredMark /></Label>
                <Input id="nominal" inputMode="numeric" value={data.nominal} onChange={(e) => setData('nominal', e.target.value.replace(/\D/g, ''))} />
            </div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="note">Keterangan (opsional)</Label>
                <Input id="note" value={data.note} onChange={(e) => setData('note', e.target.value)} />
            </div>
            <div key={fileKey}>
                <FileField id="photo" label="Foto bukti nota" file={data.photo} onChange={(f) => setData('photo', f)} />
            </div>
            {['category', 'nominal', 'photo'].map((k) => errors[k] && <p key={k} className="text-sm text-destructive">{errors[k]}</p>)}
            <Button type="submit" size="lg" disabled={!hasOpenShift || processing || !data.nominal || !data.category || !data.photo}>
                Simpan Pengeluaran
            </Button>
            {!hasOpenShift && <p className="text-sm text-destructive">Buka shift dulu di halaman Transaksi.</p>}
        </form>
    );
}

function OutletNeedForm({ outletNeeds, expenseRules, hasOpenShift, errors }) {
    const emptyRow = () => ({ outlet_need_id: '', qty: '' });
    const [rows, setRows] = useState([emptyRow()]);
    const [category, setCategory] = useState('');
    const [nominal, setNominal] = useState('');
    const [note, setNote] = useState('');
    const [photoFile, setPhotoFile] = useState(null);
    const [fileKey, setFileKey] = useState(0);
    const [processing, setProcessing] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [rows, category, nominal, note]);

    const byId = useMemo(() => Object.fromEntries(outletNeeds.map((n) => [String(n.id), n])), [outletNeeds]);
    const used = rows.map((r) => r.outlet_need_id).filter(Boolean);
    const rowValid = (r) => r.outlet_need_id && Number(r.qty) > 0;
    const valid = outletNeeds.length > 0 && rows.every(rowValid) && category && Number(nominal) > 0 && photoFile;

    function setRow(idx, patch) {
        setRows((prev) => prev.map((r, i) => (i === idx ? { ...r, ...patch } : r)));
    }

    function pick(idx, id) {
        const need = byId[id];
        setRow(idx, { outlet_need_id: id });
        if (!category && need?.defaultCategoryKey) {
            setCategory(need.defaultCategoryKey);
        }
    }

    function submit(e) {
        e.preventDefault();
        setProcessing(true);
        router.post(
            route('pos.dashboard.expenses.store'),
            {
                idempotency_key: idempotencyKeyRef.current,
                category,
                needs: rows.map((r) => ({ outlet_need_id: r.outlet_need_id, qty: r.qty })),
                nominal,
                note,
                photo: photoFile,
            },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    idempotencyKeyRef.current = makeIdempotencyKey();
                    setRows([emptyRow()]);
                    setCategory('');
                    setNominal('');
                    setNote('');
                    setPhotoFile(null);
                    setFileKey((k) => k + 1);
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    const messages = Object.entries(errors ?? {}).filter(([k]) => k === 'category' || k === 'nominal' || k === 'photo' || k === 'needs' || k.startsWith('needs.'));

    return (
        <form onSubmit={submit} className="flex flex-col gap-4">
            <p className="text-[13px] text-muted-foreground">
                Untuk kebutuhan operasional non-stok (seperti gunting, lakban, perlengkapan). Tidak menambah stok bahan.
            </p>

            {outletNeeds.length === 0 ? (
                <p className="rounded-lg border border-dashed border-border px-3 py-3 text-sm text-muted-foreground">
                    Belum ada item kebutuhan outlet aktif. Tambahkan di Admin &rarr; Master Data &rarr; Kebutuhan Outlet.
                </p>
            ) : (
                <div className="flex flex-col gap-3">
                    {rows.map((r, idx) => {
                        const need = byId[r.outlet_need_id];

                        return (
                            <div key={idx} className="flex flex-col gap-2 rounded-xl border border-border bg-muted/30 p-3">
                                <div className="flex items-end gap-2">
                                    <div className="flex flex-1 flex-col gap-1">
                                        <Label htmlFor={`outlet-need-${idx}`}>Kebutuhan <RequiredMark /></Label>
                                        <select id={`outlet-need-${idx}`} className={selectClass} value={r.outlet_need_id} onChange={(e) => pick(idx, e.target.value)}>
                                            <option value="">Pilih kebutuhan…</option>
                                            {outletNeeds.map((n) => (
                                                <option key={n.id} value={n.id} disabled={used.includes(String(n.id)) && String(n.id) !== r.outlet_need_id}>
                                                    {n.name} ({n.unit})
                                                </option>
                                            ))}
                                        </select>
                                    </div>
                                    {rows.length > 1 && (
                                        <Button type="button" variant="outline" size="icon" aria-label={`Hapus kebutuhan ${idx + 1}`} onClick={() => setRows((prev) => prev.filter((_, i) => i !== idx))}>
                                            <XIcon className="size-5" />
                                        </Button>
                                    )}
                                </div>
                                <div className="flex flex-col gap-1">
                                    <Label htmlFor={`outlet-need-qty-${idx}`}>Jumlah <RequiredMark /></Label>
                                    <Input
                                        id={`outlet-need-qty-${idx}`}
                                        className="w-40"
                                        inputMode="decimal"
                                        placeholder={need ? `Jumlah (${need.unit})` : 'Jumlah'}
                                        value={r.qty}
                                        onChange={(e) => setRow(idx, { qty: e.target.value.replace(/[^0-9.]/g, '') })}
                                    />
                                </div>
                            </div>
                        );
                    })}
                    {rows.length < outletNeeds.length && (
                        <Button type="button" variant="outline" className="self-start" onClick={() => setRows((prev) => [...prev, emptyRow()])}>
                            <PlusIcon className="size-4" />
                            Tambah kebutuhan
                        </Button>
                    )}
                </div>
            )}

            <div className="flex flex-col gap-1">
                <Label htmlFor="need-category">Kategori <RequiredMark /></Label>
                <select id="need-category" value={category} onChange={(e) => setCategory(e.target.value)} className={selectClass}>
                    <option value="">Pilih kategori…</option>
                    {expenseRules.categories.map((c) => (
                        <option key={c.key} value={c.key}>
                            {c.label}
                        </option>
                    ))}
                </select>
            </div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="nominal-need">Total nota (Rp) <RequiredMark /></Label>
                <Input id="nominal-need" inputMode="numeric" value={nominal} onChange={(e) => setNominal(e.target.value.replace(/\D/g, ''))} />
            </div>
            <div className="flex flex-col gap-1">
                <Label htmlFor="note-need">Keterangan (opsional)</Label>
                <Input id="note-need" value={note} onChange={(e) => setNote(e.target.value)} placeholder="Toko / keperluan" />
            </div>
            <div key={fileKey}>
                <FileField id="photo-need" label="Foto bukti nota" file={photoFile} onChange={setPhotoFile} />
            </div>
            {messages.map(([k, v]) => (
                <p key={k} className="text-sm text-destructive">{v}</p>
            ))}
            <Button type="submit" size="lg" disabled={!hasOpenShift || processing || !valid}>
                <WrenchIcon className="size-5" />
                Simpan Kebutuhan Outlet
            </Button>
            {!hasOpenShift && <p className="text-sm text-destructive">Buka shift dulu di halaman Transaksi.</p>}
        </form>
    );
}

function PengeluaranTab({ expenses, expenseRules, outletNeeds, hasOpenShift, errors }) {
    const sisaShift = Math.max(0, expenseRules.limitPerShift - expenseRules.spentThisShift);

    return (
        <div className="grid items-start gap-4 lg:grid-cols-[minmax(0,34rem)_minmax(0,1fr)]">
            <Card>
                <CardContent className="flex flex-col gap-4 pt-4">
                    <p className="rounded-lg bg-muted/60 px-3 py-2 text-[13px] text-muted-foreground">
                        Dibayar dari laci kasir. Maksimal {fmt(expenseRules.limitPerTransaction)} per pengeluaran, sisa batas shift ini {fmt(sisaShift)}. Pembelian lebih besar diajukan ke pusat.
                    </p>
                    <OutletNeedForm outletNeeds={outletNeeds} expenseRules={expenseRules} hasOpenShift={hasOpenShift} errors={errors} />
                </CardContent>
            </Card>

            <div>
                <div className="mb-2 flex items-baseline justify-between">
                    <div className="text-base font-semibold">Pengeluaran Hari Ini</div>
                    <div className="text-sm text-muted-foreground">
                        Total {fmt(expenses.reduce((s, e) => s + e.nominal, 0))}
                    </div>
                </div>
                {expenses.length === 0 && <p className="text-sm text-muted-foreground">Belum ada pengeluaran tercatat.</p>}
                <div className="grid gap-2 xl:grid-cols-2">
                    {expenses.map((e) => (
                        <div key={e.id} className="rounded-lg border border-border bg-card p-3">
                            <div className="flex items-start justify-between gap-2">
                                <div className="text-[15px] font-semibold">{fmt(e.nominal)}</div>
                                <div className="flex flex-wrap justify-end gap-1">
                                    {e.isPurchase && <span className="rounded-full bg-primary/10 px-2 py-0.5 text-xs font-semibold text-primary">Belanja bahan</span>}
                                    {e.needs?.length > 0 && <span className="rounded-full bg-secondary px-2 py-0.5 text-xs font-semibold text-secondary-foreground">{e.category ?? 'Kebutuhan outlet'}</span>}
                                    {e.flagged && (
                                        <span className="flex items-center gap-1 rounded-full bg-amber-500/15 px-2 py-0.5 text-xs font-semibold text-amber-700">
                                            <TriangleAlertIcon className="size-3" />
                                            Perlu ditinjau
                                        </span>
                                    )}
                                </div>
                            </div>
                            {e.isPurchase ? (
                                <div className="mt-1 text-sm">{e.items.map((it) => `${it.name} ${fmtQty(it.qty)} ${it.unit}`).join(' · ')}</div>
                            ) : e.needs?.length > 0 ? (
                                <div className="mt-1 text-sm">{e.needs.map((n) => `${n.name} ${fmtQty(n.qty)} ${n.unit}`).join(' · ')}</div>
                            ) : (
                                <div className="mt-1 text-sm">{e.category ?? 'Pengeluaran'}</div>
                            )}
                            {e.note && <div className="text-[13px] text-muted-foreground">{e.note}</div>}
                            <div className="mt-1 flex items-center gap-1 text-[13px] text-muted-foreground">
                                {new Date(e.createdAt).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })}
                                {e.hasPhoto && (
                                    <>
                                        &middot; <PaperclipIcon className="size-3" /> nota
                                    </>
                                )}
                                {e.hasGoodsPhoto && (
                                    <>
                                        &middot; <CameraIcon className="size-3" /> barang
                                    </>
                                )}
                            </div>
                        </div>
                    ))}
                </div>
            </div>
        </div>
    );
}

const STATUS_STYLE = {
    aman: { label: 'Aman', badge: 'bg-success/15 text-success', bar: 'bg-success' },
    menipis: { label: 'Menipis', badge: 'bg-amber-500/15 text-amber-700', bar: 'bg-amber-500' },
    habis: { label: 'Habis', badge: 'bg-destructive/10 text-destructive', bar: 'bg-destructive' },
};

/** Stok Outlet: semua bahan outlet beserta status terhadap batas minimum (hanya dilihat; stok bertambah lewat Penerimaan Barang / Belanja bahan). */
function StokOutletTab({ stockList }) {
    const [query, setQuery] = useState('');
    const [filter, setFilter] = useState('semua');
    const count = (s) => stockList.filter((i) => i.status === s).length;
    const q = query.trim().toLowerCase();
    const visible = stockList.filter((i) => (filter === 'semua' || i.status === filter) && (!q || i.name.toLowerCase().includes(q)));
    const groups = groupItems(visible, (i) => i.group);

    return (
        <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-2">
                <div className="relative min-w-64 flex-1">
                    <SearchIcon className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input className="pl-9" placeholder="Cari bahan…" value={query} onChange={(e) => setQuery(e.target.value)} />
                </div>
                {[
                    ['semua', `Semua (${stockList.length})`],
                    ['menipis', `Menipis (${count('menipis')})`],
                    ['habis', `Habis (${count('habis')})`],
                ].map(([key, label]) => (
                    <Button key={key} variant={filter === key ? 'default' : 'outline'} aria-pressed={filter === key} onClick={() => setFilter(key)}>
                        {label}
                    </Button>
                ))}
            </div>
            <p className="text-[13px] text-muted-foreground">
                Stok menurut sistem. Stok bertambah lewat Penerimaan Barang (kiriman Pusat) atau Pengeluaran &rarr; Belanja bahan (bahan yang boleh dibeli outlet). Selisih dengan hitungan fisik dikoreksi lewat Closing Stock.
            </p>

            {groups.length === 0 && <p className="py-8 text-center text-sm text-muted-foreground">Tidak ada bahan yang cocok.</p>}
            {groups.map((g) => (
                <section key={g.label} className="flex flex-col gap-2">
                    <GroupHeading label={g.label} filled={g.items.filter((i) => i.status === 'aman').length} total={g.items.length} />
                    <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {g.items.map((i) => {
                            const st = STATUS_STYLE[i.status];
                            const pct = i.par ? Math.min(100, Math.round((i.stock / i.par) * 100)) : null;

                            return (
                                <div key={i.id} className="rounded-xl border border-border bg-card p-3">
                                    <div className="flex items-start justify-between gap-2">
                                        <div className="text-[15px] font-semibold leading-tight">{i.name}</div>
                                        <span className={`shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold ${st.badge}`}>{st.label}</span>
                                    </div>
                                    <div className="mt-2 text-2xl font-bold tabular-nums">
                                        {fmtQty(i.stock)} <span className="text-sm font-medium text-muted-foreground">{i.unit}</span>
                                    </div>
                                    {pct !== null && (
                                        <div className="mt-2 h-1.5 overflow-hidden rounded-full bg-muted">
                                            <div className={`h-full rounded-full ${st.bar}`} style={{ width: `${pct}%` }} />
                                        </div>
                                    )}
                                    <div className="mt-2 flex flex-wrap gap-x-3 gap-y-0.5 text-[13px] text-muted-foreground">
                                        {i.min !== null && <span>Min {fmtQty(i.min)}</span>}
                                        {i.par !== null && <span>Par {fmtQty(i.par)}</span>}
                                        {i.nearestExpiry && <span>Kedaluwarsa terdekat {new Date(i.nearestExpiry).toLocaleDateString('id-ID', { day: 'numeric', month: 'short' })}</span>}
                                    </div>
                                    {i.purchasable && <div className="mt-1.5 text-[13px] font-medium text-primary">Boleh dibeli outlet</div>}
                                </div>
                            );
                        })}
                    </div>
                </section>
            ))}
        </div>
    );
}

export default function Dashboard({ outlet, hasOpenShift, shiftInfo, expenses, expenseRules, outletNeeds = [] }) {
    const { props } = usePage();

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Dashboard Kasir</div>
                </div>
                <Button variant="outline" onClick={() => router.visit(route('pos.home'))}>
                    <ArrowLeftIcon className="size-4" />
                    Kembali ke Transaksi
                </Button>
            </header>
            <ShiftSummary info={shiftInfo} />
            <div className="flex-1 overflow-y-auto p-4 pb-24">
                <div className="mx-auto w-full max-w-[1600px]">
                    <PengeluaranTab expenses={expenses} expenseRules={expenseRules} outletNeeds={outletNeeds} hasOpenShift={hasOpenShift} errors={props.errors} />
                </div>
            </div>
            <ChangelogFab />
        </div>
    );
}
