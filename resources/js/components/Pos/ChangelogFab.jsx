import { useEffect, useRef, useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import { LocateFixedIcon, SparklesIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import SorotOverlay from '@/components/Pos/SorotOverlay';

export const CHANGELOG_FAB_VISIBILITY_KEY = 'pos-changelog-fab-visible';
export const CHANGELOG_FAB_VISIBILITY_EVENT = 'pos-changelog-fab-visibility-change';

export function updateChangelogFabVisibility(visible) {
    localStorage.setItem(CHANGELOG_FAB_VISIBILITY_KEY, visible ? '1' : '0');
    window.dispatchEvent(new CustomEvent(CHANGELOG_FAB_VISIBILITY_EVENT, { detail: visible }));
}

const KIND = {
    fitur: ['Fitur baru', 'bg-sky-100 text-sky-900'],
    perbaikan: ['Perbaikan', 'bg-emerald-100 text-emerald-900'],
    perubahan: ['Perubahan', 'bg-amber-100 text-amber-900'],
};
const POSITION_KEY = 'pos-changelog-fab-position';
const EDGE_GAP = 8;

function boundPosition(x, y, width, height) {
    const maxX = Math.max(EDGE_GAP, window.innerWidth - width - EDGE_GAP);
    const maxY = Math.max(EDGE_GAP, window.innerHeight - height - EDGE_GAP);
    return {
        x: Math.min(maxX, Math.max(EDGE_GAP, x)),
        y: Math.min(maxY, Math.max(EDGE_GAP, y)),
    };
}

function snapPosition(x, y, width, height) {
    const { x: boundedX, y: boundedY } = boundPosition(x, y, width, height);
    const maxX = Math.max(EDGE_GAP, window.innerWidth - width - EDGE_GAP);
    const maxY = Math.max(EDGE_GAP, window.innerHeight - height - EDGE_GAP);
    const edges = [
        { edge: 'left', distance: boundedX - EDGE_GAP },
        { edge: 'right', distance: maxX - boundedX },
        { edge: 'top', distance: boundedY - EDGE_GAP },
        { edge: 'bottom', distance: maxY - boundedY },
    ];
    const nearestEdge = edges.reduce((nearest, current) => current.distance < nearest.distance ? current : nearest);

    return {
        x: nearestEdge.edge === 'left' ? EDGE_GAP : nearestEdge.edge === 'right' ? maxX : boundedX,
        y: nearestEdge.edge === 'top' ? EDGE_GAP : nearestEdge.edge === 'bottom' ? maxY : boundedY,
    };
}

/**
 * Tombol "Yang Baru" yang bisa dipindah ke tepi layar + panel daftar perubahan untuk klien. Data dari prop bersama
 * `changelog` (App\Support\Changelog, config/changelog.php); posisinya dan visibilitasnya disimpan di perangkat.
 * Disembunyikan bila daftar kosong. `lifted` mengatur posisi awal di halaman dengan bilah aksi bawah.
 *
 * Entri ber-`sorot` punya tombol "Tunjukkan": halaman tujuan dibuka (bila belum di sana) lalu elemen ber-atribut
 * data-sorot disorot (SorotOverlay). Perpindahan lewat `?sorot=<target>`, dibaca di halaman tujuan lalu dibuang dari URL.
 * Keranjang Transaksi hanya ada di memori halaman, jadi pindah halaman saat keranjang terisi meminta konfirmasi
 * (Transaksi mengisi window.__posCartCount).
 */
export default function ChangelogFab({ lifted = false }) {
    const entries = usePage().props.changelog ?? [];
    const [open, setOpen] = useState(false);
    const [visible, setVisible] = useState(true);
    const [position, setPosition] = useState(null);
    const [sorot, setSorot] = useState(null);        // { target, catatan } sedang disorot
    const [confirmNav, setConfirmNav] = useState(null);   // entri.sorot yang menunggu konfirmasi pindah halaman
    const fabRef = useRef(null);
    const dragRef = useRef(null);
    const draggedRef = useRef(false);

    useEffect(() => {
        setVisible(localStorage.getItem(CHANGELOG_FAB_VISIBILITY_KEY) !== '0');
        const handleVisibilityChange = (event) => setVisible(event.detail);
        window.addEventListener(CHANGELOG_FAB_VISIBILITY_EVENT, handleVisibilityChange);

        return () => window.removeEventListener(CHANGELOG_FAB_VISIBILITY_EVENT, handleVisibilityChange);
    }, []);

    useEffect(() => {
        const measureAndPlace = (savedPosition) => {
            const rect = fabRef.current?.getBoundingClientRect();
            const width = rect?.width ?? 146;
            const height = rect?.height ?? 48;
            const startX = savedPosition?.x ?? EDGE_GAP;
            const startY = savedPosition?.y ?? window.innerHeight - height - EDGE_GAP - (lifted ? 88 : 0);
            const nextPosition = snapPosition(startX, startY, width, height);

            setPosition(nextPosition);

            return nextPosition;
        };
        const savedValue = localStorage.getItem(POSITION_KEY);
        let savedPosition = null;
        if (savedValue) {
            try {
                const parsed = JSON.parse(savedValue);
                if (Number.isFinite(parsed?.x) && Number.isFinite(parsed?.y)) {
                    savedPosition = parsed;
                }
            } catch (error) {
                console.error('Gagal membaca posisi tombol Yang Baru yang tersimpan.', error);
            }
        }

        measureAndPlace(savedPosition);
        const handleResize = () => {
            const rect = fabRef.current?.getBoundingClientRect();
            const width = rect?.width ?? 146;
            const height = rect?.height ?? 48;
            setPosition((current) => {
                if (!current) return current;
                const nextPosition = snapPosition(current.x, current.y, width, height);
                localStorage.setItem(POSITION_KEY, JSON.stringify(nextPosition));

                return nextPosition;
            });
        };
        window.addEventListener('resize', handleResize);

        return () => window.removeEventListener('resize', handleResize);
    }, [lifted]);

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

    if (entries.length === 0 || !visible) return null;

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

    function startDrag(event) {
        if (event.button !== 0) return;

        draggedRef.current = false;
        const rect = event.currentTarget.getBoundingClientRect();
        dragRef.current = {
            pointerId: event.pointerId,
            offsetX: event.clientX - rect.left,
            offsetY: event.clientY - rect.top,
            startX: event.clientX,
            startY: event.clientY,
            width: rect.width,
            height: rect.height,
            moved: false,
        };
        event.currentTarget.setPointerCapture(event.pointerId);
    }

    function moveDrag(event) {
        const drag = dragRef.current;
        if (!drag || drag.pointerId !== event.pointerId) return;

        if (Math.abs(event.clientX - drag.startX) > 3 || Math.abs(event.clientY - drag.startY) > 3) {
            drag.moved = true;
        }
        setPosition(boundPosition(event.clientX - drag.offsetX, event.clientY - drag.offsetY, drag.width, drag.height));
    }

    function endDrag(event) {
        const drag = dragRef.current;
        if (!drag || drag.pointerId !== event.pointerId) return;

        draggedRef.current = drag.moved ? Date.now() + 500 : 0;
        if (drag.moved) {
            const rect = fabRef.current?.getBoundingClientRect();
            const nextPosition = snapPosition(
                event.clientX - drag.offsetX,
                event.clientY - drag.offsetY,
                rect?.width ?? drag.width,
                rect?.height ?? drag.height
            );
            setPosition(nextPosition);
            localStorage.setItem(POSITION_KEY, JSON.stringify(nextPosition));
        }
        dragRef.current = null;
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
                ref={fabRef}
                type="button"
                data-testid="changelog-fab"
                data-sorot="tombol-yang-baru"
                aria-label="Yang Baru: daftar perubahan aplikasi"
                onPointerDown={startDrag}
                onPointerMove={moveDrag}
                onPointerUp={endDrag}
                onPointerCancel={endDrag}
                onClick={() => {
                    if (draggedRef.current && Date.now() < draggedRef.current) {
                        draggedRef.current = 0;

                        return;
                    }
                    draggedRef.current = 0;
                    setOpen(true);
                }}
                style={{
                    left: position ? `${position.x}px` : `${EDGE_GAP}px`,
                    top: position ? `${position.y}px` : undefined,
                    bottom: position ? undefined : lifted ? '6rem' : `${EDGE_GAP}px`,
                    transition: dragRef.current
                        ? 'left 80ms ease-out, top 80ms ease-out, transform 150ms ease-out'
                        : 'left 240ms cubic-bezier(0.2, 0.8, 0.2, 1), top 240ms cubic-bezier(0.2, 0.8, 0.2, 1), transform 150ms ease-out',
                    touchAction: 'none',
                }}
                className="fixed z-40 flex h-12 items-center gap-2 rounded-full bg-primary px-4 text-[15px] font-medium text-primary-foreground shadow-lg ring-2 ring-background transition-transform active:scale-95"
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
