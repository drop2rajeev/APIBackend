import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';

// Vue client portal: resources/client, dev on 5174 (CLIENT_FRONTEND_URL), built to public/client (served at the client domain root, so the emailed /reset-password, /verify-email links resolve).
export default defineConfig({
    root: 'resources/client',
    envDir: '../..',
    base: '/',
    // Own dependency cache: admin and client dev servers sharing one made each other's optimized deps outdated (504).
    cacheDir: '../../node_modules/.vite/client',
    plugins: [vue()],
    server: { port: 5174, strictPort: true },
    build: { outDir: '../../public/client', emptyOutDir: true },
});
