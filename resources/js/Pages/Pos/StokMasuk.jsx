import { router } from '@inertiajs/react';
import { ArrowLeftIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import ChangelogFab from '@/components/Pos/ChangelogFab';

function fmtQty(n) {
    return Number(n).toLocaleString('id-ID', { maximumFractionDigits: 4 });
}

function fmtPrice(n) {
    return `Rp${Number(n).toLocaleString('id-ID', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;
}

export default function StokMasuk({ outlet, recentEntries = [] }) {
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

            <main className="mx-auto w-full max-w-6xl flex-1 p-6">
                <section className="flex flex-col gap-3">
                    <h1 className="text-base font-semibold">Riwayat Stok Masuk Terbaru</h1>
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
                </section>
            </main>

            <ChangelogFab />
        </div>
    );
}
