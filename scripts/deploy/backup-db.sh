#!/usr/bin/env bash
#
# Backup database Expense Tracker ke file .sql.gz di server.
#
#   backup-db.sh <jenis> <jumlah-disimpan>
#     jenis            label di nama file, mis. "daily" atau "pre-deploy"
#     jumlah-disimpan  berapa backup terbaru jenis itu yang disimpan (yang lebih lama dihapus)
#
# Dipanggil:
#   - oleh remote-deploy.sh sebelum setiap deploy (deploy batal kalau backup gagal)
#   - oleh cron setiap hari (lihat README, bagian Backup Database)
#
# Kredensial database dibaca dari konfigurasi Laravel (.env) dan diberikan ke mariadb-dump
# lewat file opsi sementara (chmod 600), jadi password tidak muncul di daftar proses atau log.
#
# Hasil: ~/db-backups/expensetracker/expensetracker-<jenis>-YYYYmmdd-HHMMSS.sql.gz
#
# Restore (menimpa isi database!):
#   gunzip -c FILE.sql.gz | mariadb -u USER_DB -p NAMA_DATABASE

set -euo pipefail

TYPE="${1:-}"
KEEP="${2:-}"
APP_DIR="${APP_DIR:-$HOME/domains/expensetracker.my.id}"
BACKUP_DIR="${BACKUP_DIR:-$HOME/db-backups/expensetracker}"
# PATH di crontab akun ini mendahulukan PHP 8.2, sedangkan aplikasi memakai PHP 8.4.
PHP_BIN="${PHP_BIN:-/usr/local/bin/php}"
[ -x "$PHP_BIN" ] || PHP_BIN="$(command -v php)"
DUMP_BIN="$(command -v mariadb-dump || command -v mysqldump || true)"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }
fail() { log "GAGAL: $*" >&2; exit 1; }

case "$TYPE" in ''|*[!a-z0-9-]*) fail "pakai: backup-db.sh <jenis> <jumlah-disimpan> (jenis: huruf kecil, angka, '-')";; esac
case "$KEEP" in ''|0|*[!0-9]*) fail "jumlah-disimpan harus angka lebih dari 0";; esac
[ -n "$DUMP_BIN" ] || fail "mariadb-dump/mysqldump tidak ditemukan"
[ -f "$APP_DIR/artisan" ] || fail "aplikasi tidak ditemukan di $APP_DIR"

umask 077
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

OPT_FILE="$(mktemp "$BACKUP_DIR/.client-XXXXXX")"
TMP_FILE=""
cleanup() { rm -f "$OPT_FILE" ${TMP_FILE:+"$TMP_FILE"}; }
trap cleanup EXIT

# Baca koneksi database dari Laravel, tulis file opsi [client], cetak nama database.
# Kode PHP dikirim lewat stdin, bukan file sementara: perlindungan PHP di hosting ini
# (Imunify360) diam-diam memblokir penulisan file oleh skrip PHP tanpa ekstensi .php.
IFS= read -r -d '' PHP_CODE <<'PHP' || true
<?php
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$name = config('database.default');
$c = config("database.connections.$name");
if (! in_array($c['driver'] ?? '', ['mysql', 'mariadb'], true)) {
    fwrite(STDERR, "koneksi database '$name' bukan MySQL/MariaDB\n");
    exit(1);
}
$quote = fn ($v) => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], (string) $v).'"';
$lines = ['[client]', 'user='.$quote($c['username']), 'password='.$quote($c['password'] ?? '')];
if (! empty($c['unix_socket'])) {
    $lines[] = 'socket='.$quote($c['unix_socket']);
} else {
    $lines[] = 'host='.$quote($c['host'] ?? 'localhost');
    $lines[] = 'port='.(int) ($c['port'] ?? 3306);
}
file_put_contents($argv[1], implode("\n", $lines)."\n");
echo $c['database'];
PHP

DB_NAME="$(cd "$APP_DIR" && printf '%s' "$PHP_CODE" | "$PHP_BIN" -d display_errors=stderr -- "$OPT_FILE")" \
    || fail "gagal membaca konfigurasi database Laravel"
[ -n "$DB_NAME" ] || fail "nama database kosong"
grep -q '^password=' "$OPT_FILE" || fail "file opsi database tidak tertulis"

OUT="$BACKUP_DIR/expensetracker-$TYPE-$(date +%Y%m%d-%H%M%S).sql.gz"
TMP_FILE="$OUT.part"

log "Backup database ($TYPE)"
"$DUMP_BIN" --defaults-extra-file="$OPT_FILE" \
    --single-transaction --quick --skip-lock-tables --no-tablespaces \
    --default-character-set=utf8mb4 --hex-blob \
    "$DB_NAME" </dev/null | gzip -9 > "$TMP_FILE" \
    || fail "mariadb-dump gagal"

# Pastikan file utuh: gzip valid dan dump selesai sampai baris terakhir.
gzip -t "$TMP_FILE" || fail "file gzip rusak"
gzip -dc "$TMP_FILE" | tail -n 1 | grep -q "Dump completed" || fail "dump tidak lengkap"
mv "$TMP_FILE" "$OUT"
TMP_FILE=""

# Simpan hanya $KEEP backup terbaru untuk jenis ini.
ls -1t "$BACKUP_DIR"/expensetracker-"$TYPE"-*.sql.gz | tail -n +"$((KEEP + 1))" | while read -r old; do
    rm -f -- "$old"
done

log "OK: $(basename "$OUT") ($(du -h "$OUT" | cut -f1)), $(ls -1 "$BACKUP_DIR"/expensetracker-"$TYPE"-*.sql.gz | wc -l) dari maks. $KEEP backup $TYPE disimpan"
