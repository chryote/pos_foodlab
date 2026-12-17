import { useEffect, useRef, useState } from 'react';
import { Button } from '@/components/ui/button';
import { loadFaceModels, captureFaceDescriptor } from '@/lib/faceRecognition';

// Efek pindai minimal tampil segini lama, supaya tidak berkedip-hilang
// saat deteksi selesai sangat cepat.
const MIN_SCAN_MS = 1200;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const FRAME_TONE = {
    loading: 'border-white/40',
    idle: 'border-white/70',
    scanning: 'border-emerald-400',
    captured: 'border-emerald-500',
    failed: 'border-red-500',
};

const STATUS_TEXT = {
    loading: 'Memuat kamera...',
    idle: 'Arahkan wajah ke kamera',
    scanning: 'Memindai wajah...',
    captured: 'Wajah terekam ✓',
    failed: 'Wajah tidak terdeteksi',
};

/**
 * Kamera + deteksi wajah on-device (face-api.js). Dipakai di step "face" pada
 * Login.jsx, Staff/Login.jsx maupun halaman enrollment. Tidak mengirim gambar
 * mentah ke server — cuma deskriptor 128-dimensi hasil komputasi di browser.
 *
 * Fase tampilan: loading → idle → scanning (bingkai + garis pindai) →
 * captured (hijau) / failed (merah). `disabled` dari induk (mis. sedang
 * mengirim ke server) ikut dianggap fase scanning.
 */
export default function FaceCapture({ onCapture, buttonLabel = 'Ambil Wajah', disabled = false }) {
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
                await loadFaceModels();
                stream = await navigator.mediaDevices.getUserMedia({ video: { width: 320, height: 240 } });
                if (cancelled) {
                    stream.getTracks().forEach((t) => t.stop());
                    return;
                }
                videoRef.current.srcObject = stream;
                setReady(true);
            } catch (e) {
                setError('Kamera atau model wajah gagal dimuat: ' + e.message);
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
            const [descriptor] = await Promise.all([captureFaceDescriptor(videoRef.current), sleep(MIN_SCAN_MS)]);
            if (!descriptor) {
                setFailed(true);
                setError('Wajah tidak terdeteksi — pastikan wajah terlihat jelas & pencahayaan cukup.');
                return;
            }
            setCaptured(true);
            onCapture(descriptor);
        } catch (e) {
            setFailed(true);
            setError('Gagal memproses wajah: ' + e.message);
        } finally {
            setCapturing(false);
        }
    }

    const scanning = capturing || (disabled && !captured && !failed);
    const phase = !ready && !error ? 'loading' : scanning ? 'scanning' : captured ? 'captured' : failed ? 'failed' : 'idle';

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
                {/* Sudut bingkai wajah */}
                <div className="pointer-events-none absolute inset-3">
                    <span className="absolute left-0 top-0 h-6 w-6 rounded-tl-lg border-l-2 border-t-2 border-white/90" />
                    <span className="absolute right-0 top-0 h-6 w-6 rounded-tr-lg border-r-2 border-t-2 border-white/90" />
                    <span className="absolute bottom-0 left-0 h-6 w-6 rounded-bl-lg border-b-2 border-l-2 border-white/90" />
                    <span className="absolute bottom-0 right-0 h-6 w-6 rounded-br-lg border-b-2 border-r-2 border-white/90" />
                </div>
                {phase === 'scanning' && (
                    <div
                        data-testid="face-scan-line"
                        className="pointer-events-none absolute inset-x-0 h-0.5 bg-emerald-400 shadow-[0_0_12px_3px_rgba(52,211,153,0.8)]"
                        style={{ animation: 'face-scan-sweep 1.4s ease-in-out infinite' }}
                    />
                )}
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
                {capturing ? 'Memproses...' : buttonLabel}
            </Button>
        </div>
    );
}
