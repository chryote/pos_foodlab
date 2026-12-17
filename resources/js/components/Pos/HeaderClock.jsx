import { useEffect, useState } from 'react';

const TZ = 'Asia/Jakarta';
const fmtDateLong = new Intl.DateTimeFormat('id-ID', { timeZone: TZ, weekday: 'long', day: 'numeric', month: 'short', year: 'numeric' });
const fmtDateShort = new Intl.DateTimeFormat('id-ID', { timeZone: TZ, weekday: 'short', day: 'numeric', month: 'short' });
const fmtTime = new Intl.DateTimeFormat('id-ID', { timeZone: TZ, hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false });

/**
 * Hari, tanggal, dan jam (WIB) di header kasir — format yang sama dengan dasbor admin.
 * Disinkronkan ke waktu SERVER saat halaman dimuat (bukan jam tablet), supaya sama dengan waktu di database/log.
 * Tanggal diringkas di layar sempit agar header tidak turun ke baris kedua.
 */
export default function HeaderClock({ serverNow }) {
    const [offset] = useState(() => (serverNow ? serverNow - Date.now() : 0));
    const [now, setNow] = useState(() => new Date(Date.now() + offset));

    useEffect(() => {
        const t = setInterval(() => setNow(new Date(Date.now() + offset)), 1000);

        return () => clearInterval(t);
    }, [offset]);

    return (
        <div className="flex shrink-0 flex-col items-end px-1 leading-tight" title="Waktu server (WIB)">
            <span className="hidden text-xs text-muted-foreground xl:inline">{fmtDateLong.format(now)}</span>
            <span className="text-xs text-muted-foreground xl:hidden">{fmtDateShort.format(now)}</span>
            <span className="text-base font-semibold tabular-nums">{fmtTime.format(now)} WIB</span>
        </div>
    );
}
