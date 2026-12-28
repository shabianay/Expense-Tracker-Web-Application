// OCR struk di perangkat pengguna (Tesseract, WebAssembly). Semua file mesin dilayani dari
// server sendiri lewat Vite; tanpa opsi path di bawah, Tesseract.js mengunduhnya dari CDN.
import { createWorker, OEM, PSM } from 'tesseract.js';
import coreUrl from 'tesseract.js-core/tesseract-core-simd-lstm.wasm.js?url';
import workerUrl from 'tesseract.js/dist/worker.min.js?url';
import languageUrl from '@tesseract.js-data/ind/4.0.0_best_int/ind.traineddata.gz?url';

const absolute = (url) => new URL(url, window.location.href).href;

export async function readReceipt(file, onProgress = () => {}) {
    const image = await prepareImage(file);

    const worker = await startWorker(onProgress);

    try {
        await worker.setParameters({
            tessedit_pageseg_mode: PSM.SINGLE_BLOCK, // baris utuh; mode lain membuang baris tanggal di antara garis putus-putus
            preserve_interword_spaces: '1',
            user_defined_dpi: '300',
        });
        const result = await worker.recognize(image);
        return result.data.text;
    } finally {
        await worker.terminate();
    }
}

// createWorker() menggantung selamanya kalau file bahasa gagal dimuat; errornya hanya
// sampai ke errorHandler, jadi diteruskan lewat reject.
const startWorker = (onProgress) => new Promise((resolve, reject) => {
    createWorker('ind', OEM.LSTM_ONLY, {
        workerPath: absolute(workerUrl),
        corePath: absolute(coreUrl),
        langPath: absolute(languageUrl).replace(/\/[^/]*$/, ''),
        errorHandler: (error) => reject(new Error(String(error))),
        workerBlobURL: false,
        cacheMethod: 'none', // sudah di-cache browser (nama file memakai hash)
        logger: ({ status, progress }) => {
            if (status === 'recognizing text') onProgress(Math.round(progress * 100));
        },
    }).then(resolve, reject);
});

/** Ukuran yang pas untuk OCR, hitam-putih, dan bayangan / kertas redup diratakan. */
async function prepareImage(file) {
    const bitmap = await createImageBitmap(file);
    const longest = Math.max(bitmap.width, bitmap.height);
    const scale = Math.min(2400 / longest, Math.max(1, 1000 / bitmap.width));
    const width = Math.round(bitmap.width * scale);
    const height = Math.round(bitmap.height * scale);

    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.fillStyle = '#fff'; // PNG transparan
    context.fillRect(0, 0, width, height);
    context.drawImage(bitmap, 0, 0, width, height);
    bitmap.close();

    const pixels = context.getImageData(0, 0, width, height);
    flattenLighting(pixels.data, width, height);
    context.putImageData(pixels, 0, 0);
    return canvas;
}

/** Bagi tiap piksel dengan kecerahan rata-rata di sekitarnya (integral image). */
function flattenLighting(rgba, width, height) {
    const gray = new Uint8Array(width * height);
    const sums = new Float64Array((width + 1) * (height + 1));
    for (let y = 0; y < height; y++) {
        let row = 0;
        for (let x = 0; x < width; x++) {
            const i = y * width + x;
            gray[i] = 0.299 * rgba[i * 4] + 0.587 * rgba[i * 4 + 1] + 0.114 * rgba[i * 4 + 2];
            row += gray[i];
            sums[(y + 1) * (width + 1) + x + 1] = sums[y * (width + 1) + x + 1] + row;
        }
    }

    const radius = Math.max(15, Math.round(width / 30));
    for (let y = 0; y < height; y++) {
        const top = Math.max(0, y - radius);
        const bottom = Math.min(height, y + radius + 1);
        for (let x = 0; x < width; x++) {
            const left = Math.max(0, x - radius);
            const right = Math.min(width, x + radius + 1);
            const sum = sums[bottom * (width + 1) + right] - sums[top * (width + 1) + right]
                - sums[bottom * (width + 1) + left] + sums[top * (width + 1) + left];
            const mean = sum / ((bottom - top) * (right - left)) || 1;
            // Kertas -> putih, tinta (jauh lebih gelap dari sekitarnya) -> hitam.
            const value = Math.max(0, Math.min(255, (gray[y * width + x] / mean - 0.5) * 2.4 * 255));
            const o = (y * width + x) * 4;
            rgba[o] = rgba[o + 1] = rgba[o + 2] = value;
        }
    }
}
