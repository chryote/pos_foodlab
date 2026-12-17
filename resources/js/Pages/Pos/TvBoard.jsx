import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { CircleCheckIcon, CoffeeIcon, WifiOffIcon } from 'lucide-react';

const POLL_MS = 4000;           // antrian diperbarui tiap 4 detik
const OFFLINE_AFTER_MS = 20000; // tanpa pembaruan sukses selama ini = tampilkan peringatan koneksi
const FRESH_MS = 10000;         // nomor yang baru siap disorot selama ini
const MAX_SHOWN = 10;           // per kolom (5 baris x 2); sisanya diringkas "+N pesanan lagi" agar tetap muat di satu layar
const WAIT_WARN_MINUTES = 10;   // durasi tunggu berubah kuning (penanda visual, bukan SLA resmi)

// Palet "bar espresso": cokelat sangrai gelap, krim, kuning karamel (diproses), hijau segar (siap).
const C = {
    bg: '#1a110c',
    card: '#2b1d14',
    line: '#3d2a1d',
    text: '#fff7e8',
    muted: '#cdb99a',
    amber: '#f5a524',
    green: '#3fcf8e',
    crema: '#f4e6cc',
    ink: '#1a110c',
};

const BACKDROP = {
    background: `radial-gradient(1100px 560px at 88% -12%, rgba(245,165,36,0.14), transparent 62%), radial-gradient(900px 520px at -4% 112%, rgba(63,207,142,0.09), transparent 62%), ${C.bg}`,
};

const pad = (n) => '#' + String(n).padStart(3, '0');

function Brand({ name, children }) {
    return (
        <header className="mb-8 flex items-center justify-between">
            <div className="flex items-center gap-5">
                <span className="flex size-16 items-center justify-center rounded-2xl" style={{ background: C.amber, color: C.ink }}>
                    <CoffeeIcon className="size-9" strokeWidth={2.2} />
                </span>
                <div>
                    <div className="text-lg font-semibold uppercase tracking-[0.3em]" style={{ color: C.muted }}>Kopi Booth</div>
                    <div className="text-4xl font-extrabold leading-tight" style={{ color: C.text }}>{name}</div>
                </div>
            </div>
            {children}
        </header>
    );
}

/**
 * Daftar kartu dengan kepadatan otomatis agar SEMUA muat di satu layar TV tanpa menggulir:
 *  - sampai 3 pesanan : 1 kolom, kartu besar ('lg')
 *  - 4-6 pesanan      : 2 kolom, kartu sedang ('md')
 *  - lebih dari 6     : 2 kolom, kartu rapat ('sm'); maks 12, sisanya "+N pesanan lagi"
 */
function CardList({ items, children }) {
    const shown = items.slice(0, MAX_SHOWN);
    const rest = items.length - shown.length;
    const density = shown.length <= 3 ? 'lg' : shown.length <= 6 ? 'md' : 'sm';

    return (
        <>
            <div className={`grid ${density === 'lg' ? 'grid-cols-1 gap-4' : density === 'md' ? 'grid-cols-2 gap-4' : 'grid-cols-2 gap-3'}`}>{shown.map((o) => children(o, density))}</div>
            {rest > 0 && <div className="mt-3 text-2xl font-semibold" style={{ color: C.muted }}>+{rest} pesanan lagi</div>}
        </>
    );
}

function Empty({ children }) {
    return (
        <div className="flex items-center gap-4 rounded-3xl border border-dashed px-8 py-10 text-2xl" style={{ borderColor: C.line, color: C.muted }}>
            <CoffeeIcon className="size-8 shrink-0 opacity-60" />
            {children}
        </div>
    );
}

function OutletPicker({ outlets }) {
    return (
        <div className="flex min-h-screen flex-col items-center justify-center gap-8 p-10" style={{ ...BACKDROP, color: C.text }}>
            <span className="flex size-20 items-center justify-center rounded-3xl" style={{ background: C.amber, color: C.ink }}>
                <CoffeeIcon className="size-11" strokeWidth={2.2} />
            </span>
            <div className="text-lg font-semibold uppercase tracking-[0.3em]" style={{ color: C.muted }}>Kopi Booth &middot; Layar Antrian</div>
            <div className="text-5xl font-extrabold">Pilih outlet untuk layar ini</div>
            <div className="grid w-full max-w-4xl grid-cols-2 gap-4 md:grid-cols-3">
                {outlets.map((o) => (
                    <a
                        key={o.id}
                        href={route('pos.tv-board', { outlet: o.id })}
                        className="flex h-24 items-center justify-center rounded-2xl border text-2xl font-bold transition hover:brightness-125"
                        style={{ background: C.card, borderColor: C.line }}
                    >
                        {o.name}
                    </a>
                ))}
            </div>
            <p className="max-w-xl text-center text-lg" style={{ color: C.muted }}>
                Simpan alamat setelah memilih (berisi <code>?outlet=</code>) agar TV selalu membuka outlet yang sama.
            </p>
        </div>
    );
}

export default function TvBoard({ outlet, outlets = [], diproses, siap }) {
    const [now, setNow] = useState(Date.now());
    const [lastOk, setLastOk] = useState(Date.now());
    const [fresh, setFresh] = useState({});          // nomor siap yang baru muncul -> waktu muncul
    const seenSiap = useRef(null);

    // Jam & durasi tunggu bergerak tiap detik tanpa menunggu data baru.
    useEffect(() => {
        const t = setInterval(() => setNow(Date.now()), 1000);

        return () => clearInterval(t);
    }, []);

    // Ambil antrian terbaru secara berkala; catat pembaruan terakhir yang berhasil (untuk peringatan koneksi).
    useEffect(() => {
        if (!outlet) return undefined;

        const t = setInterval(() => {
            router.reload({ only: ['diproses', 'siap'], preserveScroll: true, onSuccess: () => setLastOk(Date.now()) });
        }, POLL_MS);

        return () => clearInterval(t);
    }, [outlet?.id]);

    // Sorot nomor yang baru berpindah ke "Siap diambil".
    useEffect(() => {
        const current = siap.map((o) => o.queueNo);

        if (seenSiap.current === null) {
            seenSiap.current = new Set(current);

            return;
        }

        const added = current.filter((n) => !seenSiap.current.has(n));
        seenSiap.current = new Set(current);

        if (added.length > 0) {
            setFresh((prev) => ({ ...prev, ...Object.fromEntries(added.map((n) => [n, Date.now()])) }));
        }
    }, [siap]);

    if (!outlet) return <OutletPicker outlets={outlets} />;

    const offline = now - lastOk > OFFLINE_AFTER_MS;
    const wait = (createdAt) => Math.max(0, Math.floor((now - new Date(createdAt).getTime()) / 60000));
    const clock = new Date(now).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' });
    const date = new Date(now).toLocaleDateString('id-ID', { weekday: 'long', day: 'numeric', month: 'long' });

    return (
        <div className="flex h-screen flex-col overflow-hidden p-10" style={{ ...BACKDROP, color: C.text }}>
            <Brand name={outlet.name}>
                <div className="flex items-center gap-6">
                    {offline && (
                        <span className="flex items-center gap-2 rounded-full bg-destructive px-5 py-2 text-xl font-semibold text-white">
                            <WifiOffIcon className="size-6" />
                            Koneksi terputus — data mungkin tidak terbaru
                        </span>
                    )}
                    <div className="text-right">
                        <div className="text-5xl font-extrabold tabular-nums leading-none">{clock}</div>
                        <div className="mt-1 text-lg capitalize" style={{ color: C.muted }}>{date}</div>
                    </div>
                </div>
            </Brand>

            <div className="grid min-h-0 flex-1 grid-cols-[2fr_3fr] gap-10 overflow-hidden">
                <section>
                    <h2 className="mb-5 flex items-center gap-3 text-3xl font-extrabold uppercase tracking-wider" style={{ color: C.amber }}>
                        <span className="size-3.5 animate-pulse rounded-full" style={{ background: C.amber }} />
                        Sedang dibuat
                    </h2>
                    {diproses.length === 0 && <Empty>Belum ada pesanan yang sedang dibuat.</Empty>}
                    <CardList items={diproses}>
                        {(o, d) => {
                            const w = wait(o.createdAt);
                            const late = w >= WAIT_WARN_MINUTES;
                            const big = { lg: 'text-[clamp(2.75rem,5vw,4.5rem)]', md: 'text-5xl', sm: 'text-4xl' }[d];

                            return (
                                <div key={o.queueNo} className={`rounded-3xl border ${d === 'lg' ? 'px-7 py-5' : d === 'md' ? 'px-5 py-4' : 'px-4 py-3'}`} style={{ background: C.card, borderColor: C.line }}>
                                    <div className="flex items-baseline justify-between gap-3">
                                        <div className={`${big} font-black leading-none tracking-tight tabular-nums`}>{pad(o.queueNo)}</div>
                                        <div className={`${d === 'sm' ? 'text-lg' : 'text-2xl'} tabular-nums ${late ? 'font-bold' : ''}`} style={{ color: late ? C.amber : C.muted }}>⏱ {w}{d === 'sm' ? ' mnt' : ' menit'}</div>
                                    </div>
                                    {o.items && <div className={`mt-2 leading-snug ${d === 'lg' ? 'line-clamp-2 text-xl' : 'line-clamp-1 text-lg'}`} style={{ color: C.muted }}>{o.items}</div>}
                                    <div className={`${d === 'sm' ? 'mt-2' : 'mt-4'} h-1.5 overflow-hidden rounded-full`} style={{ background: 'rgba(0,0,0,0.35)' }}>
                                        <div className="h-full rounded-full transition-all duration-1000" style={{ width: `${Math.min(100, (w / WAIT_WARN_MINUTES) * 100)}%`, background: C.amber }} />
                                    </div>
                                </div>
                            );
                        }}
                    </CardList>
                </section>

                <section>
                    <h2 className="mb-5 flex items-center gap-3 text-3xl font-extrabold uppercase tracking-wider" style={{ color: C.green }}>
                        <CircleCheckIcon className="size-8" />
                        Siap diambil
                    </h2>
                    {siap.length === 0 && <Empty>Belum ada pesanan yang siap diambil.</Empty>}
                    <CardList items={siap}>
                        {(o, d) => {
                            const isFresh = fresh[o.queueNo] && now - fresh[o.queueNo] < FRESH_MS;
                            const big = { lg: 'text-[clamp(3.5rem,7vw,6.5rem)]', md: 'text-[clamp(3rem,5vw,4.75rem)]', sm: 'text-5xl' }[d];

                            return (
                                <div
                                    key={o.queueNo}
                                    className={`relative overflow-hidden rounded-3xl pr-6 transition ${d === 'lg' ? 'py-6 pl-10' : d === 'md' ? 'py-4 pl-8' : 'py-3 pl-7'} ${isFresh ? 'animate-pulse ring-8' : ''}`}
                                    style={{ background: C.crema, color: C.ink, '--tw-ring-color': C.green }}
                                >
                                    <span className={`absolute inset-y-0 left-0 ${d === 'lg' ? 'w-4' : 'w-3'}`} style={{ background: C.green }} />
                                    <div className="flex items-center justify-between gap-3">
                                        <div className={`${big} font-black leading-none tracking-tight tabular-nums`}>{pad(o.queueNo)}</div>
                                        <span className={`flex items-center gap-2 rounded-full font-extrabold uppercase tracking-wide ${d === 'lg' ? 'px-5 py-2 text-xl' : 'px-3 py-1.5 text-base'}`} style={{ background: C.green, color: C.ink }}>
                                            <CircleCheckIcon className={d === 'lg' ? 'size-6' : 'size-5'} />
                                            {d === 'lg' ? 'Silakan diambil' : 'Siap'}
                                        </span>
                                    </div>
                                    {o.items && <div className={`mt-2 font-medium leading-snug ${d === 'lg' ? 'line-clamp-2 text-2xl' : 'line-clamp-1 text-lg'}`} style={{ color: '#5a4533' }}>{o.items}</div>}
                                </div>
                            );
                        }}
                    </CardList>
                </section>
            </div>

            <footer className="mt-8 flex items-center justify-between border-t pt-5 text-xl" style={{ borderColor: C.line, color: C.muted }}>
                <span>Nomor antrian tertera di struk Anda. Mohon tunggu hingga nomor Anda tampil di &ldquo;Siap diambil&rdquo;.</span>
                <span className="font-semibold" style={{ color: C.text }}>Terima kasih sudah memesan ☕</span>
            </footer>
        </div>
    );
}
