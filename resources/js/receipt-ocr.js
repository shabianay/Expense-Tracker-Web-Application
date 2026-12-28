// OCR struk di perangkat pengguna (Tesseract, WebAssembly). Semua file mesin dilayani dari
// server sendiri lewat Vite; tanpa opsi path di bawah, Tesseract.js mengunduhnya dari CDN.
import { createWorker, OEM, PSM } from 'tesseract.js';
import coreUrl from 'tesseract.js-core/tesseract-core-simd-lstm.wasm.js?url';
import workerUrl from 'tesseract.js/dist/worker.min.js?url';
import languageUrl from '@tesseract.js-data/ind/4.0.0_best_int/ind.traineddata.gz?url';

const absolute = (url) => new URL(url, window.location.href).href;

// Lebar isi struk (px) dan kehalusan tiap pembacaan. Beda ukuran membuat salah bacanya juga beda,
// jadi nominal yang sama di dua pembacaan hampir pasti benar.
const PASSES = [
    { width: 1000, blur: 1 },
    { width: 1300, blur: 1 },
    { width: 1300, blur: 2 },
];

/** Membaca foto struk beberapa kali. Hasil: teks tiap pembacaan, dicocokkan di server (ReceiptParser). */
export async function readReceipt(file, onProgress = () => {}) {
    const bitmap = await createImageBitmap(file);
    let worker = null;
    let done = 0;
    const steps = PASSES.length + 1;

    try {
        const paper = findPaper(bitmap);
        const pages = paper ? [flatten(bitmap, paper), bitmap] : [bitmap];
        worker = await startWorker((percent) => onProgress(
            Math.min(99, Math.round((Math.min(done, steps - 1) * 100 + percent) / steps)),
        ));
        await worker.setParameters({
            tessedit_pageseg_mode: PSM.SINGLE_BLOCK, // baris utuh; mode lain membuang baris tanggal di antara garis putus-putus
            preserve_interword_spaces: '1',
            user_defined_dpi: '300',
        });
        const read = async (page, view, pass) => {
            const { data } = await worker.recognize(prepareImage(page, view, pass), {}, { text: true, blocks: true });
            done++;
            return { text: readableLines(data), score: legibility(data) };
        };

        const readings = [];
        for (const page of pages) {
            const straight = findView(page);
            let view = straight;
            let first = await read(page, view, PASSES[0]);
            if (!totalOf(first.text)) {
                // Arah baris sudah ketemu, tapi teksnya bisa terbalik (180) atau rebah (90 / 270).
                for (const turn of [180, 90, 270]) {
                    const turned = findView(page, straight.angle + turn);
                    const other = await read(page, turned, PASSES[0]);
                    if (other.score > first.score) [view, first] = [turned, other];
                    if (totalOf(first.text)) break;
                }
            }
            readings.push(first.text);
            for (const pass of PASSES.slice(1)) {
                if (isConfirmed(readings)) return readings;
                readings.push((await read(page, view, pass)).text);
            }
            if (isConfirmed(readings)) break; // belum pasti: mungkin tepi kertas salah tebak, baca juga foto utuh
        }
        return readings.filter((text) => text.trim());
    } finally {
        bitmap.close();
        await worker?.terminate();
    }
}

const numbersIn = (line) => (line.match(/\d{1,3}(?:[.,] ?\d{3})+|\d{3,}/g) ?? []).map((number) => number.replace(/\D/g, ''));

/** Angka di baris "Total ...", atau null. Penentuan akhirnya tetap di server. */
function totalOf(text) {
    const line = text.split('\n').findLast((row) => /\bt[o0][tr]a[l1i|]\b/i.test(row) && numbersIn(row).length
        && !/sub ?-?t[o0]ta|t[o0]ta[l1i|] (item|qty|dis|hemat|barang)/i.test(row));
    return line ? numbersIn(line).at(-1) : null;
}

/** Total sudah pasti: sama di dua pembacaan, atau = tunai - kembalian. */
function isConfirmed(readings) {
    const totals = readings.map(totalOf).filter(Boolean);
    return totals.some((total, i) => totals.indexOf(total) !== i)
        || readings.some((text) => {
            const total = totalOf(text);
            if (!total) return false;
            const lines = text.split('\n').map(numbersIn).filter((numbers) => numbers.length);
            const after = lines.slice(lines.findLastIndex((numbers) => numbers.includes(total)) + 1);
            return after[0]?.at(-1) - after[1]?.at(-1) === Number(total);
        });
}

const linesOf = (data) => (data.blocks ?? []).flatMap((block) => block.paragraphs).flatMap((paragraph) => paragraph.lines);

/** Jumlah huruf pada kata yang terbaca jelas; teks terbalik atau rebah hampir tidak punya. */
const legibility = (data) => linesOf(data).flatMap((line) => line.words)
    .filter((word) => word.confidence >= 75 && /[\p{L}\d]{3}/u.test(word.text))
    .reduce((sum, word) => sum + word.text.length, 0);

/** Logo, jari, dan latar terbaca sebagai huruf acak dengan keyakinan rendah: buang barisnya. */
function readableLines(data) {
    // Baris total dan tanggal selalu disimpan; server memeriksa lagi apakah nilainya masuk akal.
    const important = /t[o0]ta[l1i|]|\d{1,2}[-/.]\d{1,2}[-/.]\d{2}|\d{1,2}:\d{2}/i;
    return linesOf(data).filter((line) => line.confidence >= 50 || important.test(line.text))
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

function makeCanvas(width, height) {
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(width));
    canvas.height = Math.max(1, Math.round(height));
    const context = canvas.getContext('2d', { willReadFrequently: true });
    context.imageSmoothingQuality = 'high'; // tanpa ini, foto 10 MP yang diperkecil penuh bintik
    context.fillStyle = '#fff'; // PNG transparan
    context.fillRect(0, 0, canvas.width, canvas.height);
    return { canvas, context, width: canvas.width, height: canvas.height };
}

/** Isi canvas ditambah versi abu-abunya (0-255). */
function withGray(target) {
    const pixels = target.context.getImageData(0, 0, target.width, target.height);
    const gray = new Float32Array(target.width * target.height);
    for (let i = 0; i < gray.length; i++) {
        gray[i] = 0.299 * pixels.data[i * 4] + 0.587 * pixels.data[i * 4 + 1] + 0.114 * pixels.data[i * 4 + 2];
    }
    return { ...target, pixels, gray };
}

function drawScaled(source, scale) {
    const target = makeCanvas(source.width * scale, source.height * scale);
    target.context.drawImage(source, 0, 0, target.width, target.height);
    return withGray(target);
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

/** Nilai terbesar (sign 1) atau terkecil (sign -1) di kotak sekitar tiap piksel. */
function extreme(source, width, height, radius, sign) {
    const pass = (from, size, step, count, jump) => {
        const to = new Float32Array(from.length);
        for (let line = 0; line < count; line++) {
            for (let i = 0; i < size; i++) {
                let value = -Infinity;
                for (let j = Math.max(0, i - radius); j <= Math.min(size - 1, i + radius); j++) {
                    value = Math.max(value, sign * from[line * jump + j * step]);
                }
                to[line * jump + i * step] = sign * value;
            }
        }
        return to;
    };
    return pass(pass(source, width, 1, height, width), height, width, width, 1);
}

const cross = (o, a, b) => (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0]);
const areaOf = (points) => Math.abs(points.reduce((sum, [x, y], i) => {
    const [nextX, nextY] = points[(i + 1) % points.length];
    return sum + x * nextY - nextX * y;
}, 0)) / 2;

function convexHull(points) {
    points.sort((a, b) => a[0] - b[0] || a[1] - b[1]);
    const half = (list) => {
        const chain = [];
        for (const point of list) {
            while (chain.length > 1 && cross(chain.at(-2), chain.at(-1), point) <= 0) chain.pop();
            chain.push(point);
        }
        return chain.slice(0, -1);
    };
    return [...half(points), ...half([...points].reverse())];
}

/**
 * Empat sudut kertas (koordinat foto), atau null kalau tepinya tidak jelas. Kertas adalah daerah
 * terang yang bentuknya segi empat; batas terangnya dicoba beberapa kali karena tiap meja berbeda.
 */
function findPaper(bitmap) {
    const scale = 360 / Math.max(bitmap.width, bitmap.height);
    const { gray, width, height } = drawScaled(bitmap, scale);
    const plain = boxMean(extreme(extreme(gray, width, height, 5, 1), width, height, 5, -1), width, height, 1); // teksnya hilang
    const sorted = Float32Array.from(plain).sort();
    const low = sorted[Math.floor(sorted.length * 0.02)];
    const high = sorted[Math.floor(sorted.length * 0.98)];
    let best = null;

    for (let level = 0.3; level < 0.92; level += 0.06) {
        const limit = low + (high - low) * level;
        const seen = new Uint8Array(plain.length);
        for (let start = 0; start < plain.length; start++) {
            if (seen[start] || plain[start] < limit) continue;
            const stack = [start];
            const edge = [];
            let size = 0;
            seen[start] = 1;
            while (stack.length) {
                const i = stack.pop();
                const x = i % width;
                const y = (i - x) / width;
                size++;
                let inside = 0;
                for (const [near, valid] of [[i - 1, x > 0], [i + 1, x < width - 1], [i - width, y > 0], [i + width, y < height - 1]]) {
                    if (!valid || plain[near] < limit) continue;
                    inside++;
                    if (!seen[near]) {
                        seen[near] = 1;
                        stack.push(near);
                    }
                }
                if (inside < 4) edge.push([x, y]);
            }
            if (size < plain.length * 0.06) continue;

            const hull = convexHull(edge);
            const hullArea = areaOf(hull);
            const corners = [...hull];
            while (corners.length > 4) {
                const cost = corners.map((point, i) => areaOf([corners.at(i - 1), point, corners[(i + 1) % corners.length]]));
                corners.splice(cost.indexOf(Math.min(...cost)), 1);
            }
            const area = areaOf(corners);
            const isRectangle = corners.length === 4 && size > hullArea * 0.9 && area > hullArea * 0.95;
            if (isRectangle && area < plain.length * 0.93 && (!best || area > best.area)) best = { area, corners };
        }
    }
    return best && best.corners.map(([x, y]) => [(x + 0.5) / scale, (y + 0.5) / scale]);
}

/** Kertas dari foto yang diambil menyamping, ditarik jadi persegi panjang tegak lurus. */
function flatten(bitmap, corners) {
    const distance = (a, b) => Math.hypot(a[0] - b[0], a[1] - b[1]);
    const [a, b, c, d] = corners;
    let width = Math.max(distance(a, b), distance(c, d));
    let height = Math.max(distance(b, c), distance(d, a));
    const scale = Math.min(2, 1500 / Math.min(width, height), 3600 / Math.max(width, height));
    width = Math.round(width * scale);
    height = Math.round(height * scale);

    const sourceScale = Math.min(1, scale);
    const source = drawScaled(bitmap, sourceScale);
    const [p0, p1, p2, p3] = corners.map(([x, y]) => [x * sourceScale, y * sourceScale]);
    // Homografi persegi satuan -> segi empat
    const [dx1, dy1, dx2, dy2] = [p1[0] - p2[0], p1[1] - p2[1], p3[0] - p2[0], p3[1] - p2[1]];
    const [sx, sy] = [p0[0] - p1[0] + p2[0] - p3[0], p0[1] - p1[1] + p2[1] - p3[1]];
    const divisor = dx1 * dy2 - dx2 * dy1;
    const g = (sx * dy2 - dx2 * sy) / divisor;
    const h = (dx1 * sy - sx * dy1) / divisor;

    const target = makeCanvas(width, height);
    const pixels = target.context.getImageData(0, 0, width, height);
    const margin = 0.012; // buang tepi kertas
    for (let y = 0; y < height; y++) {
        const v = margin + (1 - 2 * margin) * y / height;
        for (let x = 0; x < width; x++) {
            const u = margin + (1 - 2 * margin) * x / width;
            const w = g * u + h * v + 1;
            const fromX = ((p1[0] - p0[0] + g * p1[0]) * u + (p3[0] - p0[0] + h * p3[0]) * v + p0[0]) / w;
            const fromY = ((p1[1] - p0[1] + g * p1[1]) * u + (p3[1] - p0[1] + h * p3[1]) * v + p0[1]) / w;
            const left = Math.max(0, Math.min(source.width - 2, Math.floor(fromX)));
            const top = Math.max(0, Math.min(source.height - 2, Math.floor(fromY)));
            const partX = Math.max(0, Math.min(1, fromX - left));
            const partY = Math.max(0, Math.min(1, fromY - top));
            const i = top * source.width + left;
            const value = (source.gray[i] * (1 - partX) + source.gray[i + 1] * partX) * (1 - partY)
                + (source.gray[i + source.width] * (1 - partX) + source.gray[i + source.width + 1] * partX) * partY;
            const o = (y * width + x) * 4;
            pixels.data[o] = pixels.data[o + 1] = pixels.data[o + 2] = value;
        }
    }
    target.context.putImageData(pixels, 0, 0);
    return target.canvas;
}

/**
 * Sudut putar (derajat) yang membuat baris teks mendatar, dan kotak yang memuat teksnya.
 * Tanpa `angle`, semua arah dicoba: baris teks membentuk pola gelap-terang paling tajam.
 */
function findView(page, angle = null) {
    const scale = 800 / Math.max(page.width, page.height);
    const image = drawScaled(page, scale);
    const { width, height } = image;
    const ink = inkMap(image, 1);
    const points = [];
    const border = Math.round(Math.min(width, height) * 0.03); // sisa tepi kertas bukan baris teks
    for (let y = border; y < height - border; y++) {
        for (let x = border; x < width - border; x++) {
            const weight = ink[y * width + x];
            if (weight > 0.2) points.push(x - width / 2, y - height / 2, weight);
        }
    }
    const project = (degrees, vertical) => {
        const sin = Math.sin(degrees * Math.PI / 180);
        const cos = Math.cos(degrees * Math.PI / 180);
        const sums = new Float64Array(1200);
        for (let i = 0; i < points.length; i += 3) {
            const at = vertical ? points[i] * sin + points[i + 1] * cos : points[i] * cos - points[i + 1] * sin;
            // Dibagi ke dua baris terdekat; kalau dibulatkan, kisi piksel membuat sudut 45 derajat selalu menang.
            const bin = Math.floor(at);
            sums[bin + 600] += points[i + 2] * (1 - at + bin);
            sums[bin + 601] += points[i + 2] * (at - bin);
        }
        return sums;
    };
    const sharpness = (degrees) => {
        const rows = project(degrees, true);
        let score = 0;
        for (let i = 1; i < rows.length; i++) score += (rows[i] - rows[i - 1]) ** 2;
        return score;
    };
    if (angle === null) {
        let best = -1;
        const search = (from, to, step) => {
            for (let degrees = from; degrees <= to; degrees += step) {
                const score = sharpness(degrees);
                if (score > best) [best, angle] = [score, degrees];
            }
        };
        search(-89, 90, 1);
        search(angle - 0.75, angle + 0.75, 0.25);
    }

    // Kotak teks: buang 0,3% tinta terluar di tiap sisi, lalu beri jarak.
    const span = (sums) => {
        const total = sums.reduce((sum, value) => sum + value, 0);
        let from = 0;
        let to = sums.length - 1;
        for (let sum = sums[from]; sum < total * 0.003 && from < to;) sum += sums[++from];
        for (let sum = sums[to]; sum < total * 0.003 && to > from;) sum += sums[--to];
        return [(from - 600 - 14) / scale, (to - 600 + 14) / scale];
    };
    const [left, right] = span(project(angle, false));
    const [top, bottom] = span(project(angle, true));
    return { angle, left, right, top, bottom };
}

/** Teks tegak dan mendatar selebar `width`, hitam di atas putih tanpa bayangan. */
function prepareImage(page, { angle, left, right, top, bottom }, { width, blur }) {
    const scale = Math.min(width / (right - left), 4500 / (bottom - top), 3);
    const target = makeCanvas((right - left) * scale, (bottom - top) * scale);
    target.context.scale(scale, scale);
    target.context.translate(-left, -top);
    target.context.rotate(angle * Math.PI / 180);
    target.context.drawImage(page, -page.width / 2, -page.height / 2);
    const image = withGray(target);
    const ink = inkMap(image, blur);
    const rgba = image.pixels.data;
    for (let i = 0; i < ink.length; i++) {
        rgba[i * 4] = rgba[i * 4 + 1] = rgba[i * 4 + 2] = 255 * (1 - ink[i]);
    }
    image.context.putImageData(image.pixels, 0, 0);
    return image.canvas;
}
