import { useEffect, useRef, useState } from 'react';
import { router } from '@inertiajs/react';
import { Card, CardHeader, CardTitle, CardDescription, CardContent } from '@/components/ui/card';
import { buttonVariants } from '@/components/ui/button';
import FaceCapture from '@/components/Pos/FaceCapture';

// Jeda setelah notif sukses sebelum kembali ke halaman asal, supaya terbaca.
const REDIRECT_DELAY_MS = 1500;

export default function EnrollFace({ users, preselectUserId, returnUrl }) {
    const [selected, setSelected] = useState(preselectUserId ?? users[0]?.id ?? null);
    const [submitting, setSubmitting] = useState(false);
    const [saved, setSaved] = useState(false);
    const [serverError, setServerError] = useState(null);
    const timer = useRef(null);

    useEffect(() => () => clearTimeout(timer.current), []);

    const selectedUser = users.find((u) => u.id === selected) ?? null;

    function handleCapture(photo) {
        if (!photo || !selected) {
            return;
        }

        setServerError(null);
        setSubmitting(true);

        router.post(
            route('pos.dev.enroll-face.store'),
            { user_id: selected, photo },
            {
                forceFormData: true,
                preserveScroll: true,
                onSuccess: () => {
                    setSaved(true);
                    // Panel admin bukan halaman Inertia — pindah dengan navigasi penuh.
                    timer.current = setTimeout(() => window.location.assign(returnUrl), REDIRECT_DELAY_MS);
                },
                onError: (errors) => setServerError(Object.values(errors)[0] ?? 'Gagal menyimpan foto wajah.'),
                onFinish: () => setSubmitting(false),
            },
        );
    }

    return (
        <div className="flex min-h-screen items-center justify-center bg-background p-6">
            <Card className="w-full max-w-md">
                <CardHeader>
                    <CardTitle>Daftar Foto Wajah</CardTitle>
                    <CardDescription>
                        Simpan foto referensi wajah kasir/SPV/staf sebagai acuan pemeriksaan manual absensi di menu SDM &rarr; Absensi.
                    </CardDescription>
                </CardHeader>
                <CardContent className="flex flex-col gap-4">
                    <select
                        className="rounded-lg border border-border bg-card p-2 text-sm"
                        value={selected ?? ''}
                        onChange={(e) => setSelected(Number(e.target.value))}
                        disabled={saved || submitting}
                    >
                        {users.map((u) => (
                            <option key={u.id} value={u.id}>
                                {u.name} — {u.roleLabel}
                            </option>
                        ))}
                    </select>

                    {selectedUser?.photoUrl && (
                        <div className="flex items-center gap-3 rounded-lg border border-border bg-muted/40 p-3">
                            <img
                                src={selectedUser.photoUrl}
                                alt={`Foto referensi ${selectedUser.name}`}
                                className="h-16 w-16 rounded-lg object-cover ring-1 ring-border"
                            />
                            <div className="text-xs text-muted-foreground">
                                <div className="font-medium text-foreground">Foto referensi tersimpan</div>
                                {selectedUser.enrolledAt && <div>Diambil {selectedUser.enrolledAt}</div>}
                            </div>
                        </div>
                    )}

                    <FaceCapture onCapture={handleCapture} buttonLabel="Ambil & Simpan Foto" disabled={saved || submitting} />

                    <div className="flex flex-col gap-1.5 border-t border-border pt-3">
                        <label className="text-xs font-medium text-muted-foreground" htmlFor="enroll-photo-file">
                            Atau unggah foto dari perangkat
                        </label>
                        <input
                            id="enroll-photo-file"
                            type="file"
                            accept="image/*"
                            disabled={saved || submitting}
                            onChange={(e) => {
                                const file = e.target.files?.[0];
                                if (file) {
                                    handleCapture(file);
                                }
                            }}
                            className="text-xs text-muted-foreground file:mr-3 file:rounded-md file:border file:border-border file:bg-card file:px-3 file:py-1.5 file:text-xs file:font-medium file:text-foreground hover:file:bg-muted"
                        />
                    </div>

                    {serverError && <p className="text-sm text-destructive">{serverError}</p>}
                    {saved && (
                        <div
                            role="status"
                            data-testid="enroll-success"
                            className="rounded-lg border border-emerald-300 bg-emerald-50 p-3 text-center text-sm text-emerald-800"
                        >
                            Foto wajah berhasil didaftarkan. Mengalihkan kembali...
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
