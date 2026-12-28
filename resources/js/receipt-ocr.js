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
    const photo = await loadPhoto(file);
    let worker = null;
    let done = 0;
    const steps = PASSES.length + 1;

    try {
        const { corners, only } = findPaper(photo);
        const pages = [corners && flatten(photo, corners), only, photo].filter(Boolean).slice(0, 2);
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
            if (!isUpright(first.text)) {
                // Arah baris sudah ketemu, tapi teksnya bisa terbalik (180) atau rebah (90 / 270).
                for (const turn of [180, 90, 270]) {
                    const turned = findView(page, straight.angle + turn);
                    const other = await read(page, turned, PASSES[0]);
                    if (other.score > first.score) [view, first] = [turned, other];
                    if (isUpright(first.text)) break;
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

/** Ada total, atau beberapa kata khas struk: arah fotonya pasti sudah benar. */
const isUpright = (text) => Boolean(totalOf(text))
    || new Set(text.toLowerCase().match(/\b(subtotal|total|tunai|cash|kembali|kembalian|bayar|transfer|qris|debit|kasir|order|nota|waktu|tanggal|jalan|telp|npwp|terima|kasih|item)\b/g)).size >= 3;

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

/** Foto diperkecil dulu: kamera 64 MP memakan 250 MB lebih kalau diolah utuh. */
async function loadPhoto(file) {
    const bitmap = await createImageBitmap(file);
    const { canvas } = drawScaled(bitmap, Math.min(1, 3200 / Math.max(bitmap.width, bitmap.height)));
    bitmap.close();
    return canvas;
}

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
 * Terang kertas di tiap piksel, seolah tidak ada tulisan: titik tergelap dihapus dengan mengambil
 * yang paling terang di sekitarnya. Tepi bayangan tetap tajam, jadi huruf di sana tidak ikut hilang.
 */
function paperLight(smooth, width, height) {
    const cell = 4;
    const columns = Math.ceil(width / cell);
    const rows = Math.ceil(height / cell);
    const small = new Float32Array(columns * rows);
    for (let y = 0; y < height; y++) {
        for (let x = 0; x < width; x++) {
            const i = Math.floor(y / cell) * columns + Math.floor(x / cell);
            small[i] = Math.max(small[i], smooth[y * width + x]);
        }
    }
    const radius = Math.max(2, Math.round(width / 330));
    const light = boxMean(extreme(extreme(small, columns, rows, radius, 1), columns, rows, radius, -1), columns, rows, 1);
    const full = new Float32Array(width * height);
    for (let y = 0; y < height; y++) {
        const atY = Math.max(0, Math.min(rows - 1, (y + 0.5) / cell - 0.5));
        const top = Math.floor(atY) * columns;
        const bottom = Math.min(rows - 1, Math.floor(atY) + 1) * columns;
        for (let x = 0; x < width; x++) {
            const atX = Math.max(0, Math.min(columns - 1, (x + 0.5) / cell - 0.5));
            const left = Math.floor(atX);
            const right = Math.min(columns - 1, left + 1);
            const partX = atX - left;
            const partY = atY % 1;
            full[y * width + x] = (light[top + left] * (1 - partX) + light[top + right] * partX) * (1 - partY)
                + (light[bottom + left] * (1 - partX) + light[bottom + right] * partX) * partY;
        }
    }
    return full;
}

/**
 * Kegelapan tinta 0-1 relatif terhadap kertas di sekitarnya, jadi bayangan tidak berpengaruh.
 * Daerah yang jauh lebih gelap dari kertas (meja, jari) dianggap kosong.
 */
function inkMap({ gray, width, height }, blur) {
    const smooth = boxMean(boxMean(gray, width, height, blur), width, height, blur);
    const light = paperLight(smooth, width, height);
    const paper = Float32Array.from(light).sort()[Math.floor(light.length * 0.9)];
    const ink = new Float32Array(gray.length);
    for (let i = 0; i < ink.length; i++) {
        ink[i] = light[i] < paper * 0.35 ? 0 : Math.max(0, Math.min(1, (0.88 - smooth[i] / light[i]) * 2.5));
    }
    // Tinta pudar ditebalkan sampai sehitam struk biasa.
    const strokes = ink.filter((value) => value > 0.15).sort();
    const gain = Math.max(1, Math.min(3, 0.95 / (strokes[Math.floor(strokes.length * 0.7)] ?? 1)));
    return ink.map((value) => Math.min(1, value * gain));
}

/**
 * Menyisakan coretan seukuran huruf. Yang terlalu besar (tepi meja, bayangan, logo) dan garis
 * putus-putus pemisah dibuang: keduanya membuat baris di dekatnya salah baca.
 */
function keepLetters(ink, width, height, tallest) {
    const seen = new Uint8Array(ink.length);
    const dashes = [];
    const erase = (members) => {
        for (const i of members) {
            for (const near of [i, i - 1, i + 1, i - width, i + width]) if (ink[near] < 0.25 || near === i) ink[near] = 0;
        }
    };
    for (let start = 0; start < ink.length; start++) {
        if (seen[start] || ink[start] < 0.25) continue;
        const members = [start];
        let [left, right, top, bottom] = [width, 0, height, 0];
        seen[start] = 1;
        for (let n = 0; n < members.length; n++) {
            const i = members[n];
            const x = i % width;
            const y = (i - x) / width;
            left = Math.min(left, x);
            right = Math.max(right, x);
            top = Math.min(top, y);
            bottom = Math.max(bottom, y);
            for (const near of [x > 0 ? i - 1 : i, x < width - 1 ? i + 1 : i, i - width, i + width]) {
                if (near >= 0 && near < ink.length && !seen[near] && ink[near] >= 0.25) {
                    seen[near] = 1;
                    members.push(near);
                }
            }
        }
        const [wide, tall] = [right - left + 1, bottom - top + 1];
        if (tall > tallest || wide > tallest * 4) erase(members);
        else if (tall < tallest * 0.14 && wide > tall * 1.3) dashes.push({ members, x: (left + right) / 2, y: (top + bottom) / 2, wide });
    }
    // Tanda hubung biasa (tanggal, nomor) sendirian; garis pemisah punya tetangga di kiri dan kanannya.
    for (const dash of dashes) {
        const row = dashes.filter((other) => Math.abs(other.x - dash.x) < tallest * 2.5 && Math.abs(other.y - dash.y) < tallest * 0.12);
        if (row.length >= 6) erase(dash.members);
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

const turned = ([x, y], degrees) => {
    const cos = Math.cos(degrees * Math.PI / 180);
    const sin = Math.sin(degrees * Math.PI / 180);
    return [x * cos + y * sin, y * cos - x * sin];
};

/** Persegi panjang miring terkecil yang memuat semua titik. */
function tightBox(hull) {
    let best = null;
    for (let angle = 0; angle < 90; angle++) {
        const points = hull.map((point) => turned(point, angle));
        const [xs, ys] = [points.map(([x]) => x), points.map(([, y]) => y)];
        const [left, right, top, bottom] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
        const area = (right - left) * (bottom - top);
        if (!best || area < best.area) {
            best = { angle, area, corners: [[left, top], [right, top], [right, bottom], [left, bottom]].map((point) => turned(point, -angle)) };
        }
    }
    return best;
}

/**
 * Membuang tonjolan: benda terang yang menempel di kertas (logam, meja putih). Pada arah sisi kertas,
 * baris atau kolom yang jauh lebih pendek dari kertasnya bukan bagian kertas.
 */
function trimBulges(members, hull, width) {
    const { angle } = tightBox(hull);
    const turn = (point) => turned(point, angle).map(Math.round);
    let points = members.map((i) => [i % width, Math.floor(i / width)]);
    for (const axis of [0, 1]) {
        const counts = new Map();
        for (const point of points) {
            const line = turn(point)[axis];
            counts.set(line, (counts.get(line) ?? 0) + 1);
        }
        const sorted = [...counts.values()].sort((a, b) => a - b);
        const usual = sorted[Math.floor(sorted.length * 0.7)];
        points = points.filter((point) => counts.get(turn(point)[axis]) > usual * 0.55);
    }
    return [points, convexHull([...points])];
}

/**
 * Kertas adalah daerah terang yang utuh; batas terangnya dicoba beberapa kali karena tiap meja berbeda.
 * `corners`: empat sudutnya kalau berbentuk segi empat. `only`: foto yang isinya tinggal kertas,
 * untuk kertas yang melengkung atau terpotong. Keduanya null kalau kertasnya tidak jelas.
 */
function findPaper(photo) {
    const scale = 360 / Math.max(photo.width, photo.height);
    const { gray, width, height } = drawScaled(photo, scale);
    const plain = boxMean(extreme(extreme(gray, width, height, 5, 1), width, height, 5, -1), width, height, 1); // teksnya hilang
    const sorted = Float32Array.from(plain).sort();
    const low = sorted[Math.floor(sorted.length * 0.02)];
    const high = sorted[Math.floor(sorted.length * 0.98)];
    let best = null;
    let shape = null;

    for (let level = 0.3; level < 0.92; level += 0.06) {
        const limit = low + (high - low) * level;
        const seen = new Uint8Array(plain.length);
        for (let start = 0; start < plain.length; start++) {
            if (seen[start] || plain[start] < limit) continue;
            const stack = [start];
            const edge = [];
            const members = [];
            seen[start] = 1;
            while (stack.length) {
                const i = stack.pop();
                const x = i % width;
                const y = (i - x) / width;
                members.push(i);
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
            if (members.length < plain.length * 0.06) continue;

            const outline = convexHull(edge);
            for (const [part, hull] of [[members, outline], trimBulges(members, outline, width)]) {
                const size = part.length;
                const hullArea = areaOf(hull);
                if (size < plain.length * 0.06 || size > plain.length * 0.93 || size < hullArea * 0.88) continue;
                // Bentuk paling utuh yang menang: kalau latar ikut terbawa, tepinya jadi berlekuk.
                const merit = Math.min(1, size / hullArea) ** 12 * size;
                if (!shape || merit > shape.merit) shape = { merit, hull };

                const corners = [...hull];
                while (corners.length > 4) {
                    const cost = corners.map((point, i) => areaOf([corners.at(i - 1), point, corners[(i + 1) % corners.length]]));
                    corners.splice(cost.indexOf(Math.min(...cost)), 1);
                }
                const isRectangle = corners.length === 4 && areaOf(corners) > hullArea * 0.95;
                if (isRectangle && (!best || merit > best.merit)) best = { merit, corners };
            }
        }
    }
    return {
        corners: best && best.corners.map(([x, y]) => [(x + 0.5) / scale, (y + 0.5) / scale]),
        only: shape && keepOnly(photo, shape.hull, plain, width, height),
    };
}

/** Menutup semua di luar kertas dengan warna kertas di dekatnya, supaya tepinya tidak jadi garis. */
function keepOnly(photo, hull, plain, width, height) {
    // Sudut kertas yang gelap karena bayangan tangan ikut diambil lagi, asal bentuknya memang hampir persegi.
    const box = tightBox(hull);
    if (areaOf(hull) > box.area * 0.85) hull = box.corners;
    const mask = new Float32Array(width * height);
    let sum = 0;
    let count = 0;
    for (let i = 0; i < mask.length; i++) {
        const point = [i % width, Math.floor(i / width)];
        if (!hull.every((corner, n) => cross(corner, hull[(n + 1) % hull.length], point) >= 0)) continue;
        mask[i] = 1;
        sum += plain[i];
        count++;
    }
    const inner = extreme(mask, width, height, 2, -1);
    const light = boxMean(plain.map((value, i) => value * inner[i]), width, height, 40);
    const share = boxMean(inner, width, height, 40);
    const average = sum / count;

    const cover = makeCanvas(width, height);
    const pixels = cover.context.createImageData(width, height);
    for (let i = 0; i < mask.length; i++) {
        pixels.data.fill(share[i] > 0.02 ? light[i] / share[i] : average, i * 4, i * 4 + 3);
        pixels.data[i * 4 + 3] = 255 * (1 - inner[i]);
    }
    cover.context.putImageData(pixels, 0, 0);
    const page = drawScaled(photo, 1);
    page.context.drawImage(cover.canvas, 0, 0, page.width, page.height);
    return page.canvas;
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
    const ink = keepLetters(inkMap(image, 1), width, height, 45);
    const points = [];
    const border = Math.round(Math.min(width, height) * 0.03); // sisa tepi kertas bukan baris teks
    for (let y = border; y < height - border; y++) {
        for (let x = border; x < width - border; x++) {
            const weight = ink[y * width + x];
            if (weight >= 0.25) points.push(x - width / 2, y - height / 2, weight);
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

    // Kotak teks: buang 0,1% tinta terluar di tiap sisi, lalu beri jarak.
    const span = (sums) => {
        const total = sums.reduce((sum, value) => sum + value, 0);
        let from = 0;
        let to = sums.length - 1;
        for (let sum = sums[from]; sum < total * 0.001 && from < to;) sum += sums[++from];
        for (let sum = sums[to]; sum < total * 0.001 && to > from;) sum += sums[--to];
        return [(from - 600 - 20) / scale, (to - 600 + 20) / scale];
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
    const ink = keepLetters(inkMap(image, blur), image.width, image.height, image.width * 0.09);
    const rgba = image.pixels.data;
    for (let i = 0; i < ink.length; i++) {
        rgba[i * 4] = rgba[i * 4 + 1] = rgba[i * 4 + 2] = 255 * (1 - ink[i]);
    }
    image.context.putImageData(image.pixels, 0, 0);
    return image.canvas;
}
