import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';

const FRAME_TONE = {
    loading: 'border-white/40',
    idle: 'border-white/70',
    scanning: 'border-emerald-400',
    captured: 'border-emerald-500',
    failed: 'border-red-500',
};

const STATUS_TEXT = {
    loading: 'Memuat kamera...',
    idle: 'Arahkan wajah ke kamera lalu ambil foto',
    scanning: 'Mengirim foto...',
    captured: 'Foto tersimpan ✓',
    failed: 'Gagal mengambil foto',
};

function captureVideoFrame(videoEl) {
    return new Promise((resolve, reject) => {
        if (!videoEl || videoEl.videoWidth === 0 || videoEl.videoHeight === 0) {
            reject(new Error('Kamera belum siap.'));
            return;
        }

        const canvas = document.createElement('canvas');
        canvas.width = videoEl.videoWidth;
        canvas.height = videoEl.videoHeight;
        const ctx = canvas.getContext('2d');
        ctx.drawImage(videoEl, 0, 0, canvas.width, canvas.height);

        canvas.toBlob(
            (blob) => {
                if (!blob) {
                    reject(new Error('Gagal membuat berkas gambar dari kamera.'));
                    return;
                }
                resolve(new File([blob], `photo-${Date.now()}.jpg`, { type: 'image/jpeg' }));
            },
            'image/jpeg',
            0.88,
        );
    });
}

/**
 * Pengambilan foto kamera untuk check-in outlet / pendaftaran foto referensi.
 * Menggantikan deteksi wajah on-device (face-api.js) dengan foto langsung yang
 * disimpan melalui DocumentService dan diperiksa manual oleh admin di menu Absensi.
 */
export default function FaceCapture({ onCapture, buttonLabel = 'Ambil Foto', disabled = false }) {
    const videoRef = useRef(null);
    const [ready, setReady] = useState(false);
    const [capturing, setCapturing] = useState(false);
    const [captured, setCaptured] = useState(false);
    const [failed, setFailed] = useState(false);
    const [error, setError] = useState(null);

    useEffect(() => {
        let stream;
        let cancelled = false;

        (async () => {
            try {
                stream = await navigator.mediaDevices.getUserMedia({
                    video: { width: { ideal: 640 }, height: { ideal: 480 }, facingMode: 'user' },
                });
                if (cancelled) {
                    stream.getTracks().forEach((t) => t.stop());
                    return;
                }
                videoRef.current.srcObject = stream;
                setReady(true);
            } catch (e) {
                setError('Kamera gagal diakses: ' + e.message);
            }
        })();

        return () => {
            cancelled = true;
            stream?.getTracks().forEach((t) => t.stop());
        };
    }, []);

    async function handleCapture() {
        setCapturing(true);
        setCaptured(false);
        setFailed(false);
        setError(null);

        try {
            const file = await captureVideoFrame(videoRef.current);
            setCaptured(true);
            onCapture(file);
        } catch (e) {
            setFailed(true);
            setError('Gagal mengambil foto: ' + e.message);
        } finally {
            setCapturing(false);
        }
    }

    const uploading = capturing || (disabled && !captured && !failed);
    const phase = !ready && !error ? 'loading' : uploading ? 'scanning' : captured ? 'captured' : failed ? 'failed' : 'idle';

    return (
        <div className="flex flex-col items-center gap-4">
            <div
                data-testid="face-capture-frame"
                data-phase={phase}
                className={`relative h-48 w-64 overflow-hidden rounded-2xl border-2 transition-colors duration-300 ${FRAME_TONE[phase]}`}
            >
                <video
                    ref={videoRef}
                    autoPlay
                    muted
                    playsInline
                    className="h-full w-full bg-surface-dark object-cover"
                />
                <div className="pointer-events-none absolute inset-3">
                    <span className="absolute left-0 top-0 h-6 w-6 rounded-tl-lg border-l-2 border-t-2 border-white/90" />
                    <span className="absolute right-0 top-0 h-6 w-6 rounded-tr-lg border-r-2 border-t-2 border-white/90" />
                    <span className="absolute bottom-0 left-0 h-6 w-6 rounded-bl-lg border-b-2 border-l-2 border-white/90" />
                    <span className="absolute bottom-0 right-0 h-6 w-6 rounded-br-lg border-b-2 border-r-2 border-white/90" />
                </div>
                {phase === 'captured' && (
                    <div className="pointer-events-none absolute inset-0 flex items-center justify-center bg-emerald-500/25 text-5xl text-white">
                        ✓
                    </div>
                )}
            </div>
            <p
                data-testid="face-capture-status"
                className={`text-sm font-medium ${phase === 'failed' ? 'text-destructive' : phase === 'captured' || phase === 'scanning' ? 'text-emerald-600' : 'text-muted-foreground'}`}
            >
                {STATUS_TEXT[phase]}
            </p>
            {error && phase !== 'failed' && <p className="text-sm text-destructive">{error}</p>}
            {error && phase === 'failed' && <p className="text-center text-xs text-muted-foreground">{error}</p>}
            <Button disabled={!ready || capturing || disabled} onClick={handleCapture} className="w-full">
                {capturing ? 'Mengambil Foto...' : buttonLabel}
            </Button>
        </div>
    );
}
