import { useEffect, useRef, useState } from 'react';
import { createPortal } from 'react-dom';
import { Button } from '@/components/ui/button';

const PAD = 6;          // jarak cincin dari tepi elemen
const BUBBLE_W = 320;
const BUBBLE_EST_H = 150;
const TRIES = 15;       // 15 x 150 ms: beri waktu halaman selesai tampil sebelum dianggap tidak ada

/**
 * Menyorot elemen ber-atribut `data-sorot="<target>"`: latar digelapkan dengan "lubang" di elemen, cincin putih, dan
 * gelembung penjelasan + tombol "Mengerti". Ketuk di mana saja menutupnya. Bila elemen tidak ada/tersembunyi di
 * layar ini, gelembung tampil di tengah dengan pesan, bukan gagal diam-diam.
 */
export default function SorotOverlay({ target, catatan, onClose }) {
    const [rect, setRect] = useState(null);
    const [missing, setMissing] = useState(false);
    const okRef = useRef(null);

    useEffect(() => {
        let timer;
        let raf;
        let tries = 0;
        let detach = () => {};

        const find = () => document.querySelector(`[data-sorot="${target}"]`);
        const measure = (el) => {
            const b = el.getBoundingClientRect();
            if (b.width === 0 || b.height === 0) return false;
            setRect({ top: b.top, left: b.left, width: b.width, height: b.height });

            return true;
        };

        const start = () => {
            const el = find();
            if (!el || el.getBoundingClientRect().width === 0) {
                if (++tries > TRIES) setMissing(true);
                else timer = setTimeout(start, 150);

                return;
            }

            el.scrollIntoView({ block: 'center', inline: 'center' });
            raf = requestAnimationFrame(() => measure(el));

            const onChange = () => {
                cancelAnimationFrame(raf);
                raf = requestAnimationFrame(() => {
                    const e2 = find();
                    if (e2) measure(e2);
                });
            };
            window.addEventListener('resize', onChange);
            window.addEventListener('scroll', onChange, true);
            detach = () => {
                window.removeEventListener('resize', onChange);
                window.removeEventListener('scroll', onChange, true);
            };
        };

        start();

        return () => {
            clearTimeout(timer);
            cancelAnimationFrame(raf);
            detach();
        };
    }, [target]);

    useEffect(() => {
        if (rect || missing) okRef.current?.focus();
    }, [rect, missing]);

    useEffect(() => {
        const onKey = (e) => e.key === 'Escape' && onClose();
        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    if (!rect && !missing) return null;

    const vw = window.innerWidth;
    const vh = window.innerHeight;
    const width = Math.min(BUBBLE_W, vw - 32);
    let bubbleStyle;

    if (missing) {
        bubbleStyle = { left: (vw - width) / 2, top: Math.max(16, vh / 2 - BUBBLE_EST_H / 2), width };
    } else {
        const left = Math.min(Math.max(16, rect.left + rect.width / 2 - width / 2), vw - width - 16);
        const below = rect.top + rect.height + PAD + 14 + BUBBLE_EST_H < vh;
        bubbleStyle = below
            ? { left, top: rect.top + rect.height + PAD + 14, width }
            : { left, bottom: vh - rect.top + PAD + 14, width };
    }

    return createPortal(
        <div className="fixed inset-0 z-[70]" data-testid="sorot-overlay" onClick={onClose}>
            {missing ? (
                <div className="absolute inset-0 bg-black/60" />
            ) : (
                <div
                    data-testid="sorot-ring"
                    className="pointer-events-none absolute animate-pulse rounded-xl"
                    style={{
                        top: rect.top - PAD,
                        left: rect.left - PAD,
                        width: rect.width + PAD * 2,
                        height: rect.height + PAD * 2,
                        boxShadow: '0 0 0 3px #fff, 0 0 0 9999px rgba(0,0,0,0.6)',
                    }}
                />
            )}
            <div
                role="dialog"
                aria-live="polite"
                className="absolute rounded-xl bg-popover p-4 text-popover-foreground shadow-xl"
                style={bubbleStyle}
                onClick={(e) => e.stopPropagation()}
            >
                <p className="text-[15px] leading-relaxed">
                    {missing ? 'Bagian ini belum tampil di layar sekarang. ' : ''}
                    {catatan}
                </p>
                <div className="mt-3 flex justify-end">
                    <Button ref={okRef} size="sm" onClick={onClose}>
                        Mengerti
                    </Button>
                </div>
            </div>
        </div>,
        document.body,
    );
}
