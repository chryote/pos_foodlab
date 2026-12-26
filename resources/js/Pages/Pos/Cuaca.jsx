import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeftIcon, CloudRainIcon, SunIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { makeIdempotencyKey } from '@/lib/idempotency';
import ChangelogFab from '@/components/Pos/ChangelogFab';

function fmtTime(iso) {
    return new Date(iso).toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
    });
}

export default function Cuaca({ outlet, status, since, cutoffHour = 22 }) {
    const isHujan = status === 'hujan';
    const [processing, setProcessing] = useState(false);
    const idempotencyKeyRef = useRef(makeIdempotencyKey());

    useEffect(() => {
        idempotencyKeyRef.current = makeIdempotencyKey();
    }, [status, since]);

    function toggle() {
        if (processing) return;

        setProcessing(true);
        router.post(
            route('pos.cuaca.toggle'),
            { idempotency_key: idempotencyKeyRef.current },
            {
                preserveScroll: true,
                onSuccess: () => {
                    idempotencyKeyRef.current = makeIdempotencyKey();
                },
                onFinish: () => setProcessing(false),
            }
        );
    }

    const cutoffLabel = `${String(cutoffHour).padStart(2, '0')}.00 WIB`;

    return (
        <div className="flex min-h-screen flex-col bg-background">
            <header className="flex items-center justify-between border-b border-border bg-card px-6 py-4">
                <div>
                    <div className="font-semibold">{outlet.name}</div>
                    <div className="text-sm text-muted-foreground">Penghitung Hujan</div>
                </div>
                <Button variant="outline" onClick={() => router.visit(route('pos.home'))}>
                    <ArrowLeftIcon className="size-4" />
                    Kembali ke Transaksi
                </Button>
            </header>

            <div className="mx-auto flex w-full max-w-2xl flex-1 flex-col gap-5 p-6 pb-20">
                <Card className={isHujan ? 'border-sky-500/50 bg-sky-500/5' : ''}>
                    <CardContent className="flex flex-col gap-4 pt-4">
                        <div className="flex items-center gap-4">
                            <div
                                className={`flex size-14 shrink-0 items-center justify-center rounded-xl ${
                                    isHujan ? 'bg-sky-600 text-white' : 'bg-muted text-muted-foreground'
                                }`}
                            >
                                {isHujan ? <CloudRainIcon className="size-7" /> : <SunIcon className="size-7" />}
                            </div>
                            <div className="min-w-0 flex-1">
                                <div className="text-[13px] text-muted-foreground">Kondisi saat ini</div>
                                <div className="text-xl font-bold">{isHujan ? 'Sedang Hujan' : 'Normal'}</div>
                                {since && isHujan && (
                                    <div className="text-[13px] text-sky-700 dark:text-sky-300">
                                        Mulai pukul {fmtTime(since)}
                                    </div>
                                )}
                            </div>
                        </div>

                        <Button
                            size="lg"
                            disabled={processing}
                            className={isHujan ? 'w-full bg-amber-500 text-amber-950 hover:bg-amber-600' : 'w-full bg-sky-600 text-white hover:bg-sky-700'}
                            onClick={toggle}
                        >
                            {isHujan ? (
                                <>
                                    <SunIcon className="size-5" />
                                    Hujan Berhenti
                                </>
                            ) : (
                                <>
                                    <CloudRainIcon className="size-5" />
                                    Mulai Hujan
                                </>
                            )}
                        </Button>

                        <p className="text-[13px] leading-relaxed text-muted-foreground">
                            Tekan <strong>Mulai Hujan</strong> saat hujan turun, lalu tekan <strong>Hujan Berhenti</strong> setelah reda untuk mencatat satu periode hujan. Jika lupa diakhiri, sistem menutup otomatis pada pukul {cutoffLabel}.
                        </p>
                    </CardContent>
                </Card>
            </div>
            <ChangelogFab />
        </div>
    );
}
