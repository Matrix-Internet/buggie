import { copyFileSync } from 'node:fs';
import { defineConfig } from 'vite';

/**
 * The widget is built separately from the application: a single self-contained IIFE
 * at a stable path, with no hashing, because customers embed the URL in their own
 * pages and it must keep working across our deploys.
 */
export default defineConfig({
    plugins: [
        {
            // html2canvas is served beside the bundle, not inside it: the reporter
            // fetches it only when opened, and from our own origin first, because a
            // customer's CSP that admits our script has already admitted that origin.
            name: 'buggie-html2canvas',
            closeBundle() {
                copyFileSync('node_modules/html2canvas/dist/html2canvas.min.js', 'public/widget/html2canvas-1.4.1.min.js');
            },
        },
    ],

    // Without this, Vite copies the whole of public/ into the output directory —
    // which, since the output lives inside public/, means public/widget/public.
    publicDir: false,

    build: {
        outDir: 'public/widget',
        emptyOutDir: true,
        target: 'es2018',
        lib: {
            entry: 'resources/widget/index.ts',
            name: 'BuggieWidget',
            formats: ['iife'],
            fileName: () => 'buggie.js',
        },
        rollupOptions: {
            output: { inlineDynamicImports: true, extend: true },
        },
    },
});
