import { useState } from 'react';
import { router } from '@inertiajs/react';
import { ArrowLeftIcon, ClockIcon, CloudRainIcon, SunIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import ChangelogFab from '@/components/Pos/ChangelogFab';

function fmtTime(iso) {
    return new Date(iso).toLocaleTimeString('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
    });
}

export default function Cuaca({ outlet, status, since, cutoffHour = 22, todaySummary, dailySummaries = [] }) {
    const isHujan = status === 'hujan';
    const [processing, setProcessing] = useState(false);

    function toggle() {
        if (processing) return;

        setProcessing(true);
        router.post(
            route('pos.cuaca.toggle'),
            {},
            {
                preserveScroll: true,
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

            <div className="mx-auto flex w-full max-w-6xl flex-1 flex-col gap-5 p-6 pb-20 lg:grid lg:grid-cols-[minmax(0,25rem)_minmax(0,1fr)] lg:items-start">
                <div className="flex flex-col gap-4">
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

                    {todaySummary && (
                        <Card>
                            <CardContent className="flex flex-col gap-3 pt-4">
                                <div className="flex items-center justify-between gap-2">
                                    <div>
                                        <div className="text-[13px] text-muted-foreground">Total Hujan Hari Ini</div>
                                        <div className="text-2xl font-bold tabular-nums">{todaySummary.totalLabel}</div>
                                    </div>
                                    <div className="flex items-center gap-1.5 rounded-full bg-muted px-3 py-1 text-xs font-semibold text-muted-foreground">
                                        <ClockIcon className="size-3.5" />
                                        {todaySummary.periodCount} periode
                                    </div>
                                </div>
                                {todaySummary.periods.length > 0 ? (
                                    <div className="flex flex-col gap-1.5 border-t border-border pt-3">
                                        {todaySummary.periods.map((p, idx) => (
                                            <div key={idx} className="flex items-center justify-between gap-2 text-sm">
                                                <div className="flex flex-wrap items-center gap-1.5 font-medium">
                                                    <span>{p.label}</span>
                                                    {p.isAutoCutoff && (
                                                        <span className="rounded-full bg-amber-500/15 px-2 py-0.5 text-[11px] font-semibold text-amber-700 dark:text-amber-300">
                                                            Cutoff {String(cutoffHour).padStart(2, '0')}.00
                                                        </span>
                                                    )}
                                                </div>
                                                <span className="shrink-0 text-[13px] text-muted-foreground tabular-nums">
                                                    {p.isOngoing ? 'Berlangsung' : p.durationLabel}
                                                </span>
                                            </div>
                                        ))}
                                    </div>
                                ) : (
                                    <p className="border-t border-border pt-3 text-sm text-muted-foreground">
                                        Belum ada kejadian hujan tercatat hari ini.
                                    </p>
                                )}
                            </CardContent>
                        </Card>
                    )}
                </div>

                <section className="flex flex-col gap-3">
                    <div>
                        <h2 className="text-base font-semibold">Ringkasan Hujan Per Hari</h2>
                        <p className="text-[13px] text-muted-foreground">Catatan periode hujan dan total durasi per hari di {outlet.name}.</p>
                    </div>

                    <div className="flex flex-col gap-3">
                        {dailySummaries.map((day) => (
                            <Card key={day.date}>
                                <CardContent className="flex flex-col gap-2.5 pt-4">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div className="flex items-center gap-2">
                                            <span className="text-[15px] font-semibold">{day.dateLabel}</span>
                                            {day.isToday && (
                                                <span className="rounded-full bg-primary/10 px-2 py-0.5 text-xs font-semibold text-primary">
                                                    Hari ini
                                                </span>
                                            )}
                                        </div>
                                        <div className="rounded-full bg-sky-500/10 px-3 py-1 text-xs font-semibold text-sky-800 tabular-nums dark:text-sky-200">
                                            Total: {day.totalLabel}
                                        </div>
                                    </div>

                                    {day.periods.length === 0 ? (
                                        <p className="text-sm text-muted-foreground">Tidak ada hujan tercatat.</p>
                                    ) : (
                                        <div className="flex flex-col gap-1.5 border-t border-border pt-2.5">
                                            {day.periods.map((p, idx) => (
                                                <div key={idx} className="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/40 px-3 py-2 text-sm">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <CloudRainIcon className="size-4 text-sky-600" />
                                                        <span className="font-medium">{p.label}</span>
                                                        {p.isAutoCutoff && (
                                                            <span className="rounded-full bg-amber-500/15 px-2 py-0.5 text-[11px] font-semibold text-amber-700 dark:text-amber-300">
                                                                Cutoff {String(cutoffHour).padStart(2, '0')}.00
                                                            </span>
                                                        )}
                                                    </div>
                                                    <span className="text-[13px] font-medium text-muted-foreground tabular-nums">
                                                        {p.isOngoing ? `${p.durationLabel} (berlangsung)` : p.durationLabel}
                                                    </span>
                                                </div>
                                            ))}
                                        </div>
                                    )}
                                </CardContent>
                            </Card>
                        ))}
                    </div>
                </section>
            </div>
            <ChangelogFab />
        </div>
    );
}
