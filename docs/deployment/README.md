> ⚠️ **Usang (2026-12-14):** VM ini sudah tidak ada. STOCKWISE di Google Cloud sekarang berjalan di **Cloud Run** —
> lihat [`deploy/cloudrun/README.md`](../../deploy/cloudrun/README.md).

# Deploy STOCKWISE ke Google Cloud (GitHub Actions)

Setiap **push ke branch `main`** di GitHub otomatis dites, dibangun, dan dipasang ke server Google Cloud.
Push ke `development` hanya dites (tidak dipasang).

| | |
|---|---|
| Server | VM `stockwise`, project **STOCKWISE** (`stockwise-516307`), Jakarta, http://34.50.121.183 |
| Repository | https://github.com/itechsig/STOCKWISE_GCP |
| Workflow | [`.github/workflows/deploy-production.yml`](../../.github/workflows/deploy-production.yml) |
| Skrip server | [`deploy/gcp/`](../../deploy/gcp/) — `stockwise-release`, `stockwise-gate`, `provision.sh`, `install-app.sh` |

## Alur

```mermaid
flowchart LR
    A[Laptop / VS Code] -->|git push development| B[GitHub]
    A -->|git push main / merge PR| B
    B --> C{GitHub Actions}
    C --> D[Backend: composer, audit, lint,<br/>582 test di PostgreSQL]
    C --> E[Frontend: typecheck, test, build]
    D --> F{branch main?}
    E --> F
    F -->|tidak| G[selesai: hanya dites]
    F -->|ya| H[Build paket rilis<br/>kode + vendor + frontend]
    H -->|SSH, kunci khusus| I[Server: stockwise-release]
    I --> I1[1. backup database]
    I1 --> I2[2. folder release baru]
    I2 --> I3[3. migration hanya jika [migrate]]
    I3 --> I4[4. cache Laravel]
    I4 --> I5[5. pindah symlink current]
    I5 --> I6{6. health check}
    I6 -->|lulus| J[STOCKWISE ter-update]
    I6 -->|gagal| K[otomatis kembali ke release sebelumnya]
```

## Susunan server

```
/var/www/stockwise/
├── current -> releases/20261130150116-003bbf3     ← yang dilayani Nginx (current/backend/public)
├── releases/                                       ← satu folder per deploy, 5 terakhir disimpan
│   └── 20261130150116-003bbf3/backend/
│       ├── .env     -> /var/www/stockwise/shared/.env
│       └── storage  -> /var/www/stockwise/shared/storage
└── shared/                                         ← TIDAK PERNAH ditimpa oleh deploy
    ├── .env                    (setelan produksi: password DB, APP_KEY)
    ├── storage/                (file upload, log, session)
    └── pending-allowed.txt     (migration yang sengaja ditunda — tidak pernah dijalankan otomatis)
/var/backups/stockwise/         ← backup DB: sebelum setiap deploy (10 terakhir) + harian 02:00 (14 hari)
```

## Aturan keamanan yang dijaga workflow

- Database **tidak pernah** dihapus atau di-reset: tidak ada `migrate:fresh` / `db:wipe` di mana pun.
- **Backup database** sebelum setiap deploy (`predeploy_<waktu>_<commit>.dump`).
- **Migration hanya jalan jika disetujui**: pesan commit berisi `[migrate]`, atau jalankan manual dengan pilihan *migrate*.
  Kalau ada migration baru tanpa persetujuan, deploy **berhenti sebelum** apa pun berubah.
- `.env` dan file upload ada di `shared/`, di luar folder release: deploy tidak bisa menimpanya.
- Kunci SSH GitHub hanya bisa menjalankan `deploy`, `rollback`, `status` (bukan shell). Disimpan di GitHub Secrets.
- Health check (`/up`, `/login`, query database) setelah pindah; gagal → otomatis kembali ke release sebelumnya.

## Panduan lain

- [Bekerja dari laptop & git push](git-push.md)
- [GitHub Secrets](github-secrets.md)
- [Rollback](rollback.md)
- [Troubleshooting](troubleshooting.md)
