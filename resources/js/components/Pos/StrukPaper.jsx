import { receiptLines } from '@/lib/printer';

/**
 * Struk sebagai "kertas" di layar, memakai baris yang SAMA dengan hasil cetak (receiptLines): huruf lebar tetap,
 * 32 kolom untuk kertas 58 mm dan 48 kolom untuk 80 mm. Dipakai pratinjau saat belum ada printer.
 */
export default function StrukPaper({ receipt, outletName, width = 58 }) {
    const cols = width === 80 ? 48 : 32;
    const lines = receiptLines(receipt, outletName, cols);

    return (
        <div className="overflow-x-auto rounded-lg bg-muted/60 p-3">
            <div
                data-testid="struk-paper"
                className="mx-auto rounded-sm border border-border bg-white px-3 py-4 text-black shadow-md"
                style={{ width: `${cols + 4}ch`, maxWidth: '100%', fontFamily: "'Courier New', ui-monospace, monospace", fontSize: '13px', lineHeight: 1.35 }}
            >
                {lines.map((r, i) => (
                    <div
                        key={i}
                        style={{
                            textAlign: r.align ?? 'left',
                            fontWeight: r.bold ? 700 : 400,
                            fontSize: r.big ? '1.25em' : '1em',
                            whiteSpace: 'pre',
                            overflow: 'hidden',
                        }}
                    >
                        {r.text || ' '}
                    </div>
                ))}
            </div>
        </div>
    );
}
