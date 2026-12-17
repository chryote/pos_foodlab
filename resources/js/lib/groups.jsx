import { CircleCheckIcon } from 'lucide-react';

/**
 * Kelompokkan daftar bahan per jenis (Kopi & premix, Susu & krimer, ...). `groupOf(item)` mengembalikan
 * `{ label, order }`; hasilnya berurutan menurut `order`, tiap kelompok mempertahankan urutan item aslinya.
 */
export function groupItems(items, groupOf) {
    const map = new Map();

    for (const item of items) {
        const g = groupOf(item) ?? { label: 'Lainnya', order: 99 };
        if (!map.has(g.label)) map.set(g.label, { label: g.label, order: g.order, items: [] });
        map.get(g.label).items.push(item);
    }

    return [...map.values()].sort((a, b) => a.order - b.order);
}

/** Judul kelompok dengan penghitung "terisi/total" (centang hijau bila lengkap). */
export function GroupHeading({ label, filled, total }) {
    const complete = total > 0 && filled === total;

    return (
        <div className="flex items-center justify-between pt-2">
            <h3 className="text-[15px] font-bold">{label}</h3>
            <span className={`flex items-center gap-1 text-[13px] font-semibold ${complete ? 'text-success' : 'text-muted-foreground'}`}>
                {complete && <CircleCheckIcon className="size-4" />}
                {filled}/{total} terisi
            </span>
        </div>
    );
}
