import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import path from 'path';
import {defineConfig} from 'vite';

// Isolated storefront UI bundle (own React 19 + Tailwind 4). It is built to
// ../public/storefront-ui and loaded either inside an iframe (seller builder)
// or by the public Blade page (live storefront). It never shares CSS/JS with
// the dashboard bundle, so nothing outside the storefront can be affected.
export default defineConfig({
  base: '/storefront-ui/',
  plugins: [react(), tailwindcss()],
  resolve: {alias: {'@': path.resolve(__dirname, '.')}},
  build: {
    outDir: path.resolve(__dirname, '../public/storefront-ui'),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: {
        builder: path.resolve(__dirname, 'builder.html'),
        live: path.resolve(__dirname, 'src/live.tsx'),
      },
    },
  },
});
