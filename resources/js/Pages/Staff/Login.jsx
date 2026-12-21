import { useState } from 'react';
import { router, useForm, usePage } from '@inertiajs/react';
import { ArrowLeftIcon, EyeIcon, EyeOffIcon } from 'lucide-react';
import FaceCapture from '@/Components/Pos/FaceCapture';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';

/**
 * Login staf non-kasir (SPV Produksi/Packing/Pengiriman/dll — Fase 8 SCM).
 * Cuma 2 step (beda dari login kasir POS yang 4 step) — lihat catatan di
 * App\Http\Controllers\Staff\AuthController.
 */
function CredentialStep({ errors }) {
    const { data, setData, post, processing } = useForm({ username: '', password: '' });
    const [showPassword, setShowPassword] = useState(false);

    function submit(e) {
        e.preventDefault();
        post(route('staff.login.credential'));
    }

    return (
        <form onSubmit={submit} className="flex flex-col gap-5">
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
                    />
                    <button
                        type="button"
                        className="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground"
                        onClick={() => setShowPassword((v) => !v)}
                    >
                        {showPassword ? <EyeOffIcon className="size-4" /> : <EyeIcon className="size-4" />}
                    </button>
                </div>
                {errors.password && <p className="text-sm text-destructive">{errors.password}</p>}
            </div>
            <Button type="submit" disabled={processing || !data.username || !data.password}>
                Masuk
            </Button>
        </form>
    );
}

function SelectStaffStep({ staffUsers }) {
    const [processing, setProcessing] = useState(false);

    function pick(userId) {
        setProcessing(true);
        router.post(
            route('staff.login.user'),
            { user_id: userId },
            { onFinish: () => setProcessing(false) }
        );
    }

    return (
        <div className="flex flex-col gap-5">
            <button
                type="button"
                onClick={() => router.post(route('staff.login.reset'))}
                className="self-start text-sm text-muted-foreground hover:text-foreground"
            >
                &larr; Ulangi
            </button>
            <div>
                <h2 className="text-lg font-semibold">Pilih Akun Staf</h2>
                <p className="text-sm text-muted-foreground">Ketuk nama Anda untuk melanjutkan</p>
            </div>
            {staffUsers.length === 0 ? (
                <p className="rounded-lg border border-dashed border-border p-4 text-center text-sm text-muted-foreground">
                    Belum ada akun staf aktif di perusahaan ini.
                </p>
            ) : (
                <div className="grid auto-rows-fr grid-cols-2 gap-4 sm:grid-cols-3">
                    {staffUsers.map((u) => (
                        <button
                            key={u.id}
                            type="button"
                            disabled={processing}
                            onClick={() => pick(u.id)}
                            className="flex min-h-36 flex-col items-center justify-center gap-3 rounded-2xl border border-border bg-card px-4 py-5 transition hover:bg-muted active:scale-[0.98] disabled:opacity-50"
                        >
                            <div className="flex size-12 items-center justify-center rounded-full bg-muted text-base font-bold text-muted-foreground">
                                {u.name.charAt(0)}
                            </div>
                            <div className="text-center">
                                <div className="line-clamp-2 text-sm font-medium leading-snug">{u.name}</div>
                                <div className="mt-0.5 text-xs text-muted-foreground">{u.role}</div>
                            </div>
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

function FaceStep({ errors, selectedStaff, canBackToSelect }) {
    const [processing, setProcessing] = useState(false);

    function handleCapture(photo) {
        setProcessing(true);
        router.post(route('staff.login.face'), { photo }, { forceFormData: true, onFinish: () => setProcessing(false) });
    }

    return (
        <div className="flex flex-col items-center gap-3">
            {selectedStaff?.name && (
                <p className="text-sm text-muted-foreground">
                    Foto check-in untuk <span className="font-medium text-foreground">{selectedStaff.name}</span>
                </p>
            )}
            <FaceCapture onCapture={handleCapture} buttonLabel="Ambil Foto Check-In" disabled={processing} />
            {errors.photo && <p className="text-sm text-destructive">{errors.photo}</p>}
            <button
                type="button"
                className="text-sm text-muted-foreground underline underline-offset-2 transition hover:text-foreground"
                onClick={() => router.post(route(canBackToSelect ? 'staff.login.back' : 'staff.login.reset'))}
            >
                {canBackToSelect ? 'Ganti staf' : 'Bukan Anda? Ganti akun'}
            </button>
        </div>
    );
}

export default function Login({ company, step, staffUsers = [], selectedStaff = null, canBackToSelect = false }) {
    const { props } = usePage();
    const errors = props.errors ?? {};
    const subtitle = {
        credential: 'Login staf (akun pribadi atau kredensial bersama PT)',
        select: 'Pilih akun staf perusahaan',
        face: 'Ambil foto untuk catatan absensi',
    }[step] ?? 'Login staf';

    return (
        <div className="flex min-h-screen flex-col items-center justify-center gap-3 bg-background p-6">
            <Card className={step === 'select' ? 'w-full max-w-2xl' : 'w-full max-w-sm'}>
                <CardHeader className="text-center">
                    <CardTitle>{company.name}</CardTitle>
                    <CardDescription>{subtitle}</CardDescription>
                </CardHeader>
                <CardContent>
                    {step === 'credential' && <CredentialStep errors={errors} />}
                    {step === 'select' && <SelectStaffStep staffUsers={staffUsers} />}
                    {step === 'face' && (
                        <FaceStep
                            errors={errors}
                            selectedStaff={selectedStaff}
                            canBackToSelect={canBackToSelect}
                        />
                    )}
                </CardContent>
            </Card>

            <a
                href={route('erp.overview')}
                className="inline-flex items-center gap-1.5 text-sm text-muted-foreground transition hover:text-foreground"
            >
                <ArrowLeftIcon className="size-4" />
                Kembali ke Ringkasan Modul
            </a>
        </div>
    );
}
