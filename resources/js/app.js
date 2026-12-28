import './bootstrap';

import Alpine from 'alpinejs';

// Mesin OCR (sekitar 5 MB) baru diunduh saat pengguna benar-benar memindai struk.
window.readReceipt = async (file, onProgress) =>
    (await import('./receipt-ocr.js')).readReceipt(file, onProgress);

window.Alpine = Alpine;

Alpine.start();
