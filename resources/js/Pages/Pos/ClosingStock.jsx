import { useMemo, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, SearchIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { GroupHeading, groupItems } from '@/lib/groups';
import ChangelogFab from '@/components/Pos/ChangelogFab';

export default function ClosingStock({ outlet, hasOpenShift, ingredients, done, result }) {
    const { props } = usePage();
    const [values, setValues] = useState({});
    const [processing, setProcessing] = useState(false);
    const [query, setQuery] = useState('');
    const [onlyEmpty, setOnlyEmpty] = useState(false);

    const isFilled = (id) => values[id] !== undefined && values[id] !== '';
    const filledCount = ingredients.filter((i) => isFilled(i.id)).length;
    const allFilled = filledCount === ingredients.length;
    const percent = ingredients.length ? Math.round((filledCount / ingredients.length) * 100) : 0;

    // Kelompok tetap dihitung dari SELURUH bahan (progres tidak ikut berubah saat dicari/disaring).
    const groups = useMemo(() => groupItems(ingredients, (i) => i.group), [ingredients]);
    const q = query.trim().toLowerCase();
    const visible = (i) => (!q || i.name.toLowerCase().includes(q)) && (!onlyEmpty || !isFilled(i.id));

    function submit() {
        setProcessing(true);
        router.post(
            route('pos.closing-stock.store'),
            {
                items: ingredients.map((i) => ({
                    ingredient_id: i.id,
                    stok_real: Number(values[i.id] || 0),
                })),
            },
            { onFinish: () => setProcessing(false) }
        );
    }

    function selisihDisplay(selisih, unit) {
        if (selisih < 0) {
            return <span className="font-semibold text-destructive">Kurang {Math.abs(selisih)} {unit}</span>;
        }
        if (selisih > 0) {
            return <span className="font-semibold text-success">Lebih {selisih} {unit}</span>;
        }
        return <span className="font-semibold text-success">Sesuai</span>;
    }

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Closing Stock Harian</div>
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
                <div className="mx-auto flex w-full max-w-3xl flex-1 flex-col gap-3 p-6">
                    <p className="text-sm text-muted-foreground">
                        Closing stock shift ini sudah tersimpan dan tidak bisa diubah lagi.
                    </p>
                    {groupItems(result.items, (it) => it.group).map((g) => (
                        <div key={g.label} className="flex flex-col gap-2">
                            <h3 className="pt-2 text-[15px] font-bold">{g.label}</h3>
                            {g.items.map((it, idx) => (
                                <div key={idx} className="flex items-center justify-between rounded-lg border border-border bg-card p-3">
                                    <div>
                                        <div className="text-sm font-semibold">{it.name}</div>
                                        <div className="text-[13px] text-muted-foreground">
                                            Stok Sistem: {it.stokSistem} {it.unit} &middot; Stok Real: {it.stokReal} {it.unit}
                                        </div>
                                    </div>
                                    {selisihDisplay(it.selisih, it.unit)}
                                </div>
                            ))}
                        </div>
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

                    <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-3 p-6 pb-4">
                        {!hasOpenShift && <p className="text-sm text-destructive">Buka shift dulu di halaman Transaksi.</p>}
                        {props.errors?.items && <p className="text-sm text-destructive">{props.errors.items}</p>}
                        <p className="text-sm text-muted-foreground">
                            Data stok sistem diambil otomatis dari transaksi hari ini. Masukkan hasil hitung stok fisik riil di outlet — tidak perlu menunggu persetujuan Pusat untuk menyimpan.
                        </p>

                        {groups.map((g) => {
                            const rows = g.items.filter(visible);
                            if (rows.length === 0) return null;

                            return (
                                <section key={g.label} className="flex flex-col gap-2">
                                    <GroupHeading label={g.label} filled={g.items.filter((i) => isFilled(i.id)).length} total={g.items.length} />
                                    <div className="grid gap-2 lg:grid-cols-2">
                                    {rows.map((i) => {
                                        const real = values[i.id];
                                        const selisih = isFilled(i.id) ? Number(real) - i.stokSistem : null;

                                        return (
                                            <div key={i.id} className="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-border bg-card p-3">
                                                <div className="min-w-0">
                                                    <div className="text-[15px] font-semibold">{i.name}</div>
                                                    <div className="text-[13px] text-muted-foreground">
                                                        Stok Sistem: {i.stokSistem} {i.unit}
                                                    </div>
                                                </div>
                                                <div className="flex items-center gap-3">
                                                    <Input
                                                        className="w-32"
                                                        inputMode="numeric"
                                                        placeholder="Stok real"
                                                        aria-label={`Stok real ${i.name}`}
                                                        value={real ?? ''}
                                                        onChange={(e) => setValues((prev) => ({ ...prev, [i.id]: e.target.value.replace(/\D/g, '') }))}
                                                    />
                                                    <div className="w-28 text-right text-[13px]">
                                                        {selisih === null ? <span className="text-muted-foreground">-</span> : selisihDisplay(selisih, i.unit)}
                                                    </div>
                                                </div>
                                            </div>
                                        );
                                    })}
                                    </div>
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
                            <Button size="lg" disabled={!allFilled || !hasOpenShift || processing} onClick={submit}>
                                Simpan Closing Stock
                            </Button>
                        </div>
                    </div>
                </>
            )}
            <ChangelogFab lifted />
        </div>
    );
}
