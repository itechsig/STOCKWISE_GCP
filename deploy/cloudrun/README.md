# STOCKWISE di Google Cloud Run

Project **`stockwise-production-2027`**, region **`asia-southeast2`** (Jakarta). Dibangun 2026-12-14.

**Alamat:** https://stockwise-1031870546421.asia-southeast2.run.app

Definisi service dan job ada di [`service.yaml`](service.yaml) dan [`migrate-job.yaml`](migrate-job.yaml); CI hanya mengganti
image. Perubahan lain (env, memori, volume): edit file itu lalu `gcloud run services replace deploy/cloudrun/service.yaml --region=asia-southeast2`.

```text
GitHub push main ──► Actions: test backend + frontend ──► docker build ──► Artifact Registry
                                                         ──► [migrate]? job stockwise-migrate
                                                         ──► Cloud Run service "stockwise" ──► /up, /login dicek
Cloud Run ──socket──► Cloud SQL "stockwise-db" (PostgreSQL 18, backup harian 14 hari)
          ──volume──► Cloud Storage gs://stockwise-production-2027-files  (private/, public/ = file upload)
          ◄─secret── Secret Manager: stockwise-app-key, stockwise-db-password
```

| Resource | Nama | Catatan |
|---|---|---|
| Cloud Run service | `stockwise` | container dari [`Dockerfile`](../../Dockerfile): Apache + PHP 8.4 + Chromium, frontend sudah di dalamnya |
| Cloud Run job | `stockwise-migrate` | `php artisan migrate --force`, image yang sama |
| Cloud SQL | `stockwise-db` (`db-g1-small`, 10 GB SSD auto-naik) | db / user `stockwise`, collation ICU `und` (sama dengan PC); backup harian 02:00 WIB (14 disimpan) + point-in-time recovery 7 hari; deletion protection |
| Bucket | `stockwise-production-2027-files` | dipasang ke `storage/app/private` dan `storage/app/public`; versioning: file yang tertimpa / terhapus disimpan 30 hari |
| Artifact Registry | `asia-southeast2-docker.pkg.dev/stockwise-production-2027/stockwise/app` | satu tag per commit; hanya 10 image terakhir disimpan |
| Service account | `stockwise-run@…` | dipakai Cloud Run: Cloud SQL client, baca secret, tulis bucket |
| Service account | `github-deployer@…` | dipakai GitHub Actions lewat Workload Identity (pool `github`, hanya repo `itechsig/STOCKWISE_GCP`) |

## Sehari-hari

Langkah demi langkah (deploy, migration, rollback, cutover): [`docs/deployment/TUTORIAL.md`](../../docs/deployment/TUTORIAL.md).
Alur kerja dari laptop: [`docs/deployment/git-push.md`](../../docs/deployment/git-push.md).


- **Update aplikasi**: push / merge ke `main`. Selesai dalam ±10–15 menit (lihat tab *Actions* di GitHub).
- **Ada migration baru**: tulis `[migrate]` di pesan commit, atau *Actions → STOCKWISE CI/CD → Run workflow*
  dengan centang *migrate*. Tanpa itu migration **tidak** dijalankan (kode harus tetap jalan tanpa kolom baru).
- **Rollback kode**: Cloud Run → `stockwise` → *Revisions* → arahkan traffic ke revisi sebelumnya
  (atau `gcloud run services update-traffic stockwise --to-revisions=<revisi>=100 --region=asia-southeast2`).
- **Rollback database**: Cloud SQL → `stockwise-db` → *Backups* → restore (menimpa seluruh database), atau
  *Point-in-time recovery* ke menit tertentu dalam 7 hari terakhir (membuat instance baru — data lama tidak tersentuh).
- **File terhapus / tertimpa**: bucket → objek → *Version history* → pulihkan (selama 30 hari).
- **Log**: Cloud Run → `stockwise` → *Logs* (Laravel menulis ke stderr dalam format JSON).

## Setelan (env Cloud Run)

Di [`service.yaml`](service.yaml) (tanpa nilai rahasia).

| Env | Isi |
|---|---|
| `APP_URL`, `FRONTEND_URL`, `STOCKWISE_SHARE_URL`, `SANCTUM_STATEFUL_DOMAINS` | alamat Cloud Run (ganti bila memakai domain sendiri) |
| `DB_HOST` | `/cloudsql/stockwise-production-2027:asia-southeast2:stockwise-db` (socket) |
| `APP_KEY`, `DB_PASSWORD` | dari Secret Manager |
| `MAIL_MAILER=smtp`, `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | akun email pengirim (belum dipasang). Begitu terisi, SQ yang disetujui Direktur otomatis terkirim ke email customer |
| `MAIL_PASSWORD` | dari Secret Manager, jangan ditulis di file |
| `STOCKWISE_TRUSTED_PROXIES` | front end Google yang meneruskan IP pengunjung |

Bawaan di image: `APP_DEBUG=false`, log ke stderr, session cookie, cache di database, Chromium di `/usr/bin/chromium`.

## Pindah data lagi dari PC kantor (sebelum semua pengguna pindah)

PC kantor (10.10.20.14) tetap jalan sampai pindah. Data di cloud = salinan 2026-12-14. Untuk menyalin ulang:

```bash
# 1. dump di PC (hanya membaca)
pg_dump -h 127.0.0.1 -U stockwise -d stockwise --no-owner --no-privileges -f stockwise.sql
sed -i '/^\\restrict \|^\\unrestrict /d' stockwise.sql
# 2. kosongkan database cloud lalu impor (MENGHAPUS data di cloud)
gcloud sql databases delete stockwise --instance=stockwise-db && gcloud sql databases create stockwise --instance=stockwise-db
gcloud storage cp stockwise.sql gs://stockwise-production-2027-files/imports/
gcloud sql import sql stockwise-db gs://stockwise-production-2027-files/imports/stockwise.sql --database=stockwise --user=stockwise
gcloud storage rm gs://stockwise-production-2027-files/imports/stockwise.sql
# 3. file upload
gcloud storage rsync backend/storage/app/private gs://stockwise-production-2027-files/private --recursive
```

Setelah pindah, ubah data hanya di satu tempat (cloud) — jangan dua-duanya dipakai bersamaan.

## Biaya kira-kira

Cloud SQL `db-g1-small` ±US$27/bulan + disk; Cloud Run 1 instance minimum ±US$7–10/bulan (tanpa minimum: lebih
murah, tapi buka pertama setelah sepi butuh beberapa detik); Storage & registry: beberapa sen.
