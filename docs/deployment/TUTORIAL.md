# STOCKWISE — Tutorial deploy, migration & perawatan server

Panduan langkah demi langkah untuk siapa pun yang mengubah kode STOCKWISE dan memasangnya ke server.
Ringkasan teknis resource ada di [`deploy/cloudrun/README.md`](../../deploy/cloudrun/README.md).

**Daftar isi**

1. [Gambaran besar](#1-gambaran-besar)
2. [Persiapan (sekali saja)](#2-persiapan-sekali-saja)
3. [Alur harian: ubah kode sampai live](#3-alur-harian-ubah-kode-sampai-live)
4. [Migration (perubahan database)](#4-migration-perubahan-database)
5. [Mengecek setelah deploy](#5-mengecek-setelah-deploy)
6. [Rollback: kode, database, file](#6-rollback-kode-database-file)
7. [Menjalankan perintah artisan di cloud](#7-menjalankan-perintah-artisan-di-cloud)
8. [Mengubah setelan server](#8-mengubah-setelan-server)
9. [Pindah data dari PC kantor ke cloud (cutover)](#9-pindah-data-dari-pc-kantor-ke-cloud-cutover)
10. [Server PC kantor (selama masih dipakai)](#10-server-pc-kantor-selama-masih-dipakai)
11. [Masalah umum & solusinya](#11-masalah-umum--solusinya)
12. [Aturan yang tidak boleh dilanggar](#12-aturan-yang-tidak-boleh-dilanggar)

---

## 1. Gambaran besar

```text
 Laptop/PC developer                GitHub                           Google Cloud (stockwise-production-2027)
 ───────────────────        ─────────────────────────         ──────────────────────────────────────────────
 ubah kode ──git push──►   itechsig/STOCKWISE_GCP
                           Actions "STOCKWISE CI/CD":
                             1. test backend (PostgreSQL)
                             2. test frontend + build
                             3. build image  ──────────────►  Artifact Registry (image per commit)
                             4. [migrate]? ────────────────►  Cloud Run job  stockwise-migrate ──► Cloud SQL
                             5. deploy ────────────────────►  Cloud Run service  stockwise ──────► Cloud SQL
                             6. cek /up & /login                                    └── volume ──► Cloud Storage (file upload)
```

| Komponen | Nama | Fungsi |
|---|---|---|
| Repo final | https://github.com/itechsig/STOCKWISE_GCP | satu-satunya repo yang bisa deploy |
| Aplikasi | Cloud Run service `stockwise` | https://stockwise-1031870546421.asia-southeast2.run.app |
| Migration | Cloud Run job `stockwise-migrate` | `php artisan migrate --force` |
| Database | Cloud SQL `stockwise-db` (PostgreSQL 18) | backup harian 02:00 WIB + point-in-time 7 hari |
| File upload | bucket `stockwise-production-2027-files` | foto, tanda tangan, lampiran (versi lama disimpan 30 hari) |
| Rahasia | Secret Manager `stockwise-app-key`, `stockwise-db-password` | tidak pernah ada di repo |

**Branch:** `main` = rilis (otomatis dipasang). `development` = kerja harian (hanya dites, tidak dipasang).

---

## 2. Persiapan (sekali saja)

### 2.1 Akses

| Akses | Cara mendapatkan |
|---|---|
| Push ke repo | pemilik repo `itechsig` → **Settings → Collaborators → Add people** → beri **Write**; terima undangan dari email |
| Google Cloud console | pemilik project → **IAM & Admin → IAM → Grant access** → peran *Editor* (atau lebih sempit: *Cloud Run Admin*, *Cloud SQL Admin*, *Storage Admin*, *Logs Viewer*) |

Login git di PC memakai Git Credential Manager:

```bash
git credential-manager github list      # akun yang tersimpan
git credential-manager github logout <akun>
git credential-manager github login     # login akun lain
```

### 2.2 Program di laptop

Git, VS Code, PHP 8.4 (ekstensi `pdo_pgsql`, `bcmath`, `gd`, `zip`, `intl`, `mbstring`), Composer 2, Node.js 22,
PostgreSQL 18, dan **Google Cloud CLI** (https://cloud.google.com/sdk/docs/install).

```bash
gcloud auth login                                   # buka browser, login akun Google yang punya akses
gcloud config set project stockwise-production-2027
gcloud config set run/region asia-southeast2
```

> Di Windows, jalankan perintah `gcloud` yang argumennya berisi spasi atau tanda kutip dari **PowerShell**,
> bukan Git Bash.

### 2.3 Kode & database lokal

```bash
git clone https://github.com/itechsig/STOCKWISE_GCP.git
cd STOCKWISE_GCP
git checkout development

# backend
cd backend
composer install
cp .env.example .env            # isi DB_* untuk PostgreSQL laptop (db `stockwise`)
php artisan key:generate
php artisan migrate --seed      # database LAPTOP — bukan server
php artisan serve --port=8001

# frontend (terminal kedua)
cd frontend
npm ci
npm run dev                     # http://localhost:5173
```

Database laptop **harus** memakai collation ICU seperti server (kalau tidak, urutan nama berbeda dan test gagal):

```sql
CREATE DATABASE stockwise      TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C';
CREATE DATABASE stockwise_test TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C';
```

---

## 3. Alur harian: ubah kode sampai live

### Cara cepat: satu perintah `rilis`

Setelah mengubah kode, dari folder project jalankan:

```bat
rilis "pesan perubahan"
```

(Di PowerShell: `.\rilis "pesan perubahan"`.) Perintah ini menjalankan [`deploy/rilis.ps1`](../../deploy/rilis.ps1):

1. Build frontend dan pasang ke `backend/public`. Server PC kantor langsung memakai versi baru (Ctrl+F5).
2. Migration yang tertunda di server lokal ditanyakan **satu per satu** (y/n), selalu dengan `--path`.
3. `git add -A`, commit dengan pesan tadi, lalu push ke `main` di `itechsig/STOCKWISE_GCP`.
   Kalau ada file migration baru, skrip bertanya apakah database GCP ikut di-migrate (menambah `[migrate]`).
4. Menunggu GitHub Actions (test, build, deploy Cloud Run) dan melaporkan berhasil atau gagal.

| Pilihan | Gunanya |
|---|---|
| `-Migrate` | paksa migration di Cloud Run |
| `-Test` | jalankan test backend + frontend di PC dulu |
| `-NoWait` | tidak menunggu deploy GCP selesai |
| `-LocalOnly` | hanya server lokal, tanpa commit/push |

Langkah manual di bawah ini tetap berlaku kalau perlu kontrol lebih.

### Langkah 1 — kerja di `development`

```bash
git checkout development
git pull
# … ubah kode …
```

### Langkah 2 — uji di laptop sebelum push

```bash
cd backend
php artisan test                       # semua test backend (±6 menit)
php artisan test --filter=SalesQuotation   # satu bagian saja saat mengembangkan
vendor/bin/pint                        # rapikan format

cd ../frontend
npm run typecheck
npm test
npm run build
```

Semua harus lulus. Yang gagal di laptop pasti gagal juga di GitHub.

### Langkah 3 — commit & push ke `development`

```bash
git add .
git commit -m "Perbaiki form Item Request"
git push origin development
```

GitHub → tab **Actions** → run terbaru: tunggu centang hijau (hanya dites, belum dipasang).

### Langkah 4 — pasang ke server (merge ke `main`)

```bash
git checkout main
git pull
git merge development
git push origin main            # → test, build, deploy otomatis (±10–15 menit)
git checkout development
```

Atau lewat GitHub: **Pull requests → New** (`development` → `main`) → tunggu hijau → **Merge**.

### Langkah 5 — pantau

GitHub → **Actions** → run "STOCKWISE CI/CD" di `main`. Ada 3 job:

| Job | Isi | Kalau merah |
|---|---|---|
| Backend tests (PostgreSQL) | ±580 test | tidak ada yang dipasang; buka log, perbaiki, push lagi |
| Frontend checks and build | typecheck, test, build | sama |
| Deploy to Cloud Run | build image, migration (bila diminta), deploy, cek `/up` `/login` | versi lama tetap jalan; lihat [§11](#11-masalah-umum--solusinya) |

Selesai hijau → pengguna cukup **refresh (Ctrl+F5)**.

---

## 4. Migration (perubahan database)

### 4.1 Membuat migration

```bash
cd backend
php artisan make:migration add_catatan_to_purchase_orders
```

Aturan menulis migration untuk STOCKWISE:

1. **Hanya menambah** (kolom/tabel baru, kolom `nullable` atau ber-default). Jangan hapus/ganti nama kolom yang
   masih dipakai kode yang sedang live.
2. **Kode harus tetap jalan sebelum migration dijalankan.** Cek dulu kolomnya ada:
   `App\Support\SchemaCache::hasColumn('purchase_orders', 'catatan')` (lihat contoh `SalesQuotation::formReady()`).
3. Isi `down()` supaya bisa di-rollback.
4. Portabel PostgreSQL: tanpa backtick, `IFNULL`, `DATE_FORMAT` (lihat `backend/CLAUDE.md`).
5. Data penting diubah? Tulis langkah balikannya di `down()` dan uji di salinan database dulu.

### 4.2 Uji di laptop

```bash
php artisan migrate:status                 # pastikan hanya migration baru yang Pending
php artisan migrate --path=database/migrations/2026_12_20_100000_add_catatan_to_purchase_orders.php
php artisan migrate:rollback --path=database/migrations/2026_12_20_100000_add_catatan_to_purchase_orders.php
php artisan migrate --path=database/migrations/2026_12_20_100000_add_catatan_to_purchase_orders.php   # naik lagi
php artisan test
```

### 4.3 Menjalankan di cloud

Migration **tidak** jalan otomatis. Pilih salah satu:

**A. Lewat pesan commit** (yang masuk ke `main`):

```bash
git commit -m "Tambah catatan di PO [migrate]"
```

**B. Manual dari GitHub:** **Actions → STOCKWISE CI/CD → Run workflow** → branch `main` → centang
*Run pending migrations* → **Run workflow**.

Urutannya: image baru dibangun → job `stockwise-migrate` menjalankan **semua** migration yang tertunda →
baru versi baru menerima pengguna. Tanpa `[migrate]`, kode baru tetap dipasang tetapi migration tidak jalan.

> Karena di cloud semua migration tertunda ikut jalan, **jangan merge migration yang belum siap** ke `main`.

### 4.4 Mengecek status migration di cloud

```bash
gcloud run jobs execute stockwise-migrate --args=php,artisan,migrate:status --wait
gcloud logging read "resource.type=cloud_run_job AND resource.labels.job_name=stockwise-migrate" --limit=60 --freshness=10m --format="value(textPayload)"
```

(Perintah kedua di PowerShell, karena ada spasi.)

### 4.5 Rollback satu migration di cloud

Backup dulu (lihat [§6.2](#62-database)), lalu:

```bash
gcloud run jobs execute stockwise-migrate --wait --args=php,artisan,migrate:rollback,--path=database/migrations/<file>.php,--force
```

Setelah itu **job kembali ke perintah normalnya sendiri** (argumen hanya berlaku sekali jalan).

---

## 5. Mengecek setelah deploy

| Cek | Cara |
|---|---|
| Aplikasi hidup | buka `…/up` → "Application up" |
| Versi yang live | console → [Cloud Run → stockwise → Revisions](https://console.cloud.google.com/run/detail/asia-southeast2/stockwise/revisions?project=stockwise-production-2027); nama image = hash commit |
| Error | [Logs](https://console.cloud.google.com/run/detail/asia-southeast2/stockwise/logs?project=stockwise-production-2027), filter *Severity ≥ Error* |
| Beban & kecepatan | tab **Metrics** (request, latency, memori, instance) |
| Database | [Cloud SQL → stockwise-db](https://console.cloud.google.com/sql/instances/stockwise-db/overview?project=stockwise-production-2027) |
| Biaya | [Billing → Reports](https://console.cloud.google.com/billing/linkedaccount?project=stockwise-production-2027) |

Lewat terminal:

```bash
gcloud run services describe stockwise                 # status, URL, revisi aktif
gcloud run services logs read stockwise --limit=50     # log terakhir
```

Lalu buka aplikasi dan coba fitur yang diubah (login, simpan, upload, cetak).

---

## 6. Rollback: kode, database, file

### 6.1 Kode (paling cepat, ±1 menit)

Console: **Cloud Run → stockwise → Revisions** → titik tiga di revisi sebelumnya → **Manage traffic** → 100% ke revisi
itu → **Save**. Atau:

```bash
gcloud run revisions list --service=stockwise
gcloud run services update-traffic stockwise --to-revisions=stockwise-000NN-xxx=100
```

Deploy berikutnya dari `main` otomatis memindahkan traffic ke versi terbaru lagi — jadi perbaiki kodenya, lalu push.

### 6.2 Database

**Backup manual sebelum pekerjaan berisiko:**

```bash
gcloud sql backups create --instance=stockwise-db --description=sebelum-perubahan-x
gcloud sql backups list --instance=stockwise-db
```

**Restore dari backup** (menimpa seluruh database — semua data setelah backup itu hilang):

```bash
gcloud sql backups restore <BACKUP_ID> --restore-instance=stockwise-db
```

**Point-in-time recovery** (ke menit tertentu dalam 7 hari terakhir) — membuat instance **baru**, data lama aman:

```bash
gcloud sql instances clone stockwise-db stockwise-db-pulih --point-in-time=2026-12-20T03:15:00Z   # waktu UTC (WIB − 7)
```

Lalu ambil data yang perlu dari `stockwise-db-pulih`, atau arahkan aplikasi ke sana (ubah `cloudsql-instances` dan
`DB_HOST` di `service.yaml`, [§8](#8-mengubah-setelan-server)). Hapus instance pemulihan setelah selesai (berbayar).

### 6.3 File upload

Console: **Cloud Storage → stockwise-production-2027-files** → buka file / folder → **Version history** →
pulihkan versi yang diinginkan (tersimpan 30 hari setelah tertimpa atau terhapus).

---

## 7. Menjalankan perintah artisan di cloud

Tidak ada SSH ke Cloud Run. Perintah sekali jalan memakai job `stockwise-migrate` dengan argumen pengganti
(dipisah koma, tanpa spasi):

```bash
gcloud run jobs execute stockwise-migrate --wait --args=php,artisan,migrate:status
gcloud run jobs execute stockwise-migrate --wait --args=php,artisan,cache:clear
gcloud run jobs execute stockwise-migrate --wait --args=php,artisan,important-requests:remind
```

Hasilnya di log job (PowerShell):

```powershell
gcloud logging read 'resource.type=cloud_run_job AND resource.labels.job_name=stockwise-migrate' --limit=60 --freshness=10m --format='value(textPayload)'
```

Catatan:

- Job **tidak** memasang bucket file — perintah yang membaca file upload hanya bisa lewat aplikasi.
- Kode PHP yang panjang / berisi tanda kutip: tulis ke file, ubah ke base64, lalu
  `--args=php,artisan,tinker,--execute=eval(base64_decode('<BASE64>'));`
- **Jangan pernah** `migrate:fresh`, `db:wipe`, `db:seed` — menghapus data produksi.

---

## 8. Mengubah setelan server

Definisi lengkap ada di repo (tanpa nilai rahasia):

- [`deploy/cloudrun/service.yaml`](../../deploy/cloudrun/service.yaml) — aplikasi: env, memori, CPU, instance, volume
- [`deploy/cloudrun/migrate-job.yaml`](../../deploy/cloudrun/migrate-job.yaml) — job migration

Deploy dari GitHub **hanya mengganti image**. Perubahan setelan diterapkan manual:

```bash
# 1. edit deploy/cloudrun/service.yaml (mis. tambah env, ubah memory: 2Gi)
# 2. pastikan baris image = image yang sedang live, agar tidak kembali ke versi lama:
gcloud run services describe stockwise --format="value(spec.template.spec.containers[0].image)"
# 3. terapkan
gcloud run services replace deploy/cloudrun/service.yaml
gcloud run jobs replace deploy/cloudrun/migrate-job.yaml      # bila job ikut diubah
# 4. commit file yaml-nya supaya repo tetap sama dengan server
```

Perubahan kecil tanpa yaml (ingat untuk menyamakan yaml-nya juga):

```bash
gcloud run services update stockwise --update-env-vars=LOG_LEVEL=info
gcloud run services update stockwise --min-instances=0 --max-instances=6
```

**Rahasia:**

| Rahasia | Ganti? |
|---|---|
| `stockwise-app-key` (APP_KEY) | **Jangan**, kecuali bocor — semua link PDF PO yang sudah dibagikan & sesi form publik jadi tidak berlaku |
| `stockwise-db-password` | Boleh: `gcloud sql users set-password stockwise --instance=stockwise-db --password=<baru>` lalu `printf '<baru>' \| gcloud secrets versions add stockwise-db-password --data-file=-` lalu buat revisi baru supaya password baru terbaca (`gcloud run services update stockwise --update-env-vars=SECRET_REV=$(date +%s)`) |

---

## 9. Pindah data dari PC kantor ke cloud (cutover)

Lakukan **di luar jam kerja**. Setelah selesai, PC kantor **tidak boleh dipakai lagi untuk input data**.

1. **Umumkan** jam pindah; minta semua orang keluar dari STOCKWISE di PC.
2. **Hentikan server PC** (tutup `start-server.bat` / `php artisan serve`) supaya tidak ada data baru masuk.
3. **Dump database PC** (hanya membaca):

   ```bash
   cd backend
   "C:/Program Files/PostgreSQL/18/bin/pg_dump.exe" -h 127.0.0.1 -U stockwise -d stockwise --no-owner --no-privileges -f stockwise.sql
   sed -i '/^\\restrict \|^\\unrestrict /d' stockwise.sql
   ```

4. **Backup database cloud** yang lama: `gcloud sql backups create --instance=stockwise-db --description=sebelum-cutover`
5. **Kosongkan & buat ulang database cloud** dengan collation ICU (menghapus isi cloud — sudah di-backup di langkah 4).
   Deletion protection hanya melindungi *instance*, bukan database di dalamnya. Buat file `recreate.php`:

   ```php
   config(['database.connections.pgadmin' => array_merge(config('database.connections.pgsql'), ['database' => 'postgres'])]);
   $db = Illuminate\Support\Facades\DB::connection('pgadmin');
   $db->statement('DROP DATABASE IF EXISTS stockwise WITH (FORCE)');
   $db->statement("CREATE DATABASE stockwise TEMPLATE template0 ENCODING 'UTF8' LOCALE_PROVIDER icu ICU_LOCALE 'und' LOCALE 'C'");
   echo 'RECREATED'.PHP_EOL;
   ```

   ```bash
   B=$(base64 -w0 recreate.php)
   gcloud run jobs execute stockwise-migrate --wait "--args=php,artisan,tinker,--execute=eval(base64_decode('$B'));"
   ```

6. **Impor:**

   ```bash
   gcloud storage cp stockwise.sql gs://stockwise-production-2027-files/imports/stockwise.sql
   gcloud sql import sql stockwise-db gs://stockwise-production-2027-files/imports/stockwise.sql --database=stockwise --user=stockwise
   ```

   (Folder `imports/` di bucket otomatis dihapus setelah 1 hari.)

7. **Salin file upload:**

   ```bash
   gcloud storage rsync backend/storage/app/private gs://stockwise-production-2027-files/private --recursive
   gcloud storage rsync backend/storage/app/public  gs://stockwise-production-2027-files/public  --recursive
   ```

8. **Cek:** `migrate:status` lewat job ([§4.4](#44-mengecek-status-migration-di-cloud)) → semua *Ran*; login di alamat
   cloud, buka beberapa dokumen terbaru, foto, PDF.
9. **Umumkan alamat baru**: https://stockwise-1031870546421.asia-southeast2.run.app (atau domain sendiri).
10. Matikan `start-server.bat` dari Startup PC supaya tidak jalan lagi saat PC menyala. Simpan `stockwise.sql`
    sebagai arsip.

---

## 10. Server PC kantor (selama masih dipakai)

Selama cutover belum dilakukan, PC `10.10.20.14:8001` tetap server utama dan **tidak** ikut auto-deploy.

| Perubahan | Langkah |
|---|---|
| Frontend | `rilis "pesan"` (lokal + GCP) atau klik-ganda `deploy.bat` (hanya lokal), lalu Ctrl+F5 |
| Backend (PHP) | file yang disimpan langsung berlaku — test dulu, `php -l <file>` |
| Migration | `php artisan migrate:status` → lalu **satu per satu** `php artisan migrate --path=database/migrations/<file>.php --force` |

Jangan pernah `php artisan migrate --force` tanpa `--path` di PC: migration lain yang sengaja ditunda ikut jalan.

---

## 11. Masalah umum & solusinya

| Gejala | Penyebab umum | Solusi |
|---|---|---|
| Actions merah di **Backend tests** | test gagal / beda lingkungan | buka log step *Tests*, cari `FAILED`; jalankan test yang sama di laptop |
| Urutan nama beda di test (mis. "Budiman" vs "Budi Santoso") | database bukan collation ICU `und` | buat ulang database test dengan ICU ([§2.3](#23-kode--database-lokal)) |
| Merah di **Build and push the image** | Dockerfile / dependency | log step itu; coba `npm run build` & `composer install` di laptop |
| Merah di **Run migrations** | migration error | lihat log job ([§4.4](#44-mengecek-status-migration-di-cloud)); versi lama tetap live; perbaiki migration, push lagi dengan `[migrate]` |
| Merah di **Auth** (google-github-actions/auth) | push dari repo lain / izin WIF | deploy hanya bisa dari `itechsig/STOCKWISE_GCP` |
| Merah di **Health check** | aplikasi gagal start | Cloud Run → Logs; rollback kode ([§6.1](#61-kode-paling-cepat-1-menit)) |
| Halaman putih / tampilan lama | cache browser | Ctrl+F5 |
| Error 500 | lihat log | Cloud Run → Logs, severity Error; pesan Laravel ada di `jsonPayload.message` |
| "Column not found" setelah deploy | migration belum dijalankan | jalankan dengan `[migrate]` atau Run workflow ([§4.3](#43-menjalankan-di-cloud)) |
| PDF Kartu Stok gagal | Chromium / memori | log; naikkan `memory` di `service.yaml` ke `2Gi` |
| Lambat saat pertama dibuka | instance sedang dingin | `min-instances` sudah 1; cek Metrics bila tetap lambat |
| Biaya naik | instance / database | Billing → Reports; turunkan `max-instances` atau tier Cloud SQL |

---

## 12. Aturan yang tidak boleh dilanggar

- **Jangan** commit `.env`, `*.sql`, `*.dump`, kunci, atau password.
- **Jangan** `migrate:fresh`, `db:wipe`, `db:seed` di server mana pun.
- **Jangan** `git push --force` ke `main`.
- **Jangan** pakai PC kantor dan cloud bersamaan untuk input data setelah cutover — data akan terpecah.
- **Jangan** ganti `APP_KEY` tanpa alasan.
- Role Gudang (`admin_gudang`) **tidak pernah** boleh melihat harga — cek `App\Support\Prices` saat menambah fitur.
- Selalu backup database sebelum migration yang mengubah/menghapus data.
