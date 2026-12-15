# ============================================================
#  STOCKWISE - rilis: server lokal (PC kantor) lalu Google Cloud
#
#  Dari folder project:   rilis "pesan perubahan"
#  Pilihan:
#    -Migrate     paksa migration di Cloud Run (otomatis bila ada file migration baru)
#    -Test        jalankan test backend + frontend dulu (GitHub juga selalu menjalankannya)
#    -NoWait      tidak menunggu deploy GCP selesai
#    -LocalOnly   hanya server lokal, tidak commit/push
#
#  Urutan: build frontend -> pasang ke backend\public -> migration lokal (ditanya dulu, per file,
#  selalu --path) -> commit -> push ke itechsig/STOCKWISE_GCP main -> GitHub Actions test, build,
#  deploy ke Cloud Run -> skrip menunggu dan melaporkan hasilnya.
# ============================================================
param(
  [Parameter(Position = 0)][string]$Message,
  [switch]$Migrate,
  [switch]$Test,
  [switch]$NoWait,
  [switch]$LocalOnly
)

$ErrorActionPreference = 'Continue'
$Root = Split-Path -Parent $PSScriptRoot
$Repo = 'itechsig/STOCKWISE_GCP'
$CloudUrl = 'https://stockwise-1031870546421.asia-southeast2.run.app'

function Step($text) { Write-Host ''; Write-Host "==> $text" -ForegroundColor Cyan }
function Ok($text) { Write-Host "[OK] $text" -ForegroundColor Green }
function Warn($text) { Write-Host "[!] $text" -ForegroundColor Yellow }
function Fail($text) { Write-Host "[GAGAL] $text" -ForegroundColor Red; exit 1 }
function Ask($text) { (Read-Host "$text (y/n)") -match '^(y|ya|yes)$' }

Set-Location $Root
$branch = (git rev-parse --abbrev-ref HEAD).Trim()
if (-not $LocalOnly -and $branch -ne 'main') { Fail "Branch sekarang '$branch'. Deploy GCP hanya dari 'main'." }

# --- 1. test (opsional) ---------------------------------------------------------------
if ($Test) {
  Step 'Test backend'
  Push-Location "$Root\backend"
  $pw = (Select-String -Path .env -Pattern '^DB_PASSWORD=(.*)$').Matches[0].Groups[1].Value.Trim('"')
  $env:DB_PASSWORD = $pw
  php artisan test
  $code = $LASTEXITCODE
  Pop-Location
  if ($code -ne 0) { Fail 'Test backend gagal. Tidak ada yang dideploy.' }
  Step 'Test frontend'
  Push-Location "$Root\frontend"
  npx tsc -p tsconfig.app.json --noEmit; $code = $LASTEXITCODE
  if ($code -eq 0) { npx vitest run; $code = $LASTEXITCODE }
  Pop-Location
  if ($code -ne 0) { Fail 'Test frontend gagal. Tidak ada yang dideploy.' }
  Ok 'Semua test lulus.'
}

# --- 2. server lokal: frontend ---------------------------------------------------------
Step 'Build frontend'
Push-Location "$Root\frontend"
npm run build
$code = $LASTEXITCODE
Pop-Location
if ($code -ne 0) { Fail 'Build frontend error. Server lokal tidak diubah.' }
Copy-Item "$Root\frontend\dist\assets\*" "$Root\backend\public\assets\" -Recurse -Force
Copy-Item "$Root\frontend\dist\index.html" "$Root\backend\public\app.html" -Force
foreach ($f in 'favicon.svg', 'icons.svg', 'logo.png') {
  if (Test-Path "$Root\frontend\dist\$f") { Copy-Item "$Root\frontend\dist\$f" "$Root\backend\public\$f" -Force }
}
Ok 'Frontend terpasang di server lokal (refresh browser: Ctrl+F5).'

# --- 3. server lokal: migration (ditanya dulu, satu per satu, selalu --path) -----------
Step 'Cek migration di server lokal'
Push-Location "$Root\backend"
$pending = @(php artisan migrate:status 2>$null | Select-String 'Pending' | ForEach-Object {
  ($_.Line -replace '\.+.*$', '').Trim()
} | Where-Object { $_ })
if ($pending.Count -eq 0) {
  Ok 'Tidak ada migration tertunda.'
} else {
  Warn "Migration tertunda di server lokal ($($pending.Count)):"
  $pending | ForEach-Object { Write-Host "    $_" }
  foreach ($m in $pending) {
    if (Ask "Jalankan $m di server lokal sekarang?") {
      php artisan migrate --force --path="database/migrations/$m.php"
      if ($LASTEXITCODE -ne 0) { Pop-Location; Fail "Migration $m gagal. Berhenti sebelum push." }
      Ok "$m selesai."
    } else {
      Warn "$m dilewati (kode harus tetap jalan tanpa migration ini)."
    }
  }
}
Pop-Location

if ($LocalOnly) { Ok 'Selesai (hanya server lokal).'; exit 0 }

# --- 4. commit + push ke repo itech ----------------------------------------------------
Step 'Commit dan push ke GitHub'
$newMigrations = @(git status --porcelain -- backend/database/migrations | Where-Object { $_ -match '^(\?\?|A )' })
$changes = @(git status --porcelain)
if ($changes.Count -gt 0) {
  if (-not $Message) { $Message = Read-Host 'Pesan perubahan (commit message)' }
  if (-not $Message) { Fail 'Pesan perubahan wajib diisi.' }
  if ($newMigrations.Count -gt 0 -and -not $Migrate) {
    Warn "Ada $($newMigrations.Count) file migration baru:"
    $newMigrations | ForEach-Object { Write-Host "    $_" }
    $Migrate = Ask 'Jalankan migration di Cloud Run juga (database GCP)?'
  }
  if ($Migrate -and $Message -notmatch '\[migrate\]') { $Message = "$Message [migrate]" }
  git add -A
  git commit -q -m $Message
  if ($LASTEXITCODE -ne 0) { Fail 'Commit gagal.' }
  Ok "Commit: $(git log --oneline -1)"
} else {
  $ahead = (git rev-list --count '@{u}..HEAD' 2>$null)
  if (-not $ahead -or [int]$ahead -eq 0) { Ok 'Tidak ada perubahan untuk dideploy ke GCP.'; exit 0 }
  Warn "Tidak ada perubahan baru, tapi $ahead commit belum di-push."
}

git push origin main
if ($LASTEXITCODE -ne 0) { Fail 'Push ditolak. Coba: git pull --rebase origin main, lalu jalankan rilis lagi.' }
$sha = (git rev-parse HEAD).Trim()
Ok "Push selesai ($($sha.Substring(0, 7)))."

# --- 5. tunggu GitHub Actions -> Cloud Run --------------------------------------------
$actions = "https://github.com/$Repo/actions"
if ($NoWait) { Write-Host "Pantau deploy di: $actions"; exit 0 }

Step 'Menunggu deploy ke Google Cloud (biasanya 10-15 menit, Ctrl+C untuk berhenti menunggu)'
[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
$run = $null
for ($i = 0; $i -lt 160; $i++) {
  Start-Sleep -Seconds 10
  try {
    $runs = Invoke-RestMethod "https://api.github.com/repos/$Repo/actions/runs?head_sha=$sha&per_page=1" -Headers @{ 'User-Agent' = 'stockwise-rilis' }
  } catch { continue }
  if ($runs.workflow_runs.Count -eq 0) { continue }
  $run = $runs.workflow_runs[0]
  Write-Host ("  {0:HH:mm:ss}  {1} {2}" -f (Get-Date), $run.status, $run.conclusion)
  if ($run.status -eq 'completed') { break }
}
if (-not $run) { Warn "Run belum terlihat. Pantau di: $actions"; exit 0 }
if ($run.status -ne 'completed') { Warn "Masih berjalan. Pantau di: $($run.html_url)"; exit 0 }
if ($run.conclusion -eq 'success') {
  Ok "Google Cloud sudah memakai versi baru: $CloudUrl"
} else {
  Write-Host "Detail: $($run.html_url)"
  Fail "Deploy GCP $($run.conclusion). Versi lama tetap jalan di Cloud Run."
}
