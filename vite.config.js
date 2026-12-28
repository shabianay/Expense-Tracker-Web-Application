import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    build: {
        rollupOptions: {
            output: {
                // Tesseract mencari data bahasa dengan nama tetap "ind.traineddata.gz",
                // jadi hash-nya ditaruh di nama folder.
                assetFileNames: ({ names }) => names.some((name) => name.endsWith('.traineddata.gz'))
                    ? 'assets/ocr-[hash]/[name][extname]'
                    : 'assets/[name]-[hash][extname]',
            },
        },
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js', 'resources/js/charts.js'],
            refresh: true,
        }),
    ],
});
