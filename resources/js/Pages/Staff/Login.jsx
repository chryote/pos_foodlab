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

function FaceStep({ errors }) {
    function handleCapture(descriptor) {
        router.post(route('staff.login.face'), { descriptor });
    }

    return (
        <div className="flex flex-col items-center gap-3">
            <FaceCapture onCapture={handleCapture} buttonLabel="Verifikasi Wajah" />
            {errors.descriptor && <p className="text-sm text-destructive">{errors.descriptor}</p>}
            <button
                type="button"
                className="text-sm text-muted-foreground underline underline-offset-2 transition hover:text-foreground"
                onClick={() => router.post(route('staff.login.reset'))}
            >
                Bukan Anda? Ganti akun
            </button>
        </div>
    );
}

export default function Login({ company, step }) {
    const { props } = usePage();
    const errors = props.errors ?? {};

    return (
        <div className="flex min-h-screen flex-col items-center justify-center gap-3 bg-background p-6">
            <Card className="w-full max-w-sm">
                <CardHeader className="text-center">
                    <CardTitle>{company.name}</CardTitle>
                    <CardDescription>
                        {step === 'credential' ? 'Login staf' : 'Verifikasi wajah untuk absensi'}
                    </CardDescription>
                </CardHeader>
                <CardContent>
                    {step === 'credential' && <CredentialStep errors={errors} />}
                    {step === 'face' && <FaceStep errors={errors} />}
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
