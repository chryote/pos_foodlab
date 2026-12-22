import { receiptLines } from '@/lib/printer';

/**
 * Struk sebagai "kertas" di layar, memakai baris yang SAMA dengan hasil cetak (receiptLines): huruf lebar tetap,
 * 32 kolom untuk kertas 58 mm dan 48 kolom untuk 80 mm. Dipakai pratinjau saat belum ada printer.
 */
export default function StrukPaper({ receipt, outletName, width = 58, format = null }) {
    const cols = width === 80 ? 48 : 32;
    const lines = receiptLines(receipt, outletName, cols, format);

    return (
        <div className="overflow-x-auto rounded-lg bg-muted/60 p-3">
            <div
                data-testid="struk-paper"
                className="mx-auto rounded-sm border border-border bg-white px-3 py-4 text-black shadow-md"
                style={{ width: `${cols + 4}ch`, maxWidth: '100%', fontFamily: "'Courier New', ui-monospace, monospace", fontSize: '13px', lineHeight: 1.35 }}
            >
                {format?.headerImageUrl && (
                    <div className="mb-2 flex justify-center">
                        <img
                            src={format.headerImageUrl}
                            alt="Header nota"
                            data-testid="struk-header-image"
                            className="max-h-16 max-w-full object-contain"
                        />
                    </div>
                )}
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
                        {r.text || '\u00a0'}
                    </div>
                ))}
                {format?.qrisImageUrl && (
                    <div className="mt-3 flex justify-center">
                        <img
                            src={format.qrisImageUrl}
                            alt="QRIS"
                            data-testid="struk-qris-image"
                            className="max-h-40 max-w-[80%] object-contain"
                        />
                    </div>
                )}
            </div>
        </div>
    );
}
