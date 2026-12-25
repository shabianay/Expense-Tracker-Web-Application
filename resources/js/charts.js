// Chart.js untuk halaman Charts (bulanan & tahunan), dibundel oleh Vite.
// Sebelumnya dimuat dari CDN jsDelivr tanpa SRI; sekarang dari server sendiri dan hanya
// bagian yang dipakai (doughnut + bar), jadi lebih kecil.
//
// Di layout, skrip ini dimuat SEBELUM app.js (Alpine), supaya window.Chart sudah ada
// saat komponen Alpine di halaman Charts menggambar grafik.
import {
    ArcElement,
    BarController,
    BarElement,
    CategoryScale,
    Chart,
    DoughnutController,
    LinearScale,
    Tooltip,
} from 'chart.js';

Chart.register(ArcElement, BarController, BarElement, CategoryScale, DoughnutController, LinearScale, Tooltip);

window.Chart = Chart;
