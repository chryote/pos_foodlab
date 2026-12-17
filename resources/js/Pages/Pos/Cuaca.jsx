import { useState } from 'react';
import { router } from '@inertiajs/react';
import { toast } from 'sonner';
import { ArrowLeftIcon, CloudRainIcon, SunIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import ChangelogFab from '@/components/Pos/ChangelogFab';

export default function Cuaca({ outlet, status, since }) {
    const isHujan = status === 'hujan';
    const [showMotivation, setShowMotivation] = useState(false);

    // Mulai hujan: kondisi langsung tercatat, pesan semangat tampil sebentar, lalu kasir otomatis kembali ke halaman Transaksi.
    function toggle() {
        if (!isHujan) {
            setShowMotivation(true);
            router.post(route('pos.cuaca.toggle'), {}, {
                preserveScroll: true,
                onSuccess: () => setTimeout(() => router.visit(route('pos.home')), 1800),
                onError: () => setShowMotivation(false),
            });
        } else {
            router.post(route('pos.cuaca.toggle'), {}, {
                onSuccess: () => toast.success('Kondisi kembali normal'),
            });
        }
    }

    return (
        <div className="flex min-h-screen flex-col bg-background">
            {showMotivation && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40" role="status" aria-label="Pesan semangat">
                    <div className="flex flex-col items-center gap-3 rounded-2xl bg-card px-10 py-9 text-center shadow-lg">
                        <div className="text-4xl">☔</div>
                        <div className="text-lg font-semibold">Tetap semangat!</div>
                    </div>
                </div>
            )}
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Input Kondisi Cuaca</div>
                </div>
                <Button variant="outline" onClick={() => router.visit(route('pos.home'))}>
                    <ArrowLeftIcon className="size-4" />
                    Kembali ke Transaksi
                </Button>
            </header>
            <div className="mx-auto flex w-full max-w-lg flex-1 flex-col justify-center gap-5 p-6">
                <Card>
                    <CardContent className="flex items-center gap-4 pt-4">
                        <div className="flex size-14 items-center justify-center rounded-xl bg-muted">
                            {isHujan ? (
                                <CloudRainIcon className="size-6 text-muted-foreground" />
                            ) : (
                                <SunIcon className="size-6 text-muted-foreground" />
                            )}
                        </div>
                        <div className="flex-1">
                            <div className="text-[13px] text-muted-foreground">Kondisi saat ini</div>
                            <div className="text-lg font-bold">{isHujan ? 'Hujan' : 'Normal'}</div>
                        </div>
                        {since && (
                            <div className="text-right">
                                <div className="text-[13px] text-muted-foreground">Sejak</div>
                                <div className="text-sm font-semibold">
                                    {new Date(since).toLocaleTimeString('id-ID', {
                                        hour: '2-digit',
                                        minute: '2-digit',
                                    })}
                                </div>
                            </div>
                        )}
                    </CardContent>
                </Card>
                <Card>
                    <CardContent className="flex flex-col items-center gap-4 pt-4 text-center">
                        <p className="text-sm text-muted-foreground">
                            Hanya satu kondisi yang perlu ditandai: apakah sedang hujan atau tidak. Waktu
                            perubahan tercatat otomatis.
                        </p>
                        <Button className="w-full" onClick={toggle}>
                            {isHujan ? (
                                'Hujan Berhenti'
                            ) : (
                                <>
                                    <CloudRainIcon className="size-4" />
                                    Mulai Hujan
                                </>
                            )}
                        </Button>
                    </CardContent>
                </Card>
                <p className="text-center text-[13px] text-muted-foreground">
                    Riwayat lengkap perubahan kondisi cuaca hanya dapat dilihat di Dashboard Pusat, tidak
                    ditampilkan di outlet.
                </p>
            </div>
            <ChangelogFab />
        </div>
    );
}
