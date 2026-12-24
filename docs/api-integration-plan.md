# STOCKWISE: Audit dan Rencana Modul API & Integration Management

Tanggal audit: 23 Desember 2026. Status: **sudah dibangun (Phase 1 sampai 5). Cara memakai dan memasang: [api-integration.md](api-integration.md).**

Semua fakta di bagian 1 dibaca langsung dari repository dan database server PC. Bagian 2 sampai 8 adalah rancangannya.

Perbedaan hasil akhir dengan rancangan ini:

- Peta kode disimpan di aturan field (`integration_field_mappings.transforms`), jadi tabel `integration_code_maps` tidak dibuat.
- Kolom persisnya ada di migration `2026_12_23_120000_api_integration_management`.
- Event dicatat dengan mengamati model dokumen (`IntegrationEvents`), jadi service workflow tidak diubah. Tambahan: `purchasing.order.approved` dan `sales.order.approved`.
- Rate limit dihitung per integrasi dan per endpoint.
- Sinkronisasi masuk mengisi Items, Customers, dan Vendors. Sinkronisasi keluar bisa mengirim semua data yang dipublikasikan.
- Uji beban belum dilakukan.

## 1. Hasil audit

### Stack

| Bagian | Kondisi sekarang |
|---|---|
| Backend | Laravel 13.30, PHP 8.4, modular monolith: controller, service, model |
| Frontend | React 19, Vite, TypeScript, Tailwind, TanStack Query, React Hook Form, Zod, Recharts |
| Database | PostgreSQL di PC dan di Cloud SQL |
| Login | Sanctum bearer token milik user, kedaluwarsa 12 jam untuk login baru |
| Hak akses | `app/Support/Rbac/Rbac.php`: 8 role, dicek middleware `permission:` |
| Route | 669 route, semuanya di bawah `/api` tanpa versi, dibuat untuk layar STOCKWISE |
| Server | PC kantor (`php artisan serve`, HTTP port 8001) dan Google Cloud Run (HTTPS, 1 sampai 4 instance) |

### Yang bisa dipakai ulang

| Kebutuhan | Sudah ada |
|---|---|
| Satu pintu perubahan stok | `StockLedgerService`: transaksi, row lock, menolak stok minus |
| Aturan bisnis dokumen | `ItemRequestService`, `PpbDraftService`, `PurchaseOrderService`, `OpnameWorkflowService`, `SalesOrderService` |
| Nomor dokumen | `DocumentNumberService` |
| Cegah dokumen dobel | `DuplicateGuard` |
| Konversi satuan | `UomConverter` |
| Aturan siapa boleh melihat harga | `App\Support\Prices` |
| Audit perubahan user | `ActivityLogger`, termasuk daftar field rahasia yang tidak dicatat |
| IP asli pengunjung | Middleware `TrustProxies` |
| Tabel antrean | `jobs`, `failed_jobs`, `job_batches` sudah ada dan kosong |

### Temuan yang memengaruhi desain

1. **Belum ada worker maupun scheduler di kedua server.** `QUEUE_CONNECTION=sync` dan daftar schedule kosong. Sinkronisasi terjadwal, webhook keluar, dan retry otomatis tidak bisa berjalan sebelum keduanya dipasang.
2. **Server PC melayani satu request pada satu waktu.** `php artisan serve` di Windows tidak mendukung beberapa worker, jadi trafik API akan memperlambat pengguna di kantor.
3. **Server PC memakai HTTP dan `APP_DEBUG=true`.** Keduanya tidak layak untuk API yang diakses pihak luar.
4. **Data PC dan cloud berbeda.** Tiap server punya database sendiri. Satu sistem eksternal harus terhubung ke satu pemasangan saja supaya tidak ada dua versi data.
5. **Cloud Run tidak bisa menjangkau alamat di jaringan kantor** tanpa VPN atau sejenisnya.
6. **Purchase Order wajib lewat Purchase Information** (`po_requires_pi`). Vendor dan harga dipilih Direktur, jadi API tidak boleh membuat PO langsung.
7. **Tabel `purchase_orders` juga berisi baris tunggu** berstatus `MENUNGGU_PO`. Baris itu bukan PO dan tidak boleh ikut keluar lewat API.
8. **NPBG dan RI disimpan per baris barang**, bukan header dan detail. API mengelompokkannya per nomor dokumen.
9. **Nama `sync_batches` dan `sync_logs` sudah dipakai** arsip sinkronisasi Accurate lama (218 MB). Tabel baru memakai nama lain dan arsip tidak disentuh.
10. **27 dari 87 token login tidak punya tanggal kedaluwarsa.** Token itu sebaiknya ditinjau terpisah dari modul ini.
11. **Sinkronisasi Accurate sudah dihapus atas keputusan pemilik.** Rencana ini hanya menyiapkan tempat untuk konektor, tidak membuat konektor Accurate.

## 2. Rekomendasi desain

- **Tetap satu aplikasi.** Modul ditaruh di `app/Services/Integration`, tanpa microservice.
- **API eksternal terpisah dari API layar.** Route baru di `/api/v1`, dengan controller dan bentuk respons sendiri. Perubahan layar tidak akan merusak sistem mitra.
- **Data masuk selalu lewat service yang ada.** API tidak menulis langsung ke tabel stok atau dokumen, dan approval Manager serta Direktur tetap berlaku.
- **Setiap integrasi punya identitas sendiri**, yaitu satu user layanan yang tidak bisa login. Dokumen yang dibuat API jadi jelas asalnya.
- **Endpoint ditulis di kode, pengaturannya di layar.** Administrator dapat menyalakan, mematikan, memberi izin, dan membatasi endpoint. Administrator tidak dapat membuat endpoint baru yang membaca tabel sembarang, karena itu membuka kebocoran data.
- **Koneksi keluar dapat dibuat penuh dari layar**: URL, autentikasi, request, mapping, dan jadwal.
- **Konektor memakai satu kontrak**: `authenticate`, `send`, `fetchPage`, dan `testConnection`. Konektor pertama adalah REST/JSON generik. SOAP, SAP, atau Odoo ditambah sebagai konektor baru tanpa mengubah engine.

### Satu kode untuk semua tempat pemasangan

Keputusan pemilik, 23 Desember 2026: modul harus sama di jaringan kantor, Cloud Run, atau server lain. Kode dan migration identik. Yang berbeda hanya konfigurasi server (`.env`):

| Hal | Jaringan kantor | Cloud Run | Server lain (VPS, Docker) |
|---|---|---|---|
| Sistem yang bisa dihubungkan | Sistem di jaringan kantor dan internet | Sesama cloud dan internet | Sesuai jaringannya |
| Alamat internal | Diizinkan per alamat atau rentang IP lewat konfigurasi | Ditolak, kecuali didaftarkan | Ditolak, kecuali didaftarkan |
| HTTP tanpa enkripsi | Boleh diizinkan, hanya untuk alamat internal yang terdaftar | Ditolak | Ditolak, kecuali alamat internal terdaftar |
| Worker dan jadwal | Windows Task Scheduler | Cloud Scheduler dan Cloud Run Job | Cron atau supervisor |
| Web server | Perlu diganti dari `php artisan serve` sebelum trafik API ramai | Sudah siap | Apache atau Nginx |

- Tanpa konfigurasi, semua pemasangan memakai aturan paling ketat.
- Worker memakai perintah artisan yang sama di semua tempat.
- Integrasi, key, dan credential disimpan per pemasangan. Konfigurasi integrasi bisa diekspor dan diimpor ke pemasangan lain, tanpa credential.
- Cloud tidak bisa menjangkau sistem di jaringan kantor tanpa VPN. Sebaliknya, server kantor bisa memanggil sistem di cloud.

### Menu

Tujuh halaman, supaya tidak terlalu padat: **Dashboard, Integrations, Published API, Webhooks, Synchronization, Logs, Documentation.** Credential, izin, IP, dan mapping berada di dalam halaman detail tiap integrasi.

## 3. Diagram arsitektur

```text
 MASUK (inbound)                                KELUAR (outbound)

 Sistem eksternal                               Sistem eksternal
      | HTTPS + API key                               ^
      v                                               | HTTPS
 +----------------------------+            +----------------------------+
 | Gateway /api/v1            |            | OutboundClient             |
 | key > IP > rate limit      |            | cek SSRF, timeout, retry   |
 | > scope > idempotency      |            +----------------------------+
 +----------------------------+                       ^
      |                                    +----------------------------+
      v                                    | Konektor (REST/JSON, ...)  |
 +----------------------------+            +----------------------------+
 | Controller + Resource v1   |                       ^
 +----------------------------+            +----------------------------+
      |                                    | Mapping Engine             |
      v                                    +----------------------------+
 +----------------------------+                       ^
 | Service STOCKWISE yang ada |            +----------------------------+
 | (request, stok, PR, opname)|<-----------| Sync Engine / Webhook      |
 +----------------------------+            | (worker antrean)           |
      |            |                       +----------------------------+
      v            v event, transaksi sama            ^
 +----------+  +--------------------+                 |
 | Data     |  | integration_events |-----------------+
 +----------+  +--------------------+

 Semua jalur menulis ke api_logs, dengan data rahasia disamarkan.
```

Event disimpan dalam transaksi yang sama dengan datanya. Jika transaksi batal, event ikut batal. Jika sistem mitra mati, event tetap menunggu dan dikirim ulang.

## 4. Skema database

Semua tabel di bawah ini baru. Tidak ada kolom tabel lama yang diubah. Tiap migration punya rollback yang hanya menghapus tabel baru.

| Tabel | Isi utama | Aturan |
|---|---|---|
| `integrations` | name, system_name, connector, base_url, status (DRAFT, ACTIVE, INACTIVE), settings, service_user_id, created_by, updated_by | soft delete, name unik |
| `integration_credentials` | integration_id, auth_type, secret (terenkripsi), hint, expires_at, revoked_at | FK integrations |
| `integration_scopes` | integration_id, scope | unik per pasangan |
| `integration_ip_rules` | integration_id, cidr, ALLOW atau DENY | FK integrations |
| `api_keys` | integration_id, prefix, key_hash, expires_at, last_used_at, revoked_at, replaced_by_id | prefix unik |
| `api_endpoint_settings` | route_name, is_enabled, rate_limit | route_name unik |
| `api_idempotency_keys` | integration_id, key, request_hash, response, expires_at | unik (integration_id, key) |
| `integration_endpoints` | integration_id, name, method, path, headers, query, body, timeout, retry, response_path | FK integrations |
| `integration_mappings` | integration_id, name, direction, entity, version, is_active | FK integrations |
| `integration_field_mappings` | mapping_id, source_path, target_field, data_type, transform, default, is_required, condition, sort | unik (mapping_id, target_field) |
| `integration_code_maps` | mapping_id, field, external_value, local_value | unik (mapping_id, field, external_value) |
| `integration_record_links` | integration_id, entity, external_id, local_id, content_hash | unik (integration_id, entity, external_id) |
| `integration_events` | uuid, type, subject_type, subject_id, payload, occurred_at | uuid unik, index (type, occurred_at) |
| `webhook_subscriptions` | integration_id, direction, event_type, url, secret (terenkripsi), is_active | FK integrations |
| `webhook_deliveries` | subscription_id, event_id, status, attempts, next_attempt_at, response_status | unik (subscription_id, event_id) |
| `webhook_receipts` | subscription_id, external_event_id, payload, status | unik (subscription_id, external_event_id) |
| `integration_syncs` | integration_id, endpoint_id, mapping_id, direction, mode, schedule, batch_size, conflict_rule, cursor, next_run_at | index next_run_at |
| `integration_sync_runs` | sync_id, trigger, status, jumlah baru, berubah, dilewati, gagal, waktu mulai dan selesai | index (sync_id, started_at) |
| `integration_sync_errors` | run_id, external_id, message, payload tersamar | FK runs |
| `api_logs` | request_id, integration_id, direction, method, path, status, duration_ms, ip, ukuran, error, retry_count, isi tersamar | index (integration_id, created_at), (status, created_at) |
| `api_usage_daily` | date, integration_id, route, jumlah, gagal, total durasi | unik (date, integration_id, route) |

Perbedaan dari daftar awal:

- Scope disimpan per integrasi. Daftar scope yang sah ada di kode, sama seperti `Rbac.php`.
- `sync_schedules` dan `sync_jobs` digabung ke `integration_syncs` dan `integration_sync_runs`.
- `integration_record_links` ditambah. Tabel ini mencegah data dobel saat sinkronisasi diulang.
- Isi log usulan disimpan 30 hari, sedangkan statistik harian disimpan seterusnya.

## 5. Daftar endpoint

### Published API (`/api/v1`)

| Method | Path | Scope | Sumber |
|---|---|---|---|
| GET | `/items`, `/items/{code}` | `items.read` | Master Produk |
| GET | `/inventory/stock` | `stock.read` | Stok per barang dan gudang |
| GET | `/inventory/movements` | `stock.read` | `stock_movements` |
| GET | `/warehouses`, `/warehouse/locations` | `warehouses.read` | Master gudang dan rak |
| GET | `/requests`, `/requests/{number}` | `requests.read` | Item Request |
| POST | `/requests` | `requests.create` | `ItemRequestService`, lalu verifikasi dan approval biasa |
| GET | `/delivery-orders` | `delivery_orders.read` | NPBG per nomor |
| GET | `/receipts` | `receipts.read` | RI per nomor |
| GET | `/purchase-requests` | `purchase_requests.read` | PPB per nomor |
| POST | `/purchase-requests` | `purchase_requests.create` | Masuk sebagai Draft Purchase Request |
| GET | `/purchase-orders` | `purchase_orders.read` | PO, tanpa baris `MENUNGGU_PO` |
| GET | `/sales-orders` | `sales_orders.read` | Sales Order |
| GET | `/customers`, `/vendors` | `partners.read` | Master |
| GET | `/stock-opnames` | `opname.read` | Stock Opname |
| POST | `/webhooks/{subscription}` | tanda tangan HMAC | Webhook masuk |

- Sejak 2026-12-24 semua modul lain juga bisa dibaca (`ModuleData`): master, analisis stok, transfer, penyesuaian, Purchase Information, retur, SQ, Sales Information, BoM, produksi, tracking, akuntansi. Tiap modul punya scope sendiri; layar mengelompokkannya dari `ApiCatalog::GROUPS`. Tabel yang belum ada di server menjawab daftar kosong.
- Harga hanya keluar jika integrasi juga punya scope `prices.read`.
- `POST /purchasing/orders` dari daftar awal diganti `POST /purchase-requests`, karena PO wajib lewat Purchase Information.
- `GET /transactions` diganti endpoint per jenis dokumen, karena STOCKWISE tidak punya satu tabel transaksi.
- **Tidak ada endpoint untuk mengubah stok atau menghapus barang.** Stok hanya berubah lewat dokumen.
- PUT, PATCH, dan DELETE untuk master data ditambah hanya jika ada integrasi nyata yang membutuhkannya.

### Admin (`/api/integrations`, untuk layar)

CRUD integrasi, aktifkan dan nonaktifkan, buat, rotasi, dan cabut key, scope, aturan IP, endpoint, mapping, tes koneksi, preview respons, webhook, jalankan sinkronisasi, log, export log, retry, statistik, dan dokumen OpenAPI.

### Event webhook

| Event | Asal di workflow |
|---|---|
| `item.created`, `item.updated` | Model `Item` |
| `stock.updated` | `StockLedgerService::record` |
| `stock.opname.completed` | `OpnameWorkflowService::approveAndPost` |
| `request.created` | `ItemRequestService::create` |
| `request.approved` | `ItemRequestApprovalService::decide` dan `approvedBySale` |
| `npbg.created` | `ItemRequestFulfillmentService::prepare` dan Delivery Order manual |
| `npbg.completed` | `ItemRequestFulfillmentService::handover` |
| `purchasing.order.created` | `PurchaseOrderService`, hanya PO sebenarnya |

## 6. Arsitektur keamanan

| Area | Aturan |
|---|---|
| API key | Acak 256 bit, hanya hash yang disimpan, tampil penuh satu kali saat dibuat |
| Rotasi | Key baru dibuat, key lama tetap berlaku selama masa transisi, lalu dicabut |
| Izin | Semua ditolak sampai scope diberikan. Key API tidak berlaku di route layar, dan token user tidak berlaku di `/api/v1` |
| Credential keluar | Dienkripsi Laravel, frontend hanya menerima 4 karakter terakhir |
| HTTPS | Wajib secara bawaan. HTTP hanya untuk alamat internal yang didaftarkan di konfigurasi server |
| Rate limit | Per key dan per endpoint, dengan respons 429 dan `Retry-After` |
| SSRF | Cek hasil DNS, tolak localhost, jaringan privat yang tidak terdaftar, dan alamat metadata (selalu ditolak), koneksi dikunci ke IP yang sudah dicek, redirect tidak diikuti |
| Alamat internal | Didaftarkan lewat konfigurasi server, tidak dari layar |
| Webhook | HMAC-SHA256 atas waktu dan isi, ditolak jika lebih dari 5 menit atau ID event sudah pernah diterima |
| Request berulang | `Idempotency-Key` wajib untuk POST. Key sama dengan isi berbeda ditolak 409 |
| Log | Header autentikasi, password, token, dan field rahasia disamarkan sebelum disimpan |
| Error | Pesan umum dan `request_id`, tanpa stack trace, terlepas dari `APP_DEBUG` |
| Transformasi | Daftar fungsi tetap: trim, huruf besar, format tanggal, kali, konversi satuan, peta kode, gabung teks. Tidak ada kode bebas |
| Akses layar | Permission baru `integration.view`, `integration.manage`, `integration.credentials`, `integration.logs`, awalnya hanya Super Admin |
| Audit | Perubahan konfigurasi masuk `ActivityLogger` yang sudah ada |

OAuth 2.0 untuk koneksi keluar (client credentials) masuk Phase 2. OAuth 2.0 untuk sistem yang mengakses STOCKWISE ditunda sampai ada mitra yang mewajibkannya, karena API key dengan scope, batas IP, dan masa berlaku sudah mencakup kebutuhan awal.

## 7. Roadmap

Setiap phase selesai dengan test, dokumentasi, dan persetujuan sebelum lanjut. Layar hanya berisi fungsi yang backend-nya sudah berjalan.

| Phase | Hasil | Dinyatakan selesai jika |
|---|---|---|
| 1. Foundation | Integrasi, API key, scope, batas IP, rate limit, log dasar, endpoint GET, `POST /requests`, idempotency | Sistem luar membaca stok dengan key, ditolak tanpa scope, dan request dobel tidak membuat dua dokumen |
| 2. Integration Engine | Wizard koneksi, OutboundClient dengan proteksi SSRF, semua jenis autentikasi keluar, tes koneksi, visual mapping | Data API luar tampil di preview dan lolos validasi mapping |
| 3. Advanced | Worker dan scheduler, webhook masuk dan keluar, sinkronisasi manual, terjadwal, dan berbasis event, retry | Sinkronisasi diulang tanpa data dobel, dan webhook gagal terkirim ulang |
| 4. Monitoring | Dashboard, statistik, detail dan export log, retry dari layar, pembersihan log | Angka dashboard sama dengan isi log |
| 5. Dokumentasi | OpenAPI 3.1, Swagger UI, link terbatas untuk developer luar, uji beban | Developer luar bisa terhubung hanya dari dokumentasi |

Rate limit, log dasar, dan proteksi SSRF dimajukan dari Phase 4, karena API tidak aman dibuka tanpa ketiganya.

Test wajib mencakup 15 skenario di permintaan awal: key salah, token kedaluwarsa, scope, rate limit, mapping, tanda tangan webhook, retry, request dobel, konflik, timeout, kegagalan API luar, SSRF, dan lainnya. Seluruh test yang sudah ada juga dijalankan di tiap phase.

## 8. Risiko dan mitigasi

| Risiko | Dampak | Mitigasi |
|---|---|---|
| Dua server dengan data berbeda | Mitra membaca data yang salah | Tiap mitra terhubung ke satu pemasangan, dan nama pemasangan ikut di setiap respons API |
| Worker mati tanpa diketahui | Webhook dan sinkronisasi berhenti | Dashboard menampilkan waktu terakhir worker aktif |
| Trafik API membebani pengguna, terutama di server kantor | Layar lambat | Web server pengganti di kantor, rate limit, batas 100 data per halaman, query memakai index |
| Data dari luar merusak master | Barang atau stok salah | Preview sebelum aktif, validasi wajib, stok tidak bisa ditulis langsung |
| Log membesar | Database penuh | Batas ukuran isi log dan hapus otomatis setelah 30 hari |
| Credential bocor | Akses tidak sah | Enkripsi, rotasi, cabut seketika, batas IP |
| `APP_KEY` diganti | Credential tidak bisa dibaca | Kunci lama didaftarkan di `APP_PREVIOUS_KEYS` saat rotasi |
| Hook event mengganggu workflow | Dokumen gagal disimpan | Event hanya ditambah satu baris data, pengiriman selalu di worker, dan test workflow lama wajib lolos |

## Keputusan yang dibutuhkan

1. **Tempat pemasangan.** Diputuskan: satu sistem yang sama untuk jaringan kantor, cloud, atau server lain. Lihat bagian 2.
2. **Sistem pertama yang dihubungkan.** Belum ditentukan. Phase 1 bisa berjalan tanpa ini.
3. **Purchase Order dari luar.** Masuk sebagai Draft Purchase Request, sehingga aturan Purchase Information tetap berlaku.
4. **Akses menu.** Hanya Super Admin.
