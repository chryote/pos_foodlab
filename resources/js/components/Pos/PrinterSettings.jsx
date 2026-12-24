import { useEffect, useState } from 'react';
import { toast } from 'sonner';
import { BanknoteIcon, PrinterIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import {
    PRINTER_MODES,
    loadPrinterSettings,
    savePrinterSettings,
    printerSupport,
    pairPrinter,
    pairedPrinterName,
    restoreBluetoothPrinter,
    restoreUsbPrinter,
    printReceipt,
    openCashDrawer,
    sampleReceipt,
} from '@/lib/printer';
import StrukPaper from '@/components/Pos/StrukPaper';

/**
 * Pengaturan printer struk per perangkat: Pratinjau di layar (tanpa printer, bawaan masa review), Bluetooth, USB, atau
 * dialog cetak peramban (cadangan). Pilihan disimpan di perangkat ini; printer Bluetooth/USB harus dihubungkan sekali
 * lewat tombol di sini. `printerDefault` = pilihan awal dari server (config/pos.php) bagi perangkat yang belum memilih.
 */
export default function PrinterSettings({ open, onClose, outletName, outletAddress = null, printerDefault = 'preview', receiptFormat = null }) {
    const [settings, setSettings] = useState(loadPrinterSettings(printerDefault));
    const [sample, setSample] = useState(false);
    const [busy, setBusy] = useState(false);
    const [paired, setPaired] = useState(pairedPrinterName(settings.mode));
    const support = printerSupport();

    useEffect(() => {
        if (paired) return;
        if (settings.mode !== 'usb' && settings.mode !== 'bluetooth') return;
        let cancelled = false;
        const restore = settings.mode === 'bluetooth' ? restoreBluetoothPrinter : restoreUsbPrinter;
        restore().then((name) => {
            if (!cancelled && name) setPaired(name);
        });

        return () => {
            cancelled = true;
        };
    }, [settings.mode, paired]);

    function update(next) {
        const merged = { ...settings, ...next };
        setSettings(merged);
        savePrinterSettings(merged);
        setPaired(pairedPrinterName(merged.mode));
    }

    async function connect() {
        setBusy(true);
        try {
            const name = await pairPrinter(settings.mode);
            setPaired(name);
            toast.success(`Terhubung: ${name}`);
        } catch (e) {
            if (e?.name !== 'NotFoundError') toast.error(e?.message || 'Gagal menghubungkan printer.');
        } finally {
            setBusy(false);
        }
    }

    async function test() {
        if (settings.mode === 'preview') {
            setSample(true);

            return;
        }

        setBusy(true);
        try {
            await printReceipt(sampleReceipt(), outletName, settings, receiptFormat, outletAddress);
            toast.success('Uji cetak dikirim ke printer.');
        } catch (e) {
            setPaired(pairedPrinterName(settings.mode));
            if (e?.name !== 'NotFoundError') toast.error(e?.message || 'Uji cetak gagal.');
        } finally {
            setBusy(false);
        }
    }

    async function testDrawer() {
        setBusy(true);
        try {
            await openCashDrawer(settings);
            toast.success('Perintah buka laci dikirim ke printer.');
        } catch (e) {
            setPaired(pairedPrinterName(settings.mode));
            if (e?.name !== 'NotFoundError') toast.error(e?.message || 'Gagal membuka laci kas.');
        } finally {
            setBusy(false);
        }
    }

    const needsPairing = settings.mode === 'bluetooth' || settings.mode === 'usb';
    const unsupported = needsPairing && !support[settings.mode];
    const escPosMode = settings.mode === 'usb' || settings.mode === 'bluetooth';

    return (
        <>
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-md">
                <DialogHeader>
                    <DialogTitle>Pengaturan Printer</DialogTitle>
                    <DialogDescription>Berlaku untuk perangkat ini. Pilih cara mencetak struk.</DialogDescription>
                </DialogHeader>

                <div className="flex flex-col gap-2">
                    {Object.entries(PRINTER_MODES).map(([key, label]) => (
                        <button
                            key={key}
                            type="button"
                            onClick={() => update({ mode: key })}
                            className={`flex items-center justify-between rounded-lg border p-3 text-left text-sm ${settings.mode === key ? 'border-primary bg-primary/10' : 'border-border'}`}
                        >
                            <span className="font-medium">{label}</span>
                            {key !== 'browser' && !support[key] && <span className="text-[13px] text-destructive">tidak didukung peramban ini</span>}
                            {key === 'preview' && <span className="text-[13px] text-muted-foreground">bawaan selama printer belum ada</span>}
                            {key === 'bluetooth' && support[key] && <span className="text-[13px] text-muted-foreground">untuk printer thermal</span>}
                        </button>
                    ))}
                </div>

                <div className="flex items-center justify-between text-sm">
                    <span className="text-muted-foreground">Lebar kertas</span>
                    <div className="flex gap-2">
                        {[58, 80].map((w) => (
                            <Button key={w} size="sm" variant={settings.width === w ? 'default' : 'outline'} onClick={() => update({ width: w })}>
                                {w} mm
                            </Button>
                        ))}
                    </div>
                </div>

                {needsPairing && (
                    <div className="flex items-center justify-between rounded-lg bg-muted/50 p-3 text-sm">
                        <span>{paired ? `Terhubung: ${paired}` : 'Belum ada printer terhubung'}</span>
                        <Button size="sm" disabled={busy || unsupported} onClick={connect}>
                            {paired ? 'Ganti printer' : 'Hubungkan printer'}
                        </Button>
                    </div>
                )}

                {settings.mode !== 'preview' && (
                    <div className="flex flex-col gap-3 rounded-lg border border-border p-3 text-sm">
                        <div className="flex items-center justify-between gap-2">
                            <div className="flex items-center gap-2.5">
                                <Checkbox
                                    id="cash-drawer-auto"
                                    checked={settings.cashDrawer}
                                    onCheckedChange={(checked) => update({ cashDrawer: Boolean(checked) })}
                                />
                                <Label htmlFor="cash-drawer-auto" className="cursor-pointer leading-snug">
                                    Buka laci kas otomatis saat cetak struk tunai
                                </Label>
                            </div>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy || unsupported || (needsPairing && !paired)}
                                onClick={testDrawer}
                            >
                                <BanknoteIcon className="size-4" />
                                Buka Laci
                            </Button>
                        </div>

                        {escPosMode && settings.cashDrawer && (
                            <div className="flex items-center justify-between">
                                <span className="text-muted-foreground">Pin laci (RJ11)</span>
                                <div className="flex gap-2">
                                    {[
                                        [0, 'Pin 2 (Standar)'],
                                        [1, 'Pin 5'],
                                    ].map(([pin, label]) => (
                                        <Button
                                            key={pin}
                                            size="sm"
                                            variant={settings.drawerPin === pin ? 'default' : 'outline'}
                                            onClick={() => update({ drawerPin: pin })}
                                        >
                                            {label}
                                        </Button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {settings.mode === 'browser' && (
                            <p className="text-[13px] text-muted-foreground">
                                Tombol Buka Laci mencetak slip singkat agar driver printer USB membuka laci kas.
                            </p>
                        )}
                    </div>
                )}

                {unsupported && (
                    <p className="text-[13px] text-destructive">
                        Peramban ini tidak mendukung {PRINTER_MODES[settings.mode]}. Gunakan Chrome atau Edge, atau pilih mode lain.
                    </p>
                )}

                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Tutup
                    </Button>
                    <Button disabled={busy || unsupported || (needsPairing && !paired)} onClick={test}>
                        <PrinterIcon className="size-4" />
                        {settings.mode === 'preview' ? 'Lihat Contoh Struk' : 'Uji Cetak'}
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>

        <Dialog open={sample} onOpenChange={setSample}>
                <DialogContent data-testid="struk-contoh" className="max-h-[90vh] overflow-y-auto sm:max-w-md">
                    <DialogHeader>
                        <DialogTitle>Contoh Struk</DialogTitle>
                        <DialogDescription>Tampilan struk thermal {settings.width} mm (data contoh, bukan transaksi).</DialogDescription>
                    </DialogHeader>
                    <StrukPaper receipt={sampleReceipt()} outletName={outletName} outletAddress={outletAddress} width={settings.width} format={receiptFormat} />
                    <DialogFooter>
                        <Button onClick={() => setSample(false)}>Tutup</Button>
                    </DialogFooter>
                </DialogContent>
        </Dialog>
        </>
    );
}
