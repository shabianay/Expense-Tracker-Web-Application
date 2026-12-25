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
- Export transaksi bulanan ke CSV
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

## Deploy ke Hosting

### Otomatis (GitHub Actions)

Setiap push ke `main` otomatis di-deploy oleh `.github/workflows/deploy.yml`:
test, build paket (script yang sama dengan deploy manual), lalu upload ke `htdocs` lewat FTP.
Hanya file yang berubah yang di-upload. Kalau test gagal, website tidak disentuh.
Perubahan yang hanya menyentuh `android/` atau file `.md` tidak memicu deploy.

Setup sekali di GitHub, **Settings > Secrets and variables > Actions**:

| Jenis | Nama | Isi |
|---|---|---|
| Secret | `FTP_SERVER` | Host FTP dari panel hosting |
| Secret | `FTP_USERNAME` | Username FTP |
| Secret | `FTP_PASSWORD` | Password FTP |
| Variable (opsional) | `FTP_SERVER_DIR` | Folder tujuan, default `htdocs/` |
| Variable (opsional) | `FTP_PROTOCOL` | Default `ftps`; isi `ftp` kalau hosting tidak mendukung FTPS |
| Variable (opsional) | `FTP_PORT` | Default `21` |

Deploy manual dari GitHub: tab **Actions > Deploy website > Run workflow**. Centang *dry run* untuk
melihat daftar file yang akan di-upload tanpa mengubah server.

Catatan: migrasi database tidak dijalankan otomatis (FTP tidak bisa menjalankan `php artisan`).

### Manual

Di hosting, seluruh Laravel ditaruh di dalam `htdocs`. Paket siap-upload dibuat dengan satu perintah:

```bash
npm run deploy:package
```

Script `scripts/build-deploy.ps1` akan:

1. Menjalankan test (deploy batal kalau ada yang gagal)
2. Build CSS/JS
3. Menyalin aplikasi tanpa `.env`, database, log, dan file development
4. `composer install --no-dev` dengan autoloader teroptimasi
5. Membuat cache route & event (Laravel boot lebih cepat)
6. Menyusun `htdocs`: `index.php` + `.htaccess` (blokir akses ke `vendor/`, `storage/`, `.env`, dll. dan cache browser untuk aset)
7. Memeriksa paket dan menjalankan smoke test di server PHP lokal

Hasil: `dist-web/htdocs/` dan `dist-web/expense-tracker-htdocs.zip`. Upload isinya ke `htdocs` di hosting (timpa file lama).
`.env`, database, dan isi `storage/` di server tidak ikut ditimpa.

Selalu deploy lewat script ini. Jangan upload file `public/hot`: file itu membuat website memuat CSS/JS dari `localhost`.

Pengaturan `.env` di server yang disarankan:

```env
APP_ENV=production
APP_DEBUG=false
SESSION_DRIVER=file
CACHE_STORE=file
```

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

Query chart tren bulanan juga sudah dioptimasi agar agregasi 6 bulan dilakukan dalam satu query. Total bulan ini di dashboard dan grafik diambil dari query yang sama (dashboard & grafik masing-masing 2 query). Chart.js hanya dimuat di halaman grafik.
