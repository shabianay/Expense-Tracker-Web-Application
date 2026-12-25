#!/usr/bin/env bash
#
# Dijalankan DI SERVER oleh GitHub Actions lewat SSH (lihat .github/workflows/deploy.yml).
#
# Struktur di server (DirectAdmin):
#   ~/domains/expensetracker.my.id/            <- clone git repo ini (+ .env, storage, vendor)
#   ~/domains/expensetracker.my.id/public_html <- document root; salinan isi folder public/
#
# Server tidak perlu Node atau composer: vendor/ dan public/build/ dibuat di GitHub Actions
# dan dikirim sebagai tarball (RELEASE_TGZ).
#
# Variabel:
#   DEPLOY_SHA   commit yang sudah lolos test (wajib)
#   RELEASE_TGZ  path tarball berisi vendor/ dan public/build/ (wajib)
#   APP_DIR      default: ~/domains/expensetracker.my.id
#   WEB_DIR      default: $APP_DIR/public_html
#   PRE_DEPLOY_BACKUPS  jumlah backup database pra-deploy yang disimpan (default 10)

set -euo pipefail

SHA="${DEPLOY_SHA:?DEPLOY_SHA wajib diisi}"
RELEASE="${RELEASE_TGZ:?RELEASE_TGZ wajib diisi}"
APP_DIR="${APP_DIR:-$HOME/domains/expensetracker.my.id}"
WEB_DIR="${WEB_DIR:-$APP_DIR/public_html}"

log() { echo "==> $*"; }
fail() { echo "GAGAL: $*" >&2; exit 1; }

cd "$APP_DIR"

# --- 0. Pemeriksaan awal ---------------------------------------------------
[ -d .git ] || fail "$APP_DIR bukan repo git"
[ -f .env ] || fail ".env tidak ada di $APP_DIR"
[ -f "$RELEASE" ] || fail "tarball rilis tidak ditemukan: $RELEASE"
[ -d "$WEB_DIR" ] || fail "document root tidak ditemukan: $WEB_DIR"

TMP="$APP_DIR/.deploy-tmp"
rm -rf "$TMP" && mkdir -p "$TMP"
tar -xzf "$RELEASE" -C "$TMP"
[ -f "$TMP/vendor/autoload.php" ] || fail "tarball tidak berisi vendor/"
[ -f "$TMP/public/build/manifest.json" ] || fail "tarball tidak berisi public/build/"

log "Ambil commit $SHA dari GitHub"
git fetch --quiet origin main
git cat-file -e "$SHA^{commit}" 2>/dev/null || fail "commit $SHA tidak ada di origin/main"

# --- 1. Simpan perubahan yang dibuat langsung di server --------------------
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    mkdir -p "$HOME/deploy-backups"
    BACKUP="$HOME/deploy-backups/server-edits-$(date +%Y%m%d-%H%M%S).patch"
    git diff HEAD > "$BACKUP"
    log "Perubahan langsung di server disimpan ke $BACKUP"
fi

# --- 2. Maintenance mode (selalu dinaikkan lagi, juga kalau ada error) -----
php artisan down --retry=15 --refresh=15 >/dev/null 2>&1 || true
trap 'php artisan up >/dev/null 2>&1 || true; rm -rf "$TMP"' EXIT

# --- 3. Backup database (sebelum kode atau database diubah) ---------------
# Pakai backup-db.sh dari commit yang akan di-deploy, supaya perbaikannya langsung berlaku.
log "Backup database"
git show "$SHA:scripts/deploy/backup-db.sh" > "$TMP/backup-db.sh" 2>/dev/null \
    || cp scripts/deploy/backup-db.sh "$TMP/backup-db.sh" 2>/dev/null \
    || fail "scripts/deploy/backup-db.sh tidak ditemukan"
APP_DIR="$APP_DIR" bash "$TMP/backup-db.sh" pre-deploy "${PRE_DEPLOY_BACKUPS:-10}" </dev/null \
    || fail "backup database gagal; deploy dibatalkan, kode dan database tidak diubah"

# --- 4. Kode -----------------------------------------------------------------
log "Update kode: $(git rev-parse --short HEAD) -> ${SHA:0:7}"
git reset --hard --quiet "$SHA"
# File "hot" membuat Laravel memuat CSS/JS dari Vite dev server (localhost): jangan sampai ada.
rm -f public/hot

# --- 5. vendor/ (dibuat di CI, composer install --no-dev) -------------------
log "Ganti vendor/"
rm -rf vendor.old
[ -d vendor ] && mv vendor vendor.old
mv "$TMP/vendor" vendor
# Daftar package lama bisa menyebut package dev yang sudah tidak ada: buat ulang.
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php
php artisan package:discover --no-ansi >/dev/null

# --- 6. Aset: public/build lalu salin public/ ke document root --------------
log "Salin aset ke $(basename "$WEB_DIR")/"
rm -rf public/build
mv "$TMP/public/build" public/build
# Semua file di public/ selain build/ (index.php, .htaccess, ikon, manifest, sw.js, ...).
# File lain di document root (mis. .well-known untuk SSL) tidak dihapus.
find public -mindepth 1 -maxdepth 1 ! -name build ! -name hot -exec cp -a {} "$WEB_DIR/" \;
# build/ diganti utuh supaya aset lama tidak menumpuk.
rm -rf "$WEB_DIR/build.new" "$WEB_DIR/build.old"
cp -a public/build "$WEB_DIR/build.new"
[ -d "$WEB_DIR/build" ] && mv "$WEB_DIR/build" "$WEB_DIR/build.old"
mv "$WEB_DIR/build.new" "$WEB_DIR/build"
rm -rf "$WEB_DIR/build.old"
rm -f "$WEB_DIR/hot"

# --- 7. Database & cache Laravel --------------------------------------------
log "Migrasi database"
php artisan migrate --force --no-interaction --no-ansi

log "Cache config, route, event, view"
php artisan optimize --no-ansi >/dev/null

# --- 8. Online lagi -----------------------------------------------------------
php artisan up --no-ansi >/dev/null
trap - EXIT
rm -rf "$TMP" vendor.old "$RELEASE"

log "Selesai: $(git log -1 --format='%h %s')"
