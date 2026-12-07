import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// React admin panel: resources/admin, dev on 5173 (ADMIN_FRONTEND_URL), built to public/admin (served at the admin domain root, so the emailed /reset-password, /verify-email links resolve).
export default defineConfig({
    root: 'resources/admin',
    envDir: '../..',
    base: '/',
    // Own dependency cache: admin and client dev servers sharing one made each other's optimized deps outdated (504).
    cacheDir: '../../node_modules/.vite/admin',
    plugins: [react()],
    server: { port: 5173, strictPort: true },
    build: { outDir: '../../public/admin', emptyOutDir: true },
});
