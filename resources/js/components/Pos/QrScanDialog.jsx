import { useEffect, useRef, useState } from 'react';
import jsQR from 'jsqr';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogHeader,
    DialogTitle,
    DialogDescription,
    DialogFooter,
} from '@/components/ui/dialog';

/**
 * Pindai kode QR dengan kamera perangkat (jsQR, jalan di semua peramban yang bisa membuka kamera).
 * Kamera hanya bisa dibuka lewat HTTPS atau localhost. `onResult(text)` dipanggil sekali untuk hasil pertama.
 */
export default function QrScanDialog({ open, onClose, onResult, title = 'Pindai QR' }) {
    const videoRef = useRef(null);
    const canvasRef = useRef(null);
    const [error, setError] = useState(null);

    useEffect(() => {
        if (!open) return undefined;

        let stream = null;
        let frame = null;
        let done = false;

        async function start() {
            if (!navigator.mediaDevices?.getUserMedia) {
                setError('Kamera tidak tersedia di peramban ini (butuh HTTPS). Ketik nomor invoice secara manual.');

                return;
            }

            try {
                stream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: { ideal: 'environment' } }, audio: false });
                const video = videoRef.current;
                if (!video) return;
                video.srcObject = stream;
                await video.play();
                scan();
            } catch (e) {
                setError(e?.name === 'NotAllowedError' ? 'Izin kamera ditolak. Izinkan kamera untuk situs ini lalu coba lagi.' : 'Kamera tidak bisa dibuka. Ketik nomor invoice secara manual.');
            }
        }

        function scan() {
            if (done) return;
            const video = videoRef.current;
            const canvas = canvasRef.current;
            if (video && canvas && video.readyState === video.HAVE_ENOUGH_DATA) {
                canvas.width = video.videoWidth;
                canvas.height = video.videoHeight;
                const ctx = canvas.getContext('2d', { willReadFrequently: true });
                ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
                const image = ctx.getImageData(0, 0, canvas.width, canvas.height);
                const code = jsQR(image.data, image.width, image.height, { inversionAttempts: 'dontInvert' });
                if (code?.data) {
                    done = true;
                    onResult(code.data);

                    return;
                }
            }
            frame = requestAnimationFrame(scan);
        }

        start();

        return () => {
            done = true;
            if (frame) cancelAnimationFrame(frame);
            stream?.getTracks().forEach((t) => t.stop());
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    return (
        <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{title}</DialogTitle>
                    <DialogDescription>Arahkan kamera ke kode QR di Surat Jalan.</DialogDescription>
                </DialogHeader>
                {error ? (
                    <p className="rounded-lg bg-destructive/10 p-3 text-sm text-destructive">{error}</p>
                ) : (
                    <div className="overflow-hidden rounded-xl bg-black">
                        <video ref={videoRef} playsInline muted className="aspect-square w-full object-cover" />
                    </div>
                )}
                <canvas ref={canvasRef} className="hidden" />
                <DialogFooter>
                    <Button variant="outline" onClick={onClose}>
                        Tutup
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}
