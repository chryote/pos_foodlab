import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import { bunny } from 'laravel-vite-plugin/fonts';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import os from 'node:os';
import path from 'node:path';

function detectLanIp() {
    const interfaces = os.networkInterfaces();
    const candidates = [];

    for (const [name, entries] of Object.entries(interfaces)) {
        if (!entries || /vEthernet|WSL|Docker|VMware|VirtualBox|Loopback/i.test(name)) {
            continue;
        }

        for (const entry of entries) {
            if (entry.family !== 'IPv4' || entry.internal) {
                continue;
            }
            // Skip VirtualBox Host-Only default subnet/MAC
            if (entry.mac?.toLowerCase().startsWith('0a:00:27:') || entry.address.startsWith('192.168.56.')) {
                continue;
            }
            candidates.push({ name, address: entry.address });
        }
    }

    const preferred = candidates.find((c) => /wi-fi|wlan|ethernet/i.test(c.name));
    return (preferred ?? candidates[0])?.address ?? 'localhost';
}

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const devHost = env.VITE_DEV_HOST || detectLanIp();

    return {
        plugins: [
            laravel({
                input: ['resources/css/app.css', 'resources/js/app.jsx', 'resources/css/filament/admin/theme.css'],
                refresh: true,
                fonts: [
                    bunny('Instrument Sans', {
                        weights: [400, 500, 600],
                    }),
                ],
            }),
            react(),
            tailwindcss(),
        ],
        resolve: {
            alias: {
                '@': path.resolve(import.meta.dirname, './resources/js'),
            },
        },
        server: {
            host: '0.0.0.0',
            cors: true,
            hmr: {
                host: devHost,
            },
            watch: {
                ignored: ['**/storage/framework/views/**'],
            },
        },
    };
});
