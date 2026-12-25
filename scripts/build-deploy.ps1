<#
.SYNOPSIS
    Membuat paket siap-upload untuk hosting (isi folder htdocs).

.DESCRIPTION
    Satu perintah untuk deploy yang konsisten:
      1. Jalankan test (batal kalau ada yang gagal)
      2. Build CSS/JS dengan Vite
      3. Salin aplikasi ke dist-web/htdocs (tanpa .env, database, log, file dev)
      4. composer install --no-dev + autoloader teroptimasi
      5. Cache route & event (Laravel boot lebih cepat)
      6. Susun struktur htdocs: index.php + .htaccess + aset publik di root
      7. Periksa paket (file wajib ada, file berbahaya tidak ada)
      8. Smoke test: jalankan paket di server PHP lokal dan buka /login
      9. Buat dist-web/expense-tracker-htdocs.zip

    Hasilnya di-upload ke htdocs di hosting (timpa file lama).
    .env, database, dan storage di server TIDAK disentuh.

.EXAMPLE
    powershell -ExecutionPolicy Bypass -File scripts/build-deploy.ps1
    npm run deploy:package
#>
param(
    [switch]$SkipTests,
    [switch]$SkipSmokeTest
)

$ErrorActionPreference = 'Stop'
$Root = Resolve-Path (Join-Path $PSScriptRoot '..')
$Dist = Join-Path $Root 'dist-web'
$Out = Join-Path $Dist 'htdocs'
$Zip = Join-Path $Dist 'expense-tracker-htdocs.zip'

function Write-Step($msg) { Write-Host "`n==> $msg" -ForegroundColor Cyan }
function Stop-Build($msg) { Write-Host "`nGAGAL: $msg" -ForegroundColor Red; exit 1 }
function Invoke-Checked([string]$what, [scriptblock]$cmd) {
    & $cmd
    if ($LASTEXITCODE -ne 0) { Stop-Build "$what (exit code $LASTEXITCODE)" }
}

Set-Location $Root

foreach ($tool in 'php', 'composer', 'npm') {
    if (-not (Get-Command $tool -ErrorAction SilentlyContinue)) { Stop-Build "'$tool' tidak ditemukan di PATH" }
}

# 1. Test -------------------------------------------------------------------
if (-not $SkipTests) {
    Write-Step 'Menjalankan test'
    Invoke-Checked 'Test gagal, deploy dibatalkan' { php artisan test }
}

# 2. Build aset -------------------------------------------------------------
Write-Step 'Build CSS/JS (Vite)'
if (-not (Test-Path (Join-Path $Root 'node_modules'))) {
    Invoke-Checked 'npm ci' { npm ci }
}
Invoke-Checked 'npm run build' { npm run build }

# 3. Salin aplikasi ---------------------------------------------------------
Write-Step 'Menyalin aplikasi ke dist-web/htdocs'
if (Test-Path $Out) { Remove-Item -Recurse -Force $Out }
if (Test-Path $Zip) { Remove-Item -Force $Zip }
New-Item -ItemType Directory -Force $Out | Out-Null

$excludeDirs = @(
    '.git', '.github', '.idea', '.vscode', 'node_modules', 'vendor', 'tests', 'android',
    'htdocs', 'dist-web', 'scripts', 'storage'
) | ForEach-Object { Join-Path $Root $_ }
$excludeFiles = @(
    '.env', '.env.*', '*.sqlite', '*.sqlite-journal', '*.log', '*.zip', 'hot',
    '.phpunit.result.cache', 'phpunit.xml', '.editorconfig', '.gitattributes', '.gitignore',
    'htaccess_for_root.txt', 'README.md'
)
# robocopy: exit code < 8 berarti sukses
robocopy $Root $Out /E /NFL /NDL /NJH /NJS /NP /XD $excludeDirs /XF $excludeFiles | Out-Null
if ($LASTEXITCODE -ge 8) { Stop-Build "robocopy gagal ($LASTEXITCODE)" }
# bootstrap/cache dibuat ulang di langkah 5
Get-ChildItem (Join-Path $Out 'bootstrap/cache') -Filter *.php -ErrorAction SilentlyContinue | Remove-Item -Force

# Struktur storage kosong (hanya .gitignore): tidak menimpa sesi/log di server
robocopy (Join-Path $Root 'storage') (Join-Path $Out 'storage') .gitignore /S /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { Stop-Build "robocopy storage gagal ($LASTEXITCODE)" }

# 4. Dependency produksi ----------------------------------------------------
Write-Step 'composer install --no-dev (autoloader teroptimasi)'
Push-Location $Out
try {
    Invoke-Checked 'composer install' {
        composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist
    }

    # 5. Cache Laravel ------------------------------------------------------
    # config:cache sengaja TIDAK dipakai: hasilnya menyimpan path absolut komputer ini
    # dan isi .env lokal, sehingga akan rusak di server.
    Write-Step 'Cache route & event'
    Invoke-Checked 'route:cache' { php artisan route:cache --no-ansi }
    Invoke-Checked 'event:cache' { php artisan event:cache --no-ansi }
}
finally {
    Pop-Location
}

# 6. Struktur htdocs --------------------------------------------------------
Write-Step 'Menyusun struktur htdocs'
# Aset publik juga diletakkan di root htdocs, karena URL /build/..., /icons/... dilayani
# dari sana. Folder public/ tetap ada karena Laravel membaca public/build/manifest.json.
Get-ChildItem (Join-Path $Out 'public') -Force | Where-Object { $_.Name -notin @('index.php', '.htaccess', 'hot') } |
    ForEach-Object { Copy-Item $_.FullName -Destination $Out -Recurse -Force }
Copy-Item (Join-Path $PSScriptRoot 'deploy/index.php') (Join-Path $Out 'index.php') -Force
Copy-Item (Join-Path $PSScriptRoot 'deploy/.htaccess') (Join-Path $Out '.htaccess') -Force

# 7. Pemeriksaan ------------------------------------------------------------
Write-Step 'Memeriksa paket'
$mustExist = @(
    'index.php', '.htaccess', 'artisan', 'vendor/autoload.php', 'bootstrap/app.php',
    'bootstrap/cache/packages.php', 'bootstrap/cache/services.php',
    'public/build/manifest.json', 'build/manifest.json', 'storage/framework/views', 'storage/logs'
)
foreach ($f in $mustExist) {
    if (-not (Test-Path (Join-Path $Out $f))) { Stop-Build "file wajib tidak ada: $f" }
}
if (-not (Get-ChildItem (Join-Path $Out 'bootstrap/cache') -Filter 'routes-*.php')) { Stop-Build 'route cache tidak terbentuk' }

$mustNotExist = @('.env', 'hot', 'public/hot', 'node_modules', 'tests', 'database/database.sqlite', 'vendor/phpunit')
foreach ($f in $mustNotExist) {
    if (Test-Path (Join-Path $Out $f)) { Stop-Build "file/folder berbahaya ikut terbawa: $f" }
}

# Setiap file di manifest Vite harus benar-benar ada di build/ (yang dilayani ke browser)
$manifest = Get-Content (Join-Path $Out 'public/build/manifest.json') -Raw | ConvertFrom-Json
foreach ($entry in $manifest.PSObject.Properties) {
    $asset = Join-Path $Out ('build/' + $entry.Value.file)
    if (-not (Test-Path $asset)) { Stop-Build "aset tidak ditemukan: build/$($entry.Value.file)" }
}

# 8. Smoke test -------------------------------------------------------------
if (-not $SkipSmokeTest) {
    Write-Step 'Smoke test: menjalankan paket di server PHP lokal'
    $tmp = Join-Path ([IO.Path]::GetTempPath()) ('et-smoke-' + [Guid]::NewGuid().ToString('N').Substring(0, 8))
    robocopy $Out $tmp /E /NFL /NDL /NJH /NJS /NP | Out-Null
    $db = Join-Path $tmp 'smoke.sqlite'
    New-Item -ItemType File $db | Out-Null
    $key = 'base64:' + [Convert]::ToBase64String((1..32 | ForEach-Object { Get-Random -Maximum 256 }) -as [byte[]])
    @(
        'APP_NAME="Expense Tracker"', 'APP_ENV=production', "APP_KEY=$key", 'APP_DEBUG=false',
        'APP_URL=http://127.0.0.1:8765', 'DB_CONNECTION=sqlite', "DB_DATABASE=$($db -replace '\\', '/')",
        'SESSION_DRIVER=file', 'CACHE_STORE=file', 'QUEUE_CONNECTION=sync', 'LOG_CHANNEL=single'
    ) | Set-Content -Encoding ascii (Join-Path $tmp '.env')

    $server = $null
    try {
        Push-Location $tmp
        php artisan migrate --force --no-ansi | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'migrate gagal' }
        Pop-Location

        $router = Join-Path $tmp 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'
        $server = Start-Process php -ArgumentList '-S', '127.0.0.1:8765', $router -WorkingDirectory $tmp -PassThru -WindowStyle Hidden
        Start-Sleep -Seconds 2

        $page = Invoke-WebRequest 'http://127.0.0.1:8765/login' -UseBasicParsing -TimeoutSec 30
        if ($page.StatusCode -ne 200) { throw "/login status $($page.StatusCode)" }
        if ($page.Content -match '5173') { throw 'halaman memuat aset dari Vite dev server (file hot)' }
        $assets = [regex]::Matches($page.Content, '/build/assets/[A-Za-z0-9_.-]+') | ForEach-Object { $_.Value } | Sort-Object -Unique
        if (-not $assets) { throw 'tidak ada link CSS/JS di halaman login' }
        foreach ($a in $assets) {
            $r = Invoke-WebRequest "http://127.0.0.1:8765$a" -UseBasicParsing -TimeoutSec 30
            if ($r.StatusCode -ne 200) { throw "$a status $($r.StatusCode)" }
        }
        $dash = Invoke-WebRequest 'http://127.0.0.1:8765/dashboard' -UseBasicParsing -MaximumRedirection 0 -ErrorAction SilentlyContinue
        Write-Host "    /login 200, $($assets.Count) aset OK, /dashboard -> $($dash.StatusCode) (redirect ke login = benar)"
    }
    catch {
        Stop-Build "smoke test: $_"
    }
    finally {
        if ($server -and -not $server.HasExited) { Stop-Process -Id $server.Id -Force }
        Set-Location $Root
        Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
    }
}

# 9. Zip --------------------------------------------------------------------
Write-Step 'Membuat zip'
# tar bawaan Windows membuat zip dengan pemisah "/" (Compress-Archive di PS 5.1 memakai "\",
# yang rusak saat diekstrak di server Linux).
Push-Location $Out
try {
    $items = Get-ChildItem $Out -Force -Name
    & "$env:SystemRoot\System32\tar.exe" -a -c -f $Zip @items
    if ($LASTEXITCODE -ne 0) { Stop-Build 'gagal membuat zip' }
}
finally { Pop-Location }

$files = (Get-ChildItem $Out -Recurse -File -Force | Measure-Object).Count
$sizeMb = [Math]::Round((Get-Item $Zip).Length / 1MB, 1)
Write-Host "`nSELESAI" -ForegroundColor Green
Write-Host "  Folder : $Out  ($files file)"
Write-Host "  Zip    : $Zip  ($sizeMb MB)"
Write-Host "`nUpload isi folder/zip tersebut ke htdocs di hosting (timpa file lama)."
Write-Host ".env, database, dan isi storage di server tidak ikut ditimpa."
