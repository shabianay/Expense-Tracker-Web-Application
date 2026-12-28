// OCR struk di perangkat pengguna (Tesseract, WebAssembly). Semua file mesin dilayani dari
// server sendiri lewat Vite; tanpa opsi path di bawah, Tesseract.js mengunduhnya dari CDN.
import { createWorker, OEM, PSM } from 'tesseract.js';
import coreUrl from 'tesseract.js-core/tesseract-core-simd-lstm.wasm.js?url';
import workerUrl from 'tesseract.js/dist/worker.min.js?url';
import languageUrl from '@tesseract.js-data/ind/4.0.0_best_int/ind.traineddata.gz?url';

const absolute = (url) => new URL(url, window.location.href).href;

// Ukuran sisi panjang (px) dan kehalusan tiap percobaan. Tidak ada satu setelan yang cocok untuk
// semua foto: struk yang jauh butuh detail, foto dekat / foto layar butuh dihaluskan.
const ATTEMPTS = [
    { longest: 1800, blur: 1 },
    { longest: 1300, blur: 1 },
    { longest: 2400, blur: 2 },
];

export async function readReceipt(file, onProgress = () => {}) {
    const bitmap = await createImageBitmap(file);
    let attempt = 0;
    let worker = null;

    try {
        const angle = findSkew(bitmap);
        worker = await startWorker((percent) => onProgress(
            Math.round((attempt * 100 + percent) / ATTEMPTS.length),
        ));
        await worker.setParameters({
            tessedit_pageseg_mode: PSM.SINGLE_BLOCK, // baris utuh; mode lain membuang baris tanggal di antara garis putus-putus
            preserve_interword_spaces: '1',
            user_defined_dpi: '300',
        });

        let best = { text: '', confidence: -1 };
        for (; attempt < ATTEMPTS.length; attempt++) {
            const image = prepareImage(bitmap, angle, ATTEMPTS[attempt]);
            const { data } = await worker.recognize(image, {}, { text: true, blocks: true });
            const text = readableLines(data);
            if (hasTotal(text)) return text;
            if (data.confidence > best.confidence) best = { text, confidence: data.confidence };
        }
        return best.text;
    } finally {
        bitmap.close();
        await worker?.terminate();
    }
}

/** Baris "Total ..." yang ada nominalnya. Penentuan akhirnya tetap di server (ReceiptParser). */
const hasTotal = (text) => text.split('\n').some((line) => /\bt[o0]ta[l1i|]\b.*\d[.,]?\d{2}/i.test(line)
    && !/sub ?-?t[o0]ta|t[o0]ta[l1i|] (item|qty|dis|hemat|barang)/i.test(line));

/** Logo, jari, dan latar terbaca sebagai huruf acak dengan keyakinan rendah: buang barisnya. */
function readableLines(data) {
    const lines = (data.blocks ?? []).flatMap((block) => block.paragraphs).flatMap((paragraph) => paragraph.lines);
    // Baris total dan tanggal selalu disimpan; server memeriksa lagi apakah nilainya masuk akal.
    const important = /t[o0]ta[l1i|]|\d{1,2}[-/.]\d{1,2}[-/.]\d{2}|\d{1,2}:\d{2}/i;
    return lines.filter((line) => line.confidence >= 50 || important.test(line.text))
        .map((line) => line.text.trim()).join('\n');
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

/** Gambar abu-abu (0-255) dari foto, diputar sebesar `angle` derajat. */
function drawGray(bitmap, longest, angle = 0) {
    const scale = longest / Math.max(bitmap.width, bitmap.height);
    const width = Math.round(bitmap.width * scale);
    const height = Math.round(bitmap.height * scale);
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.imageSmoothingQuality = 'high'; // tanpa ini, foto 10 MP yang diperkecil penuh bintik
    context.fillStyle = '#fff'; // PNG transparan
    context.fillRect(0, 0, width, height);
    context.translate(width / 2, height / 2);
    context.rotate(angle * Math.PI / 180);
    context.drawImage(bitmap, -width / 2, -height / 2, width, height);

    const pixels = context.getImageData(0, 0, width, height);
    const gray = new Float32Array(width * height);
    for (let i = 0; i < gray.length; i++) {
        gray[i] = 0.299 * pixels.data[i * 4] + 0.587 * pixels.data[i * 4 + 1] + 0.114 * pixels.data[i * 4 + 2];
    }
    return { canvas, context, pixels, gray, width, height };
}

/** Rata-rata kotak di sekitar tiap piksel (integral image). */
function boxMean(source, width, height, radius) {
    const stride = width + 1;
    const sums = new Float64Array(stride * (height + 1));
    for (let y = 0; y < height; y++) {
        let row = 0;
        for (let x = 0; x < width; x++) {
            row += source[y * width + x];
            sums[(y + 1) * stride + x + 1] = sums[y * stride + x + 1] + row;
        }
    }
    const mean = new Float32Array(width * height);
    for (let y = 0; y < height; y++) {
        const top = Math.max(0, y - radius);
        const bottom = Math.min(height, y + radius + 1);
        for (let x = 0; x < width; x++) {
            const left = Math.max(0, x - radius);
            const right = Math.min(width, x + radius + 1);
            const sum = sums[bottom * stride + right] - sums[top * stride + right]
                - sums[bottom * stride + left] + sums[top * stride + left];
            mean[y * width + x] = sum / ((bottom - top) * (right - left));
        }
    }
    return mean;
}

/**
 * Kegelapan tinta 0-1 relatif terhadap kertas di sekitarnya, jadi bayangan tidak berpengaruh.
 * Daerah yang jauh lebih gelap dari kertas (meja, jari) dianggap kosong.
 */
function inkMap({ gray, width, height }, blur) {
    const smooth = boxMean(boxMean(gray, width, height, blur), width, height, blur);
    const around = boxMean(gray, width, height, Math.max(12, Math.round(width / 25)));
    const paper = Float32Array.from(around).sort()[Math.floor(around.length * 0.9)];
    const ink = new Float32Array(gray.length);
    for (let i = 0; i < ink.length; i++) {
        ink[i] = around[i] < paper * 0.45 ? 0 : Math.max(0, Math.min(1, (0.92 - smooth[i] / around[i]) * 2.5));
    }
    return ink;
}

/** Kemiringan foto (derajat): sudut yang membuat baris teks paling rapi mendatar. */
function findSkew(bitmap) {
    const image = drawGray(bitmap, 800);
    const { width, height } = image;
    const ink = inkMap(image, 1);
    let best = { angle: 0, score: -1 };
    for (let angle = -10; angle <= 10; angle += 0.5) {
        const slope = Math.tan(angle * Math.PI / 180);
        const rows = new Float64Array(height);
        for (let y = 0; y < height; y++) {
            for (let x = 0; x < width; x += 2) {
                const row = Math.round(y + (x - width / 2) * slope);
                if (row >= 0 && row < height) rows[row] += ink[y * width + x];
            }
        }
        let score = 0;
        for (let y = 1; y < height; y++) score += (rows[y] - rows[y - 1]) ** 2;
        if (score > best.score) best = { angle, score };
    }
    return best.angle;
}

function prepareImage(bitmap, angle, { longest, blur }) {
    const image = drawGray(bitmap, longest, angle);
    const ink = inkMap(image, blur);
    const rgba = image.pixels.data;
    for (let i = 0; i < ink.length; i++) {
        rgba[i * 4] = rgba[i * 4 + 1] = rgba[i * 4 + 2] = 255 * (1 - ink[i]);
    }
    image.context.putImageData(image.pixels, 0, 0);
    return image.canvas;
}
