import { useState } from 'react';
import { useForm, router } from '@inertiajs/react';
import { ArrowLeftIcon, EyeIcon, EyeOffIcon } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Checkbox } from '@/components/ui/checkbox';
import FaceCapture from '@/Components/Pos/FaceCapture';

function goBack() {
    router.post(route('pos.login.back'));
}

function restart() {
    router.post(route('pos.login.restart'));
}

/**
 * Step pertama sekarang — username + password langsung, TANPA pilih nama
 * dulu. Kredensial ini dicek server terhadap 2 kemungkinan role sekaligus
 * (lihat AuthController::verifyCredential): kalau cocok akun personal SPV,
 * lanjut langsung ke verifikasi wajah (identitas sudah pasti); kalau cocok
 * kredensial harian kasir (shared satu outlet), lanjut ke step "Pilih Kasir"
 * karena kredensial itu sendiri belum menunjukkan siapa spesifiknya.
 */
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
                    Kredensial harian outlet (kasir)
                </p>
            </div>
            <div className="flex flex-col gap-2">
                <Label htmlFor="username">Username atau Email</Label>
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

function SelectKasirStep({ kasirs }) {
    const [processing, setProcessing] = useState(false);

    function pick(kasirId) {
        setProcessing(true);
        router.post(
            route('pos.login.kasir'),
            { kasir_id: kasirId },
            { onFinish: () => setProcessing(false) }
        );
    }

    return (
        <div className="flex flex-col gap-6">
            <button
                type="button"
                onClick={restart}
                className="self-start text-sm text-muted-foreground hover:text-foreground"
            >
                &larr; Ulangi
            </button>
            <div>
                <h2 className="text-lg font-semibold">Pilih Kasir</h2>
                <p className="text-sm text-muted-foreground">Ketuk nama kasir untuk melanjutkan</p>
            </div>
            <div className="grid auto-rows-fr grid-cols-2 gap-5 sm:grid-cols-3">
                {kasirs.map((k) => (
                    <button
                        key={k.id}
                        disabled={processing}
                        onClick={() => pick(k.id)}
                        className={`flex min-h-40 flex-col items-center justify-center gap-4 rounded-2xl border px-4 py-7 transition active:scale-[0.98] disabled:opacity-50 ${
                            k.checkedIn
                                ? 'border-emerald-500 bg-emerald-50 hover:bg-emerald-100 dark:bg-emerald-950 dark:hover:bg-emerald-900'
                                : 'border-border bg-card hover:bg-muted'
                        }`}
                    >
                        <div className={`flex size-14 items-center justify-center rounded-full text-lg font-bold ${
                            k.checkedIn
                                ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900 dark:text-emerald-100'
                                : 'bg-muted text-muted-foreground'
                        }`}>
                            {k.name.charAt(0)}
                        </div>
                        <div className="line-clamp-2 text-balance text-center text-sm font-medium leading-snug">{k.name}</div>
                        {k.checkedIn && (
                            <span className="rounded-full bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white">
                                Sudah absensi
                            </span>
                        )}
                    </button>
                ))}
            </div>
        </div>
    );
}

function PinStep({ role, selectedKasir, spvName, errors }) {
    const { data, setData, post, processing } = useForm({ pin: '' });
    const [showPin, setShowPin] = useState(false);
    const name = role === 'spv' ? spvName : selectedKasir?.name;

    function submit(e) {
        e.preventDefault();
        post(route('pos.login.pin'));
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-5">
            <button
                type="button"
                onClick={role === 'spv' ? restart : goBack}
                className="self-start text-sm text-muted-foreground hover:text-foreground"
            >
                &larr; {role === 'spv' ? 'Ulangi' : 'Ganti kasir'}
            </button>
            <div className="text-center">
                <h2 className="text-lg font-semibold">PIN Absensi</h2>
                <p className="text-sm text-muted-foreground">
                    {role === 'spv'
                        ? `Masukkan PIN harian untuk check-in SPV ${name ?? ''}.`
                        : `Masukkan PIN harian untuk ${name ?? ''} sebelum mengambil foto check-in.`}
                </p>
            </div>
            <div className="flex flex-col gap-2">
                <Label htmlFor="pin">PIN Harian (6 Digit)</Label>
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
                Verifikasi PIN
            </Button>
        </form>
    );
}

function FaceStep({ role, selectedKasir, spvName, errors }) {
    const [processing, setProcessing] = useState(false);
    const name = role === 'spv' ? spvName : selectedKasir?.name;

    function handleCapture(photo) {
        setProcessing(true);
        router.post(
            route('pos.login.face'),
            { photo },
            { forceFormData: true, onFinish: () => setProcessing(false) }
        );
    }

    return (
        <div className="flex flex-col items-center gap-5 text-center">
            <button
                type="button"
                onClick={role === 'spv' ? restart : goBack}
                className="self-start text-sm text-muted-foreground hover:text-foreground"
            >
                &larr; {role === 'spv' ? 'Ulangi' : 'Ganti kasir'}
            </button>
            <h2 className="text-base font-semibold">Foto Check-In</h2>
            <p className="text-sm text-muted-foreground">
                {role === 'spv'
                    ? `Ambil foto kamera tablet untuk check-in SPV ${name ?? ''}.`
                    : `Ambil foto kamera tablet untuk mencatat kehadiran ${name ?? ''}.`}
            </p>
            <FaceCapture
                onCapture={handleCapture}
                buttonLabel={role === 'spv' ? 'Ambil Foto SPV' : 'Ambil Foto Check-In'}
                disabled={processing}
            />
            {errors.photo && <p className="text-sm text-destructive">{errors.photo}</p>}
        </div>
    );
}

function ChecklistStep({ errors, selectedKasir, checklistItems = [] }) {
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

    return (
        <div className="relative flex flex-col gap-4">
            {showMotivation && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-black/40">
                    <div className="flex flex-col items-center gap-2 rounded-2xl bg-card px-10 py-9 text-center shadow-lg">
                        <div className="text-4xl">🔥</div>
                        <div className="text-sm font-semibold">
                            Semangat pagi, {selectedKasir?.name}! Booth siap melayani pelanggan hari ini 💪
                        </div>
                    </div>
                </div>
            )}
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
        </div>
    );
}

export default function Login({ outlet, kasirs, step, role, selectedKasir, spvName, checklistItems = [], errors }) {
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
                <Card className={step === 'select' ? 'w-full max-w-2xl py-10' : 'w-full max-w-md p-2'}>
                    <CardHeader className="sr-only">
                        <CardTitle>Login POS</CardTitle>
                        <CardDescription>Login kasir Kopi Booth</CardDescription>
                    </CardHeader>
                    <CardContent className={step === 'select' ? 'px-6 sm:px-10' : undefined}>
                        {step === 'credential' && <CredentialStep errors={errors} />}
                        {step === 'select' && <SelectKasirStep kasirs={kasirs} />}
                        {step === 'pin' && (
                            <PinStep
                                role={role}
                                selectedKasir={selectedKasir}
                                spvName={spvName}
                                errors={errors}
                            />
                        )}
                        {step === 'face' && (
                            <FaceStep
                                role={role}
                                selectedKasir={selectedKasir}
                                spvName={spvName}
                                errors={errors}
                            />
                        )}
                        {step === 'checklist' && (
                            <ChecklistStep errors={errors} selectedKasir={selectedKasir} checklistItems={checklistItems} />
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
