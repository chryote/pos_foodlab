import { useState } from 'react';
import { useForm, router, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, CheckCircle2Icon, EyeIcon, EyeOffIcon, LogOutIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import FaceCapture from '@/components/Pos/FaceCapture';

function goBack() {
    router.post(route('pos.login.back'));
}

function restart() {
    router.post(route('pos.login.restart'));
}

function fmtClock(iso) {
    return iso
        ? new Date(iso).toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })
        : '';
}

function CredentialStep({ errors }) {
    const { data, setData, post, processing } = useForm({ username: '', password: '' });
    const [showPassword, setShowPassword] = useState(false);

    function submit(e) {
        e.preventDefault();
        post(route('pos.login.credential'));
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-5">
            <div className="text-center">
                <h2 className="text-lg font-semibold">Masuk</h2>
                <p className="text-sm text-muted-foreground">
                    Masukkan username &amp; password outlet
                </p>
            </div>
            <div className="flex flex-col gap-2">
                <Label htmlFor="username">Username Outlet</Label>
                <Input
                    id="username"
                    value={data.username}
                    onChange={(e) => setData('username', e.target.value)}
                    autoComplete="username"
                    autoFocus
                />
            </div>
            <div className="flex flex-col gap-2">
                <Label htmlFor="password">Password</Label>
                <div className="relative">
                    <Input
                        id="password"
                        type={showPassword ? 'text' : 'password'}
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                        className="pr-10"
                    />
                    <button
                        type="button"
                        onClick={() => setShowPassword((v) => !v)}
                        className="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-muted-foreground hover:text-foreground"
                        aria-label={showPassword ? 'Sembunyikan password' : 'Tampilkan password'}
                    >
                        {showPassword ? <EyeOffIcon className="size-4" /> : <EyeIcon className="size-4" />}
                    </button>
                </div>
                {errors.password && <p className="text-sm text-destructive">{errors.password}</p>}
            </div>
            <Button type="submit" disabled={processing} className="mt-1">
                Masuk
            </Button>
        </form>
    );
}

function OutletPinStep({ outlet, errors }) {
    const { data, setData, post, processing } = useForm({ pin: '' });
    const [showPin, setShowPin] = useState(false);

    function submit(e) {
        e.preventDefault();
        post(route('pos.login.pin'));
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-5">
            <button
                type="button"
                onClick={restart}
                className="self-start text-sm text-muted-foreground hover:text-foreground"
            >
                &larr; Ulangi
            </button>
            <div className="text-center">
                <h2 className="text-lg font-semibold">PIN Outlet</h2>
                <p className="text-sm text-muted-foreground">
                    Masukkan PIN 6 digit untuk outlet <span className="font-medium text-foreground">{outlet.name}</span>.
                </p>
            </div>
            <div className="flex flex-col gap-2">
                <Label htmlFor="pin">PIN Outlet (6 Digit)</Label>
                <div className="relative">
                    <Input
                        id="pin"
                        type={showPin ? 'text' : 'password'}
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        maxLength={6}
                        pattern="[0-9]*"
                        placeholder="••••••"
                        value={data.pin}
                        onChange={(e) => setData('pin', e.target.value.replace(/\D/g, '').slice(0, 6))}
                        className="pr-10 text-center font-mono text-2xl tracking-[0.4em]"
                        autoFocus
                    />
                    <button
                        type="button"
                        onClick={() => setShowPin((v) => !v)}
                        className="absolute inset-y-0 right-0 flex w-10 items-center justify-center text-muted-foreground hover:text-foreground"
                        aria-label={showPin ? 'Sembunyikan PIN' : 'Tampilkan PIN'}
                    >
                        {showPin ? <EyeOffIcon className="size-4" /> : <EyeIcon className="size-4" />}
                    </button>
                </div>
                {errors.pin && <p className="text-sm text-destructive">{errors.pin}</p>}
            </div>
            <Button type="submit" disabled={processing || data.pin.length !== 6} className="mt-1">
                Verifikasi PIN Outlet
            </Button>
        </form>
    );
}

function FaceAttendanceStep({ staff, checkedInStaff, errors }) {
    const [selectedId, setSelectedId] = useState(null);
    const [processing, setProcessing] = useState(false);

    const selectedStaff = staff.find((s) => s.id === selectedId) ?? null;

    function handleCapture(photo) {
        if (!selectedStaff) return;
        setProcessing(true);
        router.post(
            route('pos.login.face'),
            { user_id: selectedStaff.id, photo },
            {
                forceFormData: true,
                onSuccess: () => setSelectedId(null),
                onFinish: () => setProcessing(false),
            }
        );
    }

    function handleBypassCheckIn() {
        if (!selectedStaff) return;
        setProcessing(true);
        router.post(
            route('pos.login.face'),
            { user_id: selectedStaff.id },
            {
                onSuccess: () => setSelectedId(null),
                onFinish: () => setProcessing(false),
            }
        );
    }

    function finishAttendance() {
        setProcessing(true);
        router.post(
            route('pos.login.attendance-done'),
            {},
            { onFinish: () => setProcessing(false) }
        );
    }

    return (
        <div className="flex flex-col gap-5">
            <div className="flex items-center justify-between">
                <button
                    type="button"
                    onClick={restart}
                    className="text-sm text-muted-foreground hover:text-foreground"
                >
                    &larr; Ganti Outlet
                </button>
                <span className="rounded-full bg-muted px-3 py-1 text-xs font-medium text-muted-foreground">
                    Hadir shift ini: {checkedInStaff.length} orang
                </span>
            </div>

            <div>
                <h2 className="text-lg font-semibold">Absensi Wajah Shift</h2>
                <p className="text-sm text-muted-foreground">
                    Ketuk setiap karyawan yang bertugas pada shift ini untuk mengambil foto check-in, lalu lanjut pilih Kasir.
                </p>
            </div>

            <div className="grid auto-rows-fr grid-cols-2 gap-4 sm:grid-cols-3">
                {staff.map((person) => {
                    const isSelected = selectedId === person.id;

                    return (
                        <button
                            key={person.id}
                            type="button"
                            disabled={processing}
                            onClick={() => setSelectedId(isSelected ? null : person.id)}
                            className={`flex min-h-36 flex-col items-center justify-center gap-2.5 rounded-2xl border px-3 py-5 transition active:scale-[0.98] disabled:opacity-50 ${
                                isSelected
                                    ? 'border-primary bg-primary/5 ring-2 ring-primary'
                                    : person.checkedIn
                                      ? 'border-emerald-500 bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-950 dark:hover:bg-emerald-900'
                                      : 'border-border bg-card hover:bg-muted'
                            }`}
                        >
                            <div className={`flex size-12 items-center justify-center rounded-full text-base font-bold ${
                                person.checkedIn
                                    ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100'
                                    : 'bg-muted text-muted-foreground'
                            }`}>
                                {person.name.charAt(0)}
                            </div>
                            <div className="line-clamp-2 text-balance text-center text-sm font-medium leading-snug">
                                {person.name}
                            </div>
                            <div className="flex flex-wrap items-center justify-center gap-1">
                                <span className="rounded-full bg-muted px-2.5 py-0.5 text-[11px] font-medium text-muted-foreground">
                                    {person.outletRoleLabel}
                                </span>
                                {person.shiftLabel && (
                                    <span className="rounded-full bg-sky-100 px-2.5 py-0.5 text-[11px] font-semibold text-sky-900 dark:bg-sky-900/50 dark:text-sky-100">
                                        {person.shiftLabel}
                                    </span>
                                )}
                            </div>
                            {person.checkedIn && (
                                <span className="rounded-full bg-emerald-600 px-2.5 py-0.5 text-xs font-semibold text-white">
                                    Hadir {fmtClock(person.checkedInAt)}
                                </span>
                            )}
                        </button>
                    );
                })}
            </div>

            {selectedStaff && (
                <div className="flex flex-col items-center gap-3 rounded-xl border border-border bg-muted/30 p-4 text-center">
                    <div className="text-sm font-medium">
                        Foto Absensi untuk <span className="font-semibold">{selectedStaff.name}</span>
                    </div>
                    <FaceCapture
                        key={selectedStaff.id}
                        onCapture={handleCapture}
                        buttonLabel={`Ambil Foto ${selectedStaff.name}`}
                        disabled={processing}
                    />
                    {selectedStaff.canBypassFace && (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            disabled={processing}
                            onClick={handleBypassCheckIn}
                        >
                            Lewati Kamera (Akun Uji)
                        </Button>
                    )}
                </div>
            )}

            {(errors.user_id || errors.photo) && (
                <p className="text-sm text-destructive">{errors.user_id || errors.photo}</p>
            )}

            <Button
                type="button"
                disabled={processing || checkedInStaff.length === 0}
                onClick={finishAttendance}
                className="w-full"
            >
                Lanjut Set Kasir ({checkedInStaff.length} Karyawan Hadir)
            </Button>
        </div>
    );
}

function AssignKasirStep({ checkedInStaff, resumeShiftStaff = [], resumeShiftKasirId, errors }) {
    const candidates = resumeShiftStaff.length > 0 ? resumeShiftStaff : checkedInStaff;
    const selectableStaff = candidates.filter((person) => person.canSelectKasir ?? person.checkedIn);
    const [kasirId, setKasirId] = useState(() => {
        const preferredId = resumeShiftKasirId ?? checkedInStaff[0]?.id;

        return selectableStaff.some((person) => person.id === preferredId)
            ? preferredId
            : selectableStaff[0]?.id ?? null;
    });
    const [processing, setProcessing] = useState(false);
    const isResumingShift = resumeShiftStaff.length > 0;

    function submit() {
        if (!kasirId) return;
        setProcessing(true);
        router.post(
            route('pos.login.kasir'),
            { kasir_id: kasirId },
            { onFinish: () => setProcessing(false) }
        );
    }

    return (
        <div className="flex flex-col gap-5">
            <button
                type="button"
                onClick={goBack}
                className="self-start text-sm text-muted-foreground hover:text-foreground"
            >
                &larr; Tambah / Ulangi Absensi
            </button>

            <div>
                <h2 className="text-lg font-semibold">{isResumingShift ? 'Lanjutkan Shift Berjalan' : 'Set Kasir Shift'}</h2>
                <p className="text-sm text-muted-foreground">
                    {isResumingShift
                        ? 'Pilih Kasir untuk melanjutkan shift. Karyawan yang belum presensi atau sudah Pulang tetap ditampilkan tetapi tidak dapat dipilih.'
                        : <>Pilih 1 karyawan sebagai <span className="font-medium text-foreground">Kasir</span>. Karyawan lain yang sudah absensi bertugas sebagai <span className="font-medium text-foreground">Barista</span>.</>}
                </p>
            </div>

            <div className="grid auto-rows-fr grid-cols-2 gap-4 sm:grid-cols-3">
                {candidates.map((person) => {
                    const isKasir = kasirId === person.id;
                    const isSelectable = person.canSelectKasir ?? person.checkedIn;
                    const statusLabel = person.checkedOut
                        ? 'Pulang'
                        : !person.checkedIn
                          ? 'Belum presensi'
                          : isKasir
                            ? 'Kasir'
                            : 'Barista';

                    return (
                        <button
                            key={person.id}
                            type="button"
                            disabled={processing || !isSelectable}
                            onClick={() => setKasirId(person.id)}
                            aria-pressed={isKasir}
                            className={`flex min-h-36 flex-col items-center justify-center gap-2.5 rounded-2xl border px-3 py-5 transition active:scale-[0.98] disabled:opacity-50 ${
                                isKasir
                                    ? 'border-primary bg-primary/5 ring-2 ring-primary'
                                    : 'border-border bg-card hover:bg-muted'
                            }`}
                        >
                            <div className={`flex size-12 items-center justify-center rounded-full text-base font-bold ${
                                isKasir
                                    ? 'bg-primary text-primary-foreground'
                                    : 'bg-muted text-muted-foreground'
                            }`}>
                                {person.name.charAt(0)}
                            </div>
                            <div className="line-clamp-2 text-balance text-center text-sm font-medium leading-snug">
                                {person.name}
                            </div>
                            <div className="flex flex-wrap items-center justify-center gap-1">
                                <span className={`rounded-full px-2.5 py-0.5 text-xs font-semibold ${
                                    isKasir
                                        ? 'bg-primary text-primary-foreground'
                                        : person.checkedOut || !person.checkedIn
                                          ? 'bg-muted text-muted-foreground'
                                          : 'bg-amber-100 text-amber-900 dark:bg-amber-900/50 dark:text-amber-100'
                                }`}>
                                    {statusLabel}
                                </span>
                                {person.shiftLabel && (
                                    <span className="rounded-full bg-sky-100 px-2 py-0.5 text-[11px] font-semibold text-sky-900 dark:bg-sky-900/50 dark:text-sky-100">
                                        {person.shiftLabel}
                                    </span>
                                )}
                            </div>
                        </button>
                    );
                })}
            </div>

            {errors.kasir_id && <p className="text-sm text-destructive">{errors.kasir_id}</p>}

            <Button type="button" disabled={processing || !kasirId} onClick={submit} className="w-full">
                Masuk sebagai Kasir
            </Button>
        </div>
    );
}

function ChecklistStep({ errors, selectedKasir, baristas = [], checklistItems = [] }) {
    const { props } = usePage();
    const [checked, setChecked] = useState({});
    const [processing, setProcessing] = useState(false);
    const [showMotivation, setShowMotivation] = useState(false);

    const allDone = checklistItems.every((it) => checked[it.id]);

    function toggle(id) {
        setChecked((prev) => ({ ...prev, [id]: !prev[id] }));
    }

    function submitToServer() {
        setProcessing(true);
        router.post(
            route('pos.login.checklist'),
            { items: Object.keys(checked).filter((k) => checked[k]) },
            { onFinish: () => setProcessing(false) }
        );
    }

    function confirmAllReady() {
        setShowMotivation(true);
        setTimeout(submitToServer, 1750);
    }

    function greetingMessage() {
        const hour = new Date().getHours();
        if (hour < 12) return 'Selamat pagi';
        if (hour < 15) return 'Selamat siang';
        if (hour < 18) return 'Selamat sore';
        return 'Selamat malam';
    }

    return (
        <div className="relative flex flex-col gap-4">
            {showMotivation && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
                    <div className="flex flex-col items-center gap-2 rounded-2xl bg-card px-10 py-9 text-center shadow-lg">
                        <div className="text-4xl">🔥</div>
                        <div className="text-sm font-semibold">
                            {greetingMessage()}, {selectedKasir?.name}! Booth siap melayani pelanggan hari ini 💪
                        </div>
                    </div>
                </div>
            )}

            <div className="flex items-start gap-2.5 rounded-lg border border-emerald-500/40 bg-emerald-50 px-3 py-2.5 text-emerald-900 dark:bg-emerald-950/60 dark:text-emerald-100">
                <CheckCircle2Icon className="mt-0.5 size-4 shrink-0 text-emerald-600" />
                <div className="text-xs leading-relaxed">
                    <div className="font-semibold">
                        {props.flash?.success ?? `Login berhasil sebagai Kasir (${selectedKasir?.name ?? ''}).`}
                    </div>
                    {baristas.length > 0 && (
                        <div className="text-emerald-800/80 dark:text-emerald-200/80">
                            Barista: {baristas.map((b) => b.name).join(', ')}
                        </div>
                    )}
                </div>
            </div>

            <div>
                <h2 className="text-base font-semibold">Checklist Sebelum Buka Booth</h2>
                <p className="text-sm text-muted-foreground">
                    Selesaikan semua item, lalu ketuk &quot;Semua Siap&quot;.
                </p>
            </div>
            {checklistItems.length === 0 ? (
                <div className="rounded-lg border border-dashed border-border px-3 py-4 text-center text-sm text-muted-foreground">
                    Belum ada item checklist aktif. Ketuk &quot;Semua Siap&quot; untuk melanjutkan.
                </div>
            ) : (
                <div className="flex flex-col gap-2">
                    {checklistItems.map((it) => (
                        <label
                            key={it.id}
                            className={`flex items-center gap-3 rounded-lg border px-3 py-3 ${
                                checked[it.id] ? 'border-success bg-success/10' : 'border-border bg-card'
                            }`}
                        >
                            <Checkbox
                                checked={!!checked[it.id]}
                                onCheckedChange={() => toggle(it.id)}
                            />
                            <span className="text-sm font-medium">{it.label}</span>
                        </label>
                    ))}
                </div>
            )}
            {errors.items && <p className="text-sm text-destructive">{errors.items}</p>}
            <Button disabled={!allDone || processing || showMotivation} onClick={confirmAllReady}>
                Semua Siap
            </Button>
            <button
                type="button"
                onClick={() => router.post(route('pos.logout'))}
                className="inline-flex items-center justify-center gap-1.5 text-xs text-muted-foreground hover:text-foreground"
            >
                <LogOutIcon className="size-3.5" />
                Keluar
            </button>
        </div>
    );
}

export default function Login({
    outlet,
    staff = [],
    checkedInStaff = [],
    resumeShiftStaff = [],
    resumeShiftKasirId = null,
    step,
    selectedKasir,
    baristas = [],
    checklistItems = [],
    errors,
}) {
    const wideCard = step === 'face' || step === 'assign';

    return (
        <div className="flex min-h-screen bg-background">
            <div className="hidden w-96 flex-col justify-between bg-surface-dark p-10 text-white lg:flex">
                <div className="flex flex-col gap-4">
                    <div className="flex size-14 items-center justify-center rounded-2xl bg-surface-dark-alt text-xl font-bold">
                        KB
                    </div>
                    <div>
                        <div className="text-xl font-semibold">Kopi Booth</div>
                        <div className="text-sm text-white/60">Sistem Kasir (POS)</div>
                    </div>
                </div>
                <div className="flex flex-col gap-1 border-t border-surface-dark-alt pt-4">
                    <div className="text-[13px] uppercase tracking-wide text-white/50">Outlet</div>
                    <div className="text-sm">{outlet.name}</div>
                </div>
            </div>
            <div className="flex flex-1 flex-col items-center justify-center gap-3 p-8">
                <Card className={wideCard ? 'w-full max-w-2xl py-8' : 'w-full max-w-md p-2'}>
                    <CardHeader className="sr-only">
                        <CardTitle>Login POS</CardTitle>
                        <CardDescription>Login kasir Kopi Booth</CardDescription>
                    </CardHeader>
                    <CardContent className={wideCard ? 'px-6 sm:px-10' : undefined}>
                        {step === 'credential' && <CredentialStep errors={errors} />}
                        {step === 'pin' && <OutletPinStep outlet={outlet} errors={errors} />}
                        {step === 'face' && (
                            <FaceAttendanceStep
                                staff={staff}
                                checkedInStaff={checkedInStaff}
                                errors={errors}
                            />
                        )}
                        {step === 'assign' && (
                            <AssignKasirStep
                                checkedInStaff={checkedInStaff}
                                resumeShiftStaff={resumeShiftStaff}
                                resumeShiftKasirId={resumeShiftKasirId}
                                errors={errors}
                            />
                        )}
                        {step === 'checklist' && (
                            <ChecklistStep
                                errors={errors}
                                selectedKasir={selectedKasir}
                                baristas={baristas}
                                checklistItems={checklistItems}
                            />
                        )}
                    </CardContent>
                </Card>

                {step === 'credential' && (
                    <a
                        href={route('home')}
                        className="inline-flex items-center gap-1.5 text-sm text-muted-foreground transition hover:text-foreground"
                    >
                        <ArrowLeftIcon className="size-4" />
                        Kembali ke Beranda
                    </a>
                )}
            </div>
        </div>
    );
}
