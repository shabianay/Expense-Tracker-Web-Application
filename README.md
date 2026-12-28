# Expense Tracker Web Application

Aplikasi pencatatan pemasukan dan pengeluaran berbasis Laravel. Project ini dibuat dengan tampilan mobile-first untuk mencatat transaksi harian, mengelola kategori, melihat ringkasan dashboard, grafik, dan export data transaksi.

## Fitur

- Dashboard ringkasan saldo, pemasukan, dan pengeluaran per bulan
- Filter bulan dan tahun pada dashboard
- Daftar transaksi yang dikelompokkan per tanggal
- Ringkasan income dan expense harian pada daftar transaksi
- Tambah, edit, dan hapus transaksi
- Keypad angka custom untuk input nominal
- Kelola kategori income dan expense
- Reorder kategori
- Grafik breakdown kategori dan tren bulanan
- Laporan tahunan: total setahun, grafik & tabel per bulan, kategori setahun, export CSV setahun
- Export transaksi bulanan ke CSV
- Scan struk / nota: foto dibaca di perangkat (OCR), nominal, toko, tanggal, dan kategori terisi sendiri
- Rekap Notifikasi Uang: aplikasi Android membaca notifikasi m-banking & e-wallet lalu mencatat transaksinya
- Tampilan responsive/mobile-first menggunakan Tailwind CSS

## Tech Stack

- Laravel 12
- PHP 8.2+
- SQLite/MySQL
- Blade
- Alpine.js
- Tailwind CSS
- Vite
- Chart.js
- PHPUnit

## Struktur Utama

```text
app/Http/Controllers
├── DashboardController.php
├── TransactionController.php
├── CategoryController.php
├── ChartController.php
└── ExportController.php

app/Models
├── User.php
├── Category.php
└── Transaction.php

resources/views/app
├── dashboard.blade.php
├── transactions/
├── categories/
└── charts/
```

## Instalasi

1. Clone atau buka folder project.

2. Install dependency PHP.

```bash
composer install
```

3. Install dependency frontend.

```bash
npm install
```

4. Buat file environment.

```bash
cp .env.example .env
```

Untuk Windows PowerShell:

```powershell
Copy-Item .env.example .env
```

5. Generate application key.

```bash
php artisan key:generate
```

6. Siapkan database.

Jika menggunakan SQLite, buat file berikut:

```bash
touch database/database.sqlite
```

Untuk Windows PowerShell:

```powershell
New-Item -ItemType File database/database.sqlite
```

Lalu sesuaikan `.env`:

```env
DB_CONNECTION=sqlite
```

7. Jalankan migration dan seeder.

```bash
php artisan migrate --seed
```

8. Jalankan aplikasi.

```bash
composer run dev
```

Atau jalankan backend dan frontend secara terpisah:

```bash
php artisan serve
npm run dev
```

## Build Production

```bash
npm run build
```

## Deploy ke Server

Website berjalan di hosting DirectAdmin:

```text
~/domains/expensetracker.my.id/              clone repo ini (+ .env, storage/, vendor/)
~/domains/expensetracker.my.id/public_html/  document root, salinan isi public/
```

### Otomatis (GitHub Actions)

Setiap push ke `main` di-deploy oleh `.github/workflows/deploy.yml`:

1. **Test** di SQLite dan MariaDB 11.4 (sama dengan produksi). Kalau gagal, server tidak disentuh.
2. **Build** CSS/JS dan `vendor/` tanpa paket dev (server memakai Node 18 dan PHP tanpa `proc_open`).
3. **Deploy lewat SSH** (`scripts/deploy/remote-deploy.sh`): maintenance mode, simpan perubahan
   yang dibuat langsung di server ke `~/deploy-backups/`, `git reset` ke commit yang lolos test,
   ganti `vendor/`, salin `public/` ke `public_html/`, `migrate`, `optimize`, online lagi.
   Kalau ada langkah yang gagal, website tetap dinaikkan kembali (tidak tertahan di maintenance).

Perubahan yang hanya menyentuh `android/` atau file `.md` tidak memicu deploy.

**Jangan edit file langsung di server**: deploy berikutnya akan menimpanya
(cadangannya tetap tersimpan di `~/deploy-backups/`). Ubah di repo lalu push.

Secrets di GitHub (**Settings > Secrets and variables > Actions**):

| Secret | Isi |
|---|---|
| `SSH_PRIVATE_KEY` | Kunci deploy; public key-nya terdaftar di DirectAdmin > SSH Keys |
| `SSH_HOST`, `SSH_USER`, `SSH_PORT` | Alamat server SSH |
| `SSH_KNOWN_HOSTS` | Host key server, agar koneksi hanya ke server yang benar |

Deploy ulang manual: tab **Actions > Deploy website > Run workflow**. Centang *check only*
untuk hanya mengecek koneksi dan kondisi server tanpa mengubah apa pun.

Pengaturan `.env` di server yang disarankan:

```env
APP_ENV=production
APP_DEBUG=false
```

### Backup Database

`scripts/deploy/backup-db.sh` membuat backup MariaDB (`.sql.gz`) di server, di
`~/db-backups/expensetracker/` (di luar folder website, hanya bisa dibaca akun sendiri):

| Kapan | Nama file | Disimpan |
|---|---|---|
| Sebelum setiap deploy (deploy batal kalau backup gagal) | `expensetracker-pre-deploy-*.sql.gz` | 10 terakhir |
| Setiap hari jam 03:30 WIB (cron) | `expensetracker-daily-*.sql.gz` | 14 terakhir |

Setiap deploy menampilkan backup harian terakhir dan memberi peringatan kalau umurnya lebih dari 2 hari.

Cron harian (DirectAdmin > Cron Jobs, atau `crontab -e` lewat SSH):

```cron
30 3 * * * /bin/bash $HOME/domains/expensetracker.my.id/scripts/deploy/backup-db.sh daily 14 >> $HOME/domains/expensetracker.my.id/storage/logs/db-backup.log 2>&1 # expensetracker-db-backup
```

Backup manual: `bash ~/domains/expensetracker.my.id/scripts/deploy/backup-db.sh manual 5`

Restore (**menimpa isi database**; buat backup manual dulu):

```bash
php artisan down
gunzip -c ~/db-backups/expensetracker/expensetracker-daily-YYYYmmdd-HHMMSS.sql.gz | mariadb -u USER_DB -p NAMA_DATABASE
php artisan up
```

Backup ini tersimpan di server yang sama. Untuk cadangan di luar server, unduh sesekali
file terbaru dari `db-backups/expensetracker/` (DirectAdmin > File Manager).

## Scan Struk

Tombolnya ada di halaman tambah transaksi. OCR (Tesseract.js, bahasa Indonesia) berjalan di browser;
filenya (sekitar 5 MB, diunduh sekali saat pertama kali dipakai) dilayani dari server sendiri. Fotonya tidak
diunggah: hanya teksnya yang dikirim ke `POST /receipts/parse` untuk dicari total, tanggal, dan tokonya
(`app/Services/ReceiptParser.php`), dan teks itu tidak disimpan. Pengguna memeriksa dulu sebelum menyimpan.

## Rekap Notifikasi Uang

Hanya lewat aplikasi Android 1.3.0+ (browser tidak bisa membaca notifikasi). Halaman: `/notifications`.

1. Aplikasi menyaring di HP: hanya aplikasi di daftar, menyebut nominal Rp/IDR, dan bukan kode OTP.
2. Lolos saringan, dikirim ke `POST /api/notifications` memakai token perangkat (di server hanya hash-nya).
   Tanpa internet, notifikasi menunggu di antrean.
3. `app/Services/NotificationParser.php` menentukan hasilnya:
   - **jelas**: langsung jadi transaksi, kategori ditebak (`CategoryGuesser`, juga belajar dari catatan yang sama);
   - **ragu** (arah tidak jelas, isi saldo, nominal sama dalam 2 menit): masuk "Perlu ditinjau";
   - **promo, tagihan, gagal**: tidak disimpan.

Menambah aplikasi bank: isi nama paketnya di `config/money_apps.php` **dan** `android/.../MoneyApps.java`
(test memastikan keduanya sama), lalu rilis APK baru. Kalau hanya aturan bacanya yang salah, cukup ubah
`NotificationParser` dan tambahkan contoh teksnya di `tests/Unit/NotificationParserTest.php`; APK tidak perlu diganti.

## Aplikasi Android

Folder `android/` berisi aplikasi Android (WebView) untuk https://expensetracker.my.id/. Lihat `android/README.md`.

## Testing

```bash
composer test
```

Atau:

```bash
php artisan test
```

## Export Data

Export transaksi bulanan tersedia melalui route:

```text
/export?month=YYYY-MM
```

Contoh:

```text
/export?month=2026-09
```

File akan diunduh dalam format CSV.

## Catatan Aplikasi

Aplikasi mendukung banyak pengguna (register, login, logout). Setiap pengguna hanya melihat transaksi dan kategorinya sendiri.

## Optimasi Performa

Project sudah menggunakan eager loading pada relasi kategori transaksi dan index database pada tabel transaksi untuk kolom yang sering dipakai dalam query:

- `user_id`
- `category_id`
- `transaction_date`

Query chart tren bulanan juga sudah dioptimasi agar agregasi 6 bulan dilakukan dalam satu query. Total bulan ini di dashboard dan grafik diambil dari query yang sama (dashboard 3 query, termasuk jumlah notifikasi yang perlu ditinjau; grafik 2 query). Chart.js hanya dimuat di halaman grafik.
