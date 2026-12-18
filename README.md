# STOCKWISE

Inventory Intelligence System untuk PT Surya Inti Gas — gudang, pembelian, produksi dan penjualan dalam satu web.

| Folder | Isi |
|--------|-----|
| [`backend/`](backend/) | REST API + penyaji web — Laravel 13 · PHP 8.4 · PostgreSQL 18 · Sanctum |
| [`frontend/`](frontend/) | SPA — React 19 · Vite · TypeScript · Tailwind · shadcn/ui · TanStack Query |
| [`deploy/cloudrun/`](deploy/cloudrun/) | Google Cloud Run: service / job, konfigurasi container ([`Dockerfile`](Dockerfile) di root) |
| [`docs/`](docs/) | ERD, status flow, RBAC, API spec, calculation engine, modul, laporan per phase, deployment |

## Alur sistem

Warna: 🟧 approval (Manager / Direktur) · 🟥 stok keluar · 🟩 stok masuk · 🟪 koreksi stok. Garis putus-putus = jalur
balik / opsional. Versi lengkap dengan status tiap dokumen: halaman *Flowchart STOCKWISE* (artifact) dan
[`docs/status-flow.md`](docs/status-flow.md).

### Peta besar

Semua permintaan barang lewat **Item Request**. Stok hanya berubah di Delivery Order (keluar), Receipt (masuk),
Return ke vendor (keluar), Stock Transfer (pindah gudang) dan koreksi: Stock Opname / Adjustment, Koreksi Receipt.

```mermaid
flowchart LR
    KAR["Karyawan / link form"] -->|request| IR
    SO["Sales Order"] -->|otomatis| IR
    MO["MO / Disassembly"] -->|bahan| IR
    IR["Item Request<br/>verifikasi admin gudang"] --> AP["Approval<br/>Manager → Direktur"]
    AP --> Q{"Stok cukup?<br/>per baris"}
    Q -->|ya| DO["Delivery Order<br/>serah terima · stok −"]
    Q -->|tidak / kurang| PR["Purchase Request<br/>Manager → Direktur"]
    PR --> PI["Purchase Information<br/>Direktur pilih vendor"]
    PI --> PO["Purchase Order<br/>disetujui Direktur"]
    PO --> RI["Receipt (RI)<br/>pilih gudang · hitung fisik · stok +"]
    RI -->|diserahkan ke peminta| DO
    MO -.->|hasil + sisa material| RI
    OP["Stock Opname / Adjustment<br/>Koreksi Receipt · stok ±"]
    TR["Stock Transfer<br/>gudang A → gudang B"]

    classDef ap fill:#fdf1e4,stroke:#b4580a,color:#18222b
    classDef out fill:#fbe9e8,stroke:#b42b2b,color:#18222b
    classDef in fill:#e5f4ea,stroke:#177245,color:#18222b
    classDef adj fill:#eeebfa,stroke:#5a4bb0,color:#18222b
    class AP,PR,PI,PO ap
    class DO out
    class RI in
    class OP,TR adj
```

### Penjualan — Sales Quotation → Sales Order

```mermaid
flowchart LR
    SQ["Sales Quotation<br/>DRAFT · Sales isi harga"] -->|Simpan & Ajukan| DIR["Approval Direktur<br/>WAITING"]
    DIR -->|disetujui · email otomatis + WhatsApp| LK["Link ke customer<br/>terima / ubah / tolak"]
    LK -.->|minta ubah → revisi SQ| SQ
    LK -->|diterima| CL["SQ CLOSED"]
    CL -->|harga disepakati| SI["Sales Information<br/>harga per customer"]
    SI -->|isi harga| SO["Sales Order<br/>berdiri sendiri · Manager → Direktur"]
    SO -.->|item belum ada harga| SQ
    SO --> IR["Item Request<br/>admin gudang pilih item"]
    IR --> DO["Delivery Order<br/>stok −"]
    DO --> DL["Delivered<br/>penerima + foto surat jalan"]

    classDef ap fill:#fdf1e4,stroke:#b4580a,color:#18222b
    classDef out fill:#fbe9e8,stroke:#b42b2b,color:#18222b
    class DIR ap
    class DO out
```

### Pembelian — PR → PI → PO → Receipt

```mermaid
flowchart LR
    D["Draft PR<br/>baris kurang stok"] --> PR["Purchase Request<br/>Manager → Direktur"]
    PR --> OR["Orders<br/>baris siap dibeli"]
    OR --> DPI["Draft PI<br/>harga beberapa vendor"]
    DPI --> PI["Purchase Information<br/>Direktur pilih vendor"]
    PI --> PO["Create PO<br/>satu supplier"]
    PO --> APO["Approval PO<br/>Direktur"]
    APO --> RI["Receipt (RI)<br/>pilih gudang · SN · stok +<br/>PO RECEIVED"]
    RI -.->|barang salah / rusak| RT["Return ke vendor<br/>stok −"]
    RT -.->|Receive replacement| RI
    RI -.->|salah input| KR["Koreksi / batal Receipt<br/>gudang ajukan → Manager / Direktur"]

    classDef ap fill:#fdf1e4,stroke:#b4580a,color:#18222b
    classDef in fill:#e5f4ea,stroke:#177245,color:#18222b
    classDef out fill:#fbe9e8,stroke:#b42b2b,color:#18222b
    class PR,PI,APO,KR ap
    class RI in
    class RT out
```

Receipt baru **tidak** perlu approval: barang diterima langsung menambah stok dan menutup PO. Receipt yang salah
input tidak diubah langsung: admin gudang mengajukan koreksi (jumlah, SN) atau pembatalan dengan alasan, lalu Manager
/ Direktur (bukan pengaju) menyetujui; baru stok, jumlah diterima di PO, status PO dan SN ikut berubah. Ditolak bila
barangnya sudah terpakai / dipesan. Return yang dikirim ke vendor ditutup dengan **Receive replacement** (Receipt
pengganti, boleh bertahap, maksimal sejumlah yang diretur).

### Produksi — Manufacturing & Disassembly

```mermaid
flowchart LR
    BOM["BoM<br/>membuat N unit"] --> MO["Manufacturing Order<br/>DRAFT"]
    MO --> AP["Approval<br/>Manager → Direktur"]
    AP --> IR["Bahan via Item Request<br/>Delivery Order · stok −"]
    IR --> PRD["Produksi<br/>IN_PROGRESS → TO_CLOSE"]
    PRD --> RI["Receipt sumber MO<br/>hasil + sisa material · stok +"]
    RI --> DN["DONE"]

    classDef ap fill:#fdf1e4,stroke:#b4580a,color:#18222b
    classDef in fill:#e5f4ea,stroke:#177245,color:#18222b
    classDef out fill:#fbe9e8,stroke:#b42b2b,color:#18222b
    class AP ap
    class RI in
    class IR out
```

Disassembly memakai alur yang sama (barang dibongkar → komponen masuk lewat Receipt).

### Koreksi stok

```mermaid
flowchart TB
    subgraph Opname["Stock Opname"]
        direction LR
        O1["Jadwal"] --> O2["Hitung fisik"] --> O3["Review selisih"]
        O3 -.->|RECOUNT| O2
        O3 --> O4["Approval"] --> O5["Posting selisih<br/>stok ±"]
    end
    subgraph Adjustment["Stock Adjustment"]
        direction LR
        A1["Draft<br/>rusak / hilang / salah catat"] --> A2["Approval<br/>Manager / Direktur"]
        A2 -.->|REJECTED → perbaiki| A1
        A2 --> A3["Posting<br/>stok ±"]
    end
    subgraph Transfer["Stock Transfer"]
        direction LR
        T1["Gudang asal → tujuan<br/>stok bebas saja"] --> T2["Posting<br/>langsung, tanpa approval"]
        T2 -.->|Cancel + alasan| T1
    end

    classDef ap fill:#fdf1e4,stroke:#b4580a,color:#18222b
    classDef adj fill:#eeebfa,stroke:#5a4bb0,color:#18222b
    class O4,A2 ap
    class O5,A3,T2 adj
```

- Stok yang turun di opname / adjustment pada barang ber-SN: pilih **SN mana** yang hilang (reversal mengembalikannya).
- Stock Transfer ditolak untuk barang yang sedang dihitung di opname; stok yang dipesan Item Request tidak ikut pindah.
- Serial number: satu SN per unit stok, kejadian terakhir yang berlaku; stok lama tanpa SN diketik saat serah terima.

### Infrastruktur (Google Cloud)

```mermaid
flowchart LR
    BR["Browser pengguna<br/>kantor, gudang, HP"] -->|HTTPS| RUN["Cloud Run: stockwise<br/>Apache + Laravel API + React<br/>Chromium untuk PDF · 1–4 instance"]
    RUN -->|query lewat socket| SQL[("Cloud SQL stockwise-db<br/>PostgreSQL 18 · backup + PITR 7 hari")]
    RUN -->|baca / tulis file| GCS[("Cloud Storage<br/>file upload · versi lama 30 hari")]
    SEC["Secret Manager<br/>APP_KEY · password DB"] -->|dibaca saat start| RUN
    PC["Server PC kantor<br/>10.10.20.14 · utama s/d pindah"] -.->|dump & impor saat cutover| SQL
```

### Deploy — dari `git push` sampai live

```mermaid
flowchart LR
    P["git push main<br/>itechsig/STOCKWISE_GCP"] --> T["Test<br/>backend ±580 · frontend"]
    T -->|lulus| B["Build image<br/>Artifact Registry"]
    T -.->|gagal| F
    B --> M{"[migrate] di<br/>pesan commit?"}
    M -->|ya| J["Job stockwise-migrate<br/>migrate --force"]
    M -->|tidak| R
    J --> R["Revisi baru Cloud Run"]
    R --> H{"Start & /up sehat?"}
    H -->|ya| L["Live<br/>100% traffic"]
    H -->|tidak| F["Gagal: versi lama<br/>tetap melayani"]

    classDef in fill:#e5f4ea,stroke:#177245,color:#18222b
    classDef out fill:#fbe9e8,stroke:#b42b2b,color:#18222b
    class L in
    class F out
```

Push ke `development` atau Pull Request hanya menjalankan test. Langkah lengkap: [`docs/deployment/TUTORIAL.md`](docs/deployment/TUTORIAL.md).

Approval umum: **Manager → Direktur**. Semua perubahan stok lewat ledger dalam transaksi DB (lihat
[`backend/CLAUDE.md`](backend/CLAUDE.md)). Status lengkap: [`docs/status-flow.md`](docs/status-flow.md).

## Modul

| Menu | Isi |
|---|---|
| **Dashboard** | Overview, To-Do, Analytics, Custom Dashboards |
| **Tasks** | Important Request (tugas dari atasan), Approval (semua dokumen yang menunggu) |
| **Item Request** | List Request, Delivery Order (dulu NPBG) |
| **Purchase** | Draft / List Purchase Request, Orders, Purchase Order, Receipt, Purchase Information (harga vendor), Return |
| **Manufacturing** | Manufacturing Order, Bills of Materials (BoM membuat N unit), Production History, Disassembly |
| **Sales** | Quotations (SQ), Sales Orders, Sales Information |
| **Inventaris** | Tracking (Lending, Borrow, STPP, Ban Luar, Maintenance, Manufaktur, Bekas), Analisis Safety Stock, Physical Inventory (opname), Stock Adjustment, Stock Transfer, Kartu Stok |
| **Master Data** | Barang, Jasa, Liquid, Warehouses, Customers, Vendor, Pekerja, Kategori Barang, Data Quality, UOM |
| **Sistem** | Log Aktivitas, Pengaturan (Users, Roles & Permissions, Update Alert, Auto Refresh), Panduan |

Catatan penting:

- **Sales Quotation**: header (Business Unit, Contact Person, Alamat Penagihan, Pengirim, Terms & Condition, Referensi
  RFQ, dokumen lain) + item tab Barang / Jasa / Liquid. Barang boleh **nama bebas** (admin gudang memilih item
  sebenarnya di Item Request) atau dipilih dari master. **Simpan & Ajukan ke Direktur** langsung masuk Approval;
  SQ yang disetujui Direktur **dan customer** masuk Sales Information (SI).
- **Sales Order** dibuat sendiri: customer, alamat kirim (lokasi dari Master Customer), barang; harga terakhir diambil
  otomatis dari SI. Barang tanpa harga di SI dibuatkan SQ dulu.
- **Harga**: role Gudang (`admin_gudang`) tidak pernah melihat harga — diputuskan di `App\Support\Prices`.
- **Nomor dokumen**: `DOK/sumber/BULAN-ROMAWI/YY/URUT` (sejak 2026-11-27).
- **Data Accurate** hanya arsip: tabel `accurate_*` dan riwayat sync tidak diperbarui lagi (Sync Agent dihapus
  2026-11-28, kodenya ada di riwayat git).

## Peran

| Role | Tugas utama |
|---|---|
| Super Admin | Akses penuh, kelola user / role, pengaturan |
| Direktur | Approval akhir (Request, PR, DO, PO, MO, SQ, Stock Adjustment), koreksi Receipt, dashboard executive |
| Manager | Approval tahap 1, koreksi Receipt |
| Gudang (`admin_gudang`) | Master produk, stok, verifikasi & serah terima, Receipt (+ ajukan koreksi), Stock Transfer, opname — **tanpa harga** |
| Purchasing | Purchase Information, PO, vendor |
| Sales | SQ, link ke customer, Sales Information, Sales Order |
| Karyawan | Buat Item Request & pantau statusnya |

Detail hak akses: [`docs/roles-permissions.md`](docs/roles-permissions.md) dan `App\Support\Rbac\Rbac`.

## Server

| | Lokal (kantor) | Google Cloud Run |
|---|---|---|
| Alamat | `http://10.10.20.14:8001` | https://stockwise-1031870546421.asia-southeast2.run.app (project `stockwise-production-2027`) |
| Web | `php artisan serve --port=8001` dari `backend/` (`start-server.bat`) | container ([`Dockerfile`](Dockerfile)): Apache + PHP 8.4 + Chromium |
| Database | PostgreSQL 18 `stockwise` (service `postgresql-x64-18`, port 5432) | Cloud SQL `stockwise-db` (PostgreSQL 18), backup harian 02:00 WIB |
| File upload | `backend/storage/app` | bucket `stockwise-production-2027-files` |
| Deploy | lihat di bawah | push ke `main` → GitHub Actions → Cloud Run ([`deploy/cloudrun/`](deploy/cloudrun/README.md)) |

**Tutorial lengkap deploy, migration, rollback & cutover:** [`docs/deployment/TUTORIAL.md`](docs/deployment/TUTORIAL.md)

Cloud Run dibangun 2026-12-14 dengan salinan data PC kantor hari itu. Sampai semua pengguna pindah, PC kantor tetap
server utama — sebelum pindah, salin ulang datanya (lihat [`deploy/cloudrun/README.md`](deploy/cloudrun/README.md)).
VM lama (34.50.121.183) sudah tidak ada.

PostgreSQL dipakai sejak 2026-11-30; database MySQL lama (Laragon) disimpan sebagai rollback —
[`docs/postgresql-setup.md`](docs/postgresql-setup.md). Log: `backend/storage/logs/laravel.log`.

### Rilis: server lokal + Google Cloud sekaligus

```bat
rilis "pesan perubahan"
```

Build + pasang ke server lokal, migration lokal (ditanya dulu), commit, push ke `itechsig/STOCKWISE_GCP`,
lalu menunggu deploy Cloud Run. Pilihan dan detailnya: [`docs/deployment/TUTORIAL.md`](docs/deployment/TUTORIAL.md) §3.

### Deploy perubahan UI (server lokal)

Frontend produksi disajikan Laravel dari `backend/public` (index di-rename `app.html`). Klik-ganda
**`deploy.bat`**, atau:

```bash
cd frontend
npm run build                         # VITE_API_URL harus KOSONG (same-origin) di produksi
cp dist/assets/* ../backend/public/assets/
cp dist/index.html ../backend/public/app.html
```

Lalu refresh browser dengan **Ctrl+F5**. Kalau `VITE_API_URL` diisi, isi **origin saja** (mis. `http://host:8001`),
jangan diakhiri `/api`.

### Deploy perubahan backend (server lokal)

Web berjalan langsung dari `backend/`, jadi file PHP yang disimpan **langsung berlaku**. Selalu: jalankan test,
cek sintaks (`php -l <file>`), dan cek `php artisan migrate:status` dulu. Jalankan migration **satu per satu**:

```bash
php artisan migrate --path=database/migrations/<file>.php --force
```

Jangan `php artisan migrate --force` tanpa `--path` — itu ikut menjalankan migration lain yang sengaja ditunda.

> ⚠️ **Jangan pernah** menjalankan `migrate:fresh` / `db:wipe` / `db:seed` di server — itu menghapus data.
> `RbacSeeder` juga mengembalikan hak akses semua role bawaan ke default.

### Keamanan

- Akun hasil seeder memakai **password bawaan yang tertulis di source code** (`UserSeeder`) — **wajib diganti**
  di produksi (**Ganti Password**, lalu **Pengaturan → Users → Reset password**). Password bawaan ditolak sebagai
  password baru.
- Token login berlaku 12 jam (`STOCKWISE_LOGIN_TOKEN_TTL_HOURS`).
- `backend/.env` tidak pernah di-commit. Di server, `APP_DEBUG=false`.

## Setup development

Prasyarat: PHP 8.4 (+ `bcmath`, `pgsql`, `gd`, `zip`, `intl`), Composer 2, Node 20+, PostgreSQL 18.

```bash
# backend
cd backend
composer install
cp .env.example .env && php artisan key:generate
# isi DB_* di .env (pgsql, db `stockwise`), lalu:
php artisan migrate --seed       # RBAC + akun dev + import master dari Excel (~2-3 menit)
php artisan serve --port=8001    # http://127.0.0.1:8001

# frontend
cd frontend
npm install
cp .env.example .env             # biarkan VITE_API_URL kosong → dev memakai proxy Vite
npm run dev                      # http://127.0.0.1:5173
```

`start-dev.bat` menjalankan backend + Vite sekaligus. Reset cepat tanpa import Excel:
`php artisan migrate:fresh && php artisan db:seed --class=SiteSeeder && php artisan db:seed --class=RbacSeeder && php artisan db:seed --class=UserSeeder`
(development saja).

Akun uji (login pakai username atau email, password di `UserSeeder`): `superadmin`, `bos` (Direktur),
`admingudang`, `adminlapangan`, `purchasing`, `kariawan`, `anakgudang1`, `anakgudang2`, `karyawanbpn`.

## Testing

**Backend** — PostgreSQL `stockwise_test` (lihat `backend/phpunit.xml`; password DB diambil dari environment):

```bash
cd backend
export DB_PASSWORD=...               # password role DB
php artisan test                     # ±590 test
php artisan test --filter=SalesQuotation
composer test:mysql                  # suite yang sama di MySQL stockwise_test
vendor/bin/pint --test               # cek format
```

**Frontend:**

```bash
cd frontend
npm run test        # Vitest
npx tsc -p tsconfig.app.json --noEmit
npm run lint        # oxlint
npm run build       # tsc + vite build -> dist/
npm run e2e         # Playwright (butuh backend ter-seed, development saja)
```

## Git

Branch: `main` (rilis — push otomatis dites dan dipasang ke Cloud Run), `development` (hanya dites),
`feature/*`. Migration di cloud hanya jalan bila pesan commit berisi `[migrate]`.
Jangan `git push --force` tanpa diminta.
