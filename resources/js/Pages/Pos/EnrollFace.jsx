import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { buttonVariants } from '@/components/ui/button';
import FaceCapture from '@/Components/Pos/FaceCapture';

// Jeda setelah notif sukses sebelum kembali ke halaman asal, supaya terbaca.
const REDIRECT_DELAY_MS = 1500;

export default function EnrollFace({ users, preselectUserId, returnUrl }) {
    const [selected, setSelected] = useState(preselectUserId ?? users[0]?.id ?? null);
    const [saved, setSaved] = useState(false);
    const [serverError, setServerError] = useState(null);
    const timer = useRef(null);

    useEffect(() => () => clearTimeout(timer.current), []);

    function handleCapture(descriptor) {
        setServerError(null);
        router.post(
            route('pos.dev.enroll-face.store'),
            { user_id: selected, descriptor },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSaved(true);
                    // Panel admin bukan halaman Inertia — pindah dengan navigasi penuh.
                    timer.current = setTimeout(() => window.location.assign(returnUrl), REDIRECT_DELAY_MS);
                },
                onError: (errors) => setServerError(Object.values(errors)[0] ?? 'Gagal menyimpan wajah.'),
            },
        );
    }

    return (
        <div className="flex min-h-screen items-center justify-center bg-background p-6">
            <Card className="w-full max-w-md">
                <CardHeader>
                    <CardTitle>Enrollment Wajah</CardTitle>
                    <CardDescription>
                        Daftarkan wajah kasir/SPV/staf PT lain (Produksi/Packing/Pengiriman) untuk
                        verifikasi login. Halaman ini hanya bisa diakses Admin Pusat yang sudah login.
                    </CardDescription>
                </CardHeader>
                <CardContent className="flex flex-col gap-4">
                    <select
                        className="rounded-lg border border-border bg-card p-2 text-sm"
                        value={selected ?? ''}
                        onChange={(e) => setSelected(Number(e.target.value))}
                        disabled={saved}
                    >
                        {users.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name} — {u.roleLabel}
                            </option>
                        ))}
                    </select>
                    <FaceCapture onCapture={handleCapture} buttonLabel="Daftarkan Wajah" disabled={saved} />
                    {serverError && <p className="text-sm text-destructive">{serverError}</p>}
                    {saved && (
                        <div
                            role="status"
                            data-testid="enroll-success"
                            className="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-center text-sm text-emerald-800"
                        >
                            Wajah berhasil didaftarkan. Mengalihkan kembali...
                        </div>
                    )}
                    <a href={returnUrl} className={buttonVariants({ variant: 'outline' })}>
                        Kembali
                    </a>
                </CardContent>
            </Card>
        </div>
    );
}
