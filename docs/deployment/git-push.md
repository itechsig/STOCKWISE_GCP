# Bekerja dari laptop & git push

## Menyiapkan laptop (sekali)

1. Pasang: **Git**, **VS Code**, **PHP 8.4** (ekstensi pdo_pgsql, bcmath, gd, zip, intl, mbstring), **Composer**,
   **Node.js 22**, **PostgreSQL 18**.
2. Ambil kode:
   ```sh
   git clone https://github.com/itechsig/STOCKWISE_GCP.git
   cd STOCKWISEE
   git checkout development      # bekerja di development, bukan langsung di main
   ```
3. Backend:
   ```sh
   cd backend
   composer install
   cp .env.example .env          # isi DB_* untuk PostgreSQL di laptop
   php artisan key:generate
   php artisan migrate           # database laptop sendiri (kosong) — BUKAN server
   php artisan serve --port=8001
   ```
4. Frontend (jendela terminal kedua):
   ```sh
   cd frontend
   npm ci
   npm run dev                   # http://localhost:5173 (meneruskan /api ke :8001)
   ```

Data produksi tidak perlu ada di laptop. Kalau ingin salinannya: backup server ada di `/var/backups/stockwise`
(ambil lewat SSH Console Google Cloud), lalu `pg_restore -d stockwise --no-owner <file>.dump` di laptop.

## Alur harian

```sh
git checkout development
git pull
# … ubah kode di VS Code …
git add .
git commit -m "Perbaiki form Item Request"
git push origin development      # → GitHub Actions menjalankan test (belum dipasang)
```

Lihat hasilnya di GitHub → tab **Actions**. Kalau hijau dan siap dipasang:

```sh
git checkout main
git pull
git merge development
git push origin main             # → test, lalu otomatis dipasang ke http://34.50.121.183
git checkout development
```

(Atau lewat GitHub: buat **Pull Request** dari `development` ke `main`, tunggu centang hijau, klik **Merge**.)

## Kalau ada migration baru

Migration (perubahan struktur database) **tidak** dijalankan otomatis. Tulis `[migrate]` di pesan commit yang masuk
ke `main`:

```sh
git commit -m "Tambah kolom catatan di PO [migrate]"
```

Atau GitHub → Actions → **STOCKWISE CI/CD** → **Run workflow** → branch `main` → centang *Run pending migrations*.
Database selalu di-backup dulu. Tanpa persetujuan itu, deploy berhenti dengan pesan
`pending migrations, not run without approval` dan server tetap memakai versi lama.

## Jangan

- Jangan commit file `.env`, file `.dump`, kunci SSH, atau password.
- Jangan `git push --force` ke `main`.
