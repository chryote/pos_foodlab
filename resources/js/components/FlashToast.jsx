import { useEffect, useRef } from 'react';
import { usePage } from '@inertiajs/react';
import { toast } from 'sonner';

/**
 * Mengubah flash message dari server jadi toast popup (mengikuti pola
 * wireframe asli), menggantikan banner statis yang sebelumnya dipakai di
 * beberapa halaman (Dashboard, Antrian, Closing Stock, Tutup Shift, dst).
 *  - `success`: aksi berhasil.
 *  - `warning`: pemberitahuan sistem, mis. sesi panel berakhir karena tidak aktif.
 */
export default function FlashToast() {
    const { props } = usePage();
    const lastShown = useRef({ success: null, warning: null });

    useEffect(() => {
        const message = props.flash?.success;
        if (message && message !== lastShown.current.success) {
            toast.success(message);
            lastShown.current.success = message;
        }
    }, [props.flash?.success]);

    useEffect(() => {
        const message = props.flash?.warning;
        if (message && message !== lastShown.current.warning) {
            toast.warning(message, { duration: 8000 });
            lastShown.current.warning = message;
        }
    }, [props.flash?.warning]);

    return null;
}
