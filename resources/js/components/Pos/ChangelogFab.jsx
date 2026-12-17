import { useEffect, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { LocateFixedIcon, SparklesIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import SorotOverlay from '@/components/Pos/SorotOverlay';

const KIND = {
    fitur: ['Fitur baru', 'bg-sky-100 text-sky-900'],
    perbaikan: ['Perbaikan', 'bg-emerald-100 text-emerald-900'],
    perubahan: ['Perubahan', 'bg-amber-100 text-amber-900'],
};

/**
 * Tombol "Yang Baru" (kiri bawah) + panel daftar perubahan untuk klien. Data dari prop bersama `changelog`
 * (App\Support\Changelog, config/changelog.php); tanpa status baca/penyimpanan. Disembunyikan bila daftar kosong.
 * `lifted` menaikkan tombol di halaman yang punya bilah aksi melekat di bawah (mis. Closing Stock).
 *
 * Entri ber-`sorot` punya tombol "Tunjukkan": halaman tujuan dibuka (bila belum di sana) lalu elemen ber-atribut
 * data-sorot disorot (SorotOverlay). Perpindahan lewat `?sorot=<target>`, dibaca di halaman tujuan lalu dibuang dari URL.
 * Keranjang Transaksi hanya ada di memori halaman, jadi pindah halaman saat keranjang terisi meminta konfirmasi
 * (Transaksi mengisi window.__posCartCount).
 */
export default function ChangelogFab({ lifted = false }) {
    const entries = usePage().props.changelog ?? [];
    const [open, setOpen] = useState(false);
    const [sorot, setSorot] = useState(null);        // { target, catatan } sedang disorot
    const [confirmNav, setConfirmNav] = useState(null);   // entri.sorot yang menunggu konfirmasi pindah halaman

    // Tiba dari "Tunjukkan" di halaman lain: ?sorot=<target> -> sorot, lalu bersihkan URL.
    useEffect(() => {
        const url = new URL(window.location.href);
        const target = url.searchParams.get('sorot');
        if (!target) return;

        url.searchParams.delete('sorot');
        window.history.replaceState(window.history.state, '', url.pathname + url.search + url.hash);
        const found = entries.find((e) => e.sorot?.target === target);
        if (found) setSorot({ target, catatan: found.sorot.catatan });
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    if (entries.length === 0) return null;

    function tunjukkan(s) {
        setOpen(false);

        if (window.location.pathname === s.path) {
            // Tunggu animasi tutup panel selesai agar posisi elemen terukur benar.
            setTimeout(() => setSorot({ target: s.target, catatan: s.catatan }), 300);

            return;
        }

        if ((window.__posCartCount ?? 0) > 0) {
            setTimeout(() => setConfirmNav(s), 300);

            return;
        }

        router.visit(`${s.path}?sorot=${encodeURIComponent(s.target)}`);
    }

    const groups = [];
    for (const e of entries) {
        const last = groups[groups.length - 1];
        if (last && last.label === e.tanggalLabel) last.items.push(e);
        else groups.push({ label: e.tanggalLabel, items: [e] });
    }

    return (
        <>
            <button
                type="button"
                data-testid="changelog-fab"
                data-sorot="tombol-yang-baru"
                aria-label="Yang Baru: daftar perubahan aplikasi"
                onClick={() => setOpen(true)}
                className={`fixed left-4 z-40 flex h-12 items-center gap-2 rounded-full bg-primary px-4 text-[15px] font-medium text-primary-foreground shadow-lg ring-2 ring-background transition-transform active:scale-95 ${lifted ? 'bottom-24' : 'bottom-4'}`}
            >
                <SparklesIcon className="size-5" />
                Yang Baru
            </button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="max-h-[85vh] overflow-y-auto sm:max-w-lg" data-testid="changelog-panel">
                    <DialogHeader>
                        <DialogTitle>Yang Baru</DialogTitle>
                        <DialogDescription>Perubahan terbaru pada aplikasi kasir, yang terbaru di atas.</DialogDescription>
                    </DialogHeader>
                    <div className="flex flex-col gap-5">
                        {groups.map((g) => (
                            <section key={g.label}>
                                <h3 className="mb-2 text-sm font-semibold text-muted-foreground">{g.label}</h3>
                                <ul className="flex flex-col gap-3">
                                    {g.items.map((e) => {
                                        const [kindLabel, kindCls] = KIND[e.jenis] ?? KIND.perubahan;

                                        return (
                                            <li key={e.key} className="rounded-xl border border-border bg-card p-3">
                                                <div className="mb-1.5 flex flex-wrap items-center gap-1.5">
                                                    {e.baru && <span className="rounded-full bg-sky-600 px-2 py-0.5 text-xs font-semibold text-white">Baru</span>}
                                                    <span className={`rounded-full px-2 py-0.5 text-xs font-medium ${kindCls}`}>{kindLabel}</span>
                                                </div>
                                                <div className="text-[15px] font-semibold leading-snug">{e.judul}</div>
                                                <p className="mt-1 text-sm leading-relaxed text-muted-foreground">{e.isi}</p>
                                                {e.sorot && (
                                                    <div className="mt-2.5">
                                                        <Button size="sm" variant="outline" data-testid={`tunjukkan-${e.sorot.target}`} onClick={() => tunjukkan(e.sorot)}>
                                                            <LocateFixedIcon className="size-4" />
                                                            Tunjukkan
                                                        </Button>
                                                    </div>
                                                )}
                                            </li>
                                        );
                                    })}
                                </ul>
                            </section>
                        ))}
                    </div>
                </DialogContent>
            </Dialog>

            <Dialog open={confirmNav !== null} onOpenChange={(o) => !o && setConfirmNav(null)}>
                <DialogContent data-testid="sorot-confirm">
                    <DialogHeader>
                        <DialogTitle>Pindah halaman?</DialogTitle>
                        <DialogDescription>Keranjang yang sedang diisi akan dikosongkan kalau Anda pindah ke halaman lain.</DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setConfirmNav(null)}>
                            Tetap di sini
                        </Button>
                        <Button
                            onClick={() => {
                                const s = confirmNav;
                                setConfirmNav(null);
                                router.visit(`${s.path}?sorot=${encodeURIComponent(s.target)}`);
                            }}
                        >
                            Pindah dan tunjukkan
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            {sorot && <SorotOverlay target={sorot.target} catatan={sorot.catatan} onClose={() => setSorot(null)} />}
        </>
    );
}
