import { useEffect, useMemo, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, CheckIcon, PackagePlusIcon, SearchIcon, XIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { groupItems } from '@/lib/groups';
import { makeIdempotencyKey } from '@/lib/idempotency';
import ChangelogFab from '@/components/Pos/ChangelogFab';

function fmtQty(n) {
    return Number(n).toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

function fmtPrice(n) {
    return `Rp${Number(n).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

function localDateStr(daysOffset = 0) {
    const d = new Date();
    d.setDate(d.getDate() + daysOffset);
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');

    return `${y}-${m}-${day}`;
}

export default function StokMasuk({ outlet, ingredients, recentEntries = [] }) {
    const { props } = usePage();
    const [entries, setEntries] = useState({});
    const [note, setNote] = useState('');
    const [query, setQuery] = useState('');
    const [onlyFilled, setOnlyFilled] = useState(false);
    const [processing, setProcessing] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [entries, note]);

    const today = localDateStr(0);
    const groups = useMemo(() => groupItems(ingredients, (i) => i.group), [ingredients]);
    const q = query.trim().toLowerCase();

    function getQty(id) {
        return entries[id]?.qty ?? '';
    }

    function hasPositiveQty(id) {
        return Number(getQty(id)) > 0;
    }

    function hasTotalPrice(id) {
        const totalPrice = entries[id]?.total_price;

        return totalPrice !== undefined && totalPrice !== '' && Number.isFinite(Number(totalPrice)) && Number(totalPrice) >= 0;
    }

    function updateQty(ingredient, raw) {
        const cleaned = raw.replace(/[^0-9.]/g, '').replace(/(\..*)\./g, '$1');
        setEntries((prev) => {
            const existing = prev[ingredient.id] ?? {};
            const defaultExpiry =
                ingredient.trackExpiry && !existing.expiry_date && ingredient.shelfLifeDays
                    ? localDateStr(ingredient.shelfLifeDays)
                    : existing.expiry_date ?? '';

            return {
                ...prev,
                [ingredient.id]: {
                    ...existing,
                    qty: cleaned,
                    expiry_date: defaultExpiry,
                    lot_no: existing.lot_no ?? '',
                },
            };
        });
    }

    function updateField(id, field, value) {
        setEntries((prev) => ({
            ...prev,
            [id]: {
                ...(prev[id] ?? { qty: '', expiry_date: '', lot_no: '' }),
                [field]: value,
            },
        }));
    }

    function clearEntry(id) {
        setEntries((prev) => {
            const next = { ...prev };
            delete next[id];

            return next;
        });
    }

    const filledIngredients = ingredients.filter((i) => hasPositiveQty(i.id));
    const missingPrice = filledIngredients.some((i) => !hasTotalPrice(i.id));
    const missingExpiry = filledIngredients.some((i) => i.trackExpiry && !entries[i.id]?.expiry_date);
    const invalidExpiry = filledIngredients.some((i) => i.trackExpiry && entries[i.id]?.expiry_date && entries[i.id].expiry_date < today);
    const canSubmit = filledIngredients.length > 0 && !missingPrice && !missingExpiry && !invalidExpiry && !processing;

    const visible = (i) => (!q || i.name.toLowerCase().includes(q)) && (!onlyFilled || hasPositiveQty(i.id));

    function submit() {
        if (!canSubmit) return;

        setProcessing(true);
        router.post(
            route('pos.stok-masuk.store'),
            {
                idempotency_key: idempotencyKeyRef.current,
                note: note.trim() || null,
                items: filledIngredients.map((i) => ({
                    ingredient_id: i.id,
                    qty: Number(entries[i.id].qty),
                    total_price: Number(entries[i.id].total_price),
                    expiry_date: i.trackExpiry ? entries[i.id].expiry_date : null,
                    lot_no: i.trackExpiry && entries[i.id].lot_no?.trim() ? entries[i.id].lot_no.trim() : null,
                })),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    idempotencyKeyRef.current = makeIdempotencyKey();
                    setEntries({});
                    setNote('');
                    setOnlyFilled(false);
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    const errorMessages = Object.entries(props.errors ?? {}).filter(
        ([k]) => k === 'items' || k.startsWith('items.') || k === 'note'
    );

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Stok Masuk Outlet</div>
                </div>
                <Button variant="outline" onClick={() => router.visit(route('pos.home'))}>
                    <ArrowLeftIcon className="size-4" />
                    Kembali ke Transaksi
                </Button>
            </header>

            <div className="sticky top-0 z-10 border-b border-border bg-background/95 backdrop-blur">
                <div className="mx-auto flex w-full max-w-6xl flex-col gap-3 px-6 py-3">
                    <div className="flex flex-wrap items-center gap-2">
                        <div className="relative min-w-60 flex-1">
                            <SearchIcon className="pointer-events-none absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                            <Input
                                className="pl-9"
                                placeholder="Cari bahan yang masuk…"
                                aria-label="Cari bahan"
                                value={query}
                                onChange={(e) => setQuery(e.target.value)}
                            />
                        </div>
                        <Button
                            variant={onlyFilled ? 'default' : 'outline'}
                            onClick={() => setOnlyFilled((v) => !v)}
                            aria-pressed={onlyFilled}
                        >
                            Sudah diisi ({filledIngredients.length})
                        </Button>
                    </div>
                </div>
            </div>

            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-5 p-6 pb-8 lg:grid lg:grid-cols-[minmax(0,1fr)_21rem] lg:items-start">
                <div className="flex flex-col gap-4">
                    <Card>
                        <CardContent className="flex flex-col gap-2 pt-4">
                            <Label htmlFor="stok-masuk-note">Catatan / Referensi (opsional)</Label>
                            <Input
                                id="stok-masuk-note"
                                placeholder="Mis. Kiriman baru / No. surat jalan / dari gudang"
                                value={note}
                                maxLength={255}
                                onChange={(e) => setNote(e.target.value)}
                            />
                            <p className="text-[13px] text-muted-foreground">
                                Isi jumlah pada bahan yang baru datang ke outlet. Setelah disimpan, stok outlet langsung bertambah.
                            </p>
                        </CardContent>
                    </Card>

                    {errorMessages.map(([k, v]) => (
                        <p key={k} className="rounded-lg bg-destructive/10 px-3 py-2 text-sm text-destructive">
                            {v}
                        </p>
                    ))}

                    {groups.map((g) => {
                        const rows = g.items.filter(visible);
                        if (rows.length === 0) return null;
                        const filledInGroup = g.items.filter((i) => hasPositiveQty(i.id)).length;

                        return (
                            <section key={g.label} className="flex flex-col gap-2">
                                <div className="flex items-center justify-between pt-2">
                                    <h3 className="text-[15px] font-bold">{g.label}</h3>
                                    {filledInGroup > 0 && (
                                        <span className="flex items-center gap-1 text-[13px] font-semibold text-emerald-700 dark:text-emerald-400">
                                            <CheckIcon className="size-4" />
                                            {filledInGroup} diisi
                                        </span>
                                    )}
                                </div>
                                <div className="grid gap-2">
                                    {rows.map((i) => {
                                        const entry = entries[i.id];
                                        const qtyVal = entry?.qty ?? '';
                                        const active = Number(qtyVal) > 0;
                                        const nextStock = active ? i.currentStock + Number(qtyVal) : null;

                                        return (
                                            <div
                                                key={i.id}
                                                className={`flex flex-col gap-3 rounded-lg border bg-card p-3 transition-colors ${
                                                    active ? 'border-emerald-500/60 bg-emerald-500/5' : 'border-border'
                                                }`}
                                            >
                                                <div className="flex flex-wrap items-center justify-between gap-3">
                                                    <div className="min-w-0 flex-1">
                                                        <div className="text-[15px] font-semibold">{i.name}</div>
                                                        <div className="text-[13px] text-muted-foreground">
                                                            Stok saat ini: {fmtQty(i.currentStock)} {i.unit}
                                                            {nextStock !== null && (
                                                                <span className="ml-2 font-semibold text-emerald-700 dark:text-emerald-400">
                                                                    &rarr; {fmtQty(nextStock)} {i.unit}
                                                                </span>
                                                            )}
                                                        </div>
                                                    </div>
                                                    <div className="flex items-center gap-2">
                                                        <Input
                                                            className="w-32"
                                                            inputMode="decimal"
                                                            placeholder={`0 ${i.unit}`}
                                                            aria-label={`Jumlah masuk ${i.name}`}
                                                            value={qtyVal}
                                                            onChange={(e) => updateQty(i, e.target.value)}
                                                        />
                                                        {active && (
                                                            <Button
                                                                type="button"
                                                                variant="ghost"
                                                                size="icon-sm"
                                                                aria-label={`Kosongkan ${i.name}`}
                                                                onClick={() => clearEntry(i.id)}
                                                            >
                                                                <XIcon className="size-4" />
                                                            </Button>
                                                        )}
                                                    </div>
                                                </div>

                                                {active && (
                                                    <div className="flex flex-wrap items-center gap-3 border-t border-border/60 pt-2.5">
                                                        <div className="flex items-center gap-2">
                                                            <Label htmlFor={`total-price-${i.id}`} className="text-[13px] text-muted-foreground">
                                                                Harga total (Rp)
                                                            </Label>
                                                            <Input
                                                                id={`total-price-${i.id}`}
                                                                type="number"
                                                                min="0"
                                                                step="0.01"
                                                                className="w-44"
                                                                inputMode="decimal"
                                                                placeholder="0"
                                                                aria-label={`Harga total ${i.name}`}
                                                                value={entry?.total_price ?? ''}
                                                                onChange={(e) => updateField(i.id, 'total_price', e.target.value)}
                                                            />
                                                        </div>
                                                        {hasTotalPrice(i.id) && (
                                                            <span className="text-[13px] text-muted-foreground">
                                                                HPP/unit: {fmtPrice(Number(entry.total_price) / Number(qtyVal))}
                                                            </span>
                                                        )}
                                                    </div>
                                                )}

                                                {active && i.trackExpiry && (
                                                    <div className="flex flex-wrap items-center gap-3 border-t border-border/60 pt-2.5">
                                                        <div className="flex items-center gap-2">
                                                            <Label htmlFor={`exp-${i.id}`} className="text-[13px] text-muted-foreground">
                                                                Kedaluwarsa
                                                            </Label>
                                                            <Input
                                                                id={`exp-${i.id}`}
                                                                type="date"
                                                                min={today}
                                                                className="w-44"
                                                                aria-label={`Kedaluwarsa ${i.name}`}
                                                                value={entry?.expiry_date ?? ''}
                                                                onChange={(e) => updateField(i.id, 'expiry_date', e.target.value)}
                                                            />
                                                        </div>
                                                        <div className="flex items-center gap-2">
                                                            <Label htmlFor={`lot-${i.id}`} className="text-[13px] text-muted-foreground">
                                                                No. Lot
                                                            </Label>
                                                            <Input
                                                                id={`lot-${i.id}`}
                                                                className="w-36"
                                                                placeholder="Opsional"
                                                                maxLength={50}
                                                                aria-label={`No. Lot ${i.name}`}
                                                                value={entry?.lot_no ?? ''}
                                                                onChange={(e) => updateField(i.id, 'lot_no', e.target.value)}
                                                            />
                                                        </div>
                                                    </div>
                                                )}
                                            </div>
                                        );
                                    })}
                                </div>
                            </section>
                        );
                    })}

                    {groups.every((g) => g.items.filter(visible).length === 0) && (
                        <p className="py-8 text-center text-sm text-muted-foreground">
                            {onlyFilled && !q ? 'Belum ada bahan yang diisi.' : 'Tidak ada bahan yang cocok.'}
                        </p>
                    )}
                </div>

                <aside className="flex flex-col gap-3">
                    <div className="text-base font-semibold">Riwayat Stok Masuk Terbaru</div>
                    {recentEntries.length === 0 && (
                        <p className="text-sm text-muted-foreground">Belum ada catatan stok masuk dari POS.</p>
                    )}
                    <div className="flex flex-col gap-2">
                        {recentEntries.map((r) => (
                            <div key={r.id} className="rounded-lg border border-border bg-card p-3">
                                <div className="flex items-baseline justify-between gap-2">
                                    <span className="text-sm font-semibold">{r.ingredientName}</span>
                                    <span className="text-sm font-bold text-emerald-700 tabular-nums dark:text-emerald-400">
                                        +{fmtQty(r.qty)} {r.unit}
                                    </span>
                                </div>
                                {r.totalPrice !== null && r.totalPrice !== undefined && (
                                    <div className="mt-1 text-[13px] text-muted-foreground">
                                        Harga total {fmtPrice(r.totalPrice)} · HPP/unit {fmtPrice(r.unitPrice)}
                                    </div>
                                )}
                                {r.note && <div className="mt-0.5 text-[13px] text-muted-foreground">{r.note}</div>}
                                {r.createdAt && (
                                    <div className="mt-1 text-xs text-muted-foreground">
                                        {new Date(r.createdAt).toLocaleString('id-ID', {
                                            day: 'numeric',
                                            month: 'short',
                                            hour: '2-digit',
                                            minute: '2-digit',
                                        })}
                                    </div>
                                )}
                            </div>
                        ))}
                    </div>
                </aside>
            </div>

            <div className="sticky bottom-0 z-10 border-t border-border bg-card">
                <div className="mx-auto flex w-full max-w-6xl items-center justify-between gap-4 px-6 py-3">
                    <div className="text-sm text-muted-foreground">
                        {filledIngredients.length === 0 && 'Isi jumlah pada bahan yang masuk ke outlet.'}
                        {filledIngredients.length > 0 && missingPrice && (
                            <span className="font-medium text-destructive">Isi harga total untuk setiap bahan yang dipilih.</span>
                        )}
                        {filledIngredients.length > 0 && !missingPrice && missingExpiry && (
                            <span className="font-medium text-destructive">Lengkapi tanggal kedaluwarsa untuk bahan yang dipilih.</span>
                        )}
                        {filledIngredients.length > 0 && !missingPrice && !missingExpiry && invalidExpiry && (
                            <span className="font-medium text-destructive">Tanggal kedaluwarsa tidak boleh di masa lalu.</span>
                        )}
                        {filledIngredients.length > 0 && !missingPrice && !missingExpiry && !invalidExpiry && (
                            <span className="font-medium text-foreground">{filledIngredients.length} bahan siap ditambahkan ke stok outlet.</span>
                        )}
                    </div>
                    <Button size="lg" className="bg-emerald-600 text-white hover:bg-emerald-700" disabled={!canSubmit} onClick={submit}>
                        <PackagePlusIcon className="size-5" />
                        Simpan Stok Masuk
                    </Button>
                </div>
            </div>

            <ChangelogFab lifted />
        </div>
    );
}
