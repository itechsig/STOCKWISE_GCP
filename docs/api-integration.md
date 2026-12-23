# API & Integration: memasang dan memakai

Menunya ada di aplikasi **Settings → API & Integration**, hanya untuk Super Admin. Rancangan lengkapnya ada di [api-integration-plan.md](api-integration-plan.md).

## Memasang di sebuah server

Kode dan migration sama di semua tempat. Yang berbeda hanya langkah 2 dan 3.

1. Jalankan migration. Migration ini hanya membuat tabel baru dan empat permission.

   ```
   php artisan migrate --path=database/migrations/2026_12_23_120000_api_integration_management.php
   ```

   Sebelum itu, menu menampilkan "not active yet" dan `/api/v1` menjawab 503.

2. Isi `.env` atau variabel environment:

   | Kunci | Kantor | Cloud |
   |---|---|---|
   | `INTEGRATION_INSTANCE` | mis. `STOCKWISE KANTOR` | mis. `STOCKWISE CLOUD` |
   | `INTEGRATION_INTERNAL_NETWORKS` | mis. `10.10.20.0/24` | kosong |
   | `INTEGRATION_RATE_LIMIT` | 120 | 120 |
   | `INTEGRATION_LOG_DAYS` | 30 | 30 |

   Panggilan HTTP biasa hanya diterima dari alamat di `INTEGRATION_INTERNAL_NETWORKS`. Selain itu wajib HTTPS. Localhost dan alamat metadata cloud tidak pernah bisa dituju.

3. Jalankan worker setiap menit. Worker mengirim webhook dan menjalankan sinkronisasi terjadwal. Tanpa worker, API dan tombol "Run now" tetap berfungsi, dan dashboard memberi tahu kalau worker dibutuhkan tetapi tidak berjalan.

   **Windows (server kantor)**, sekali saja di Command Prompt sebagai Administrator. Sesuaikan lokasi `php.exe`:

   ```
   schtasks /Create /TN "STOCKWISE Integrations" /SC MINUTE /MO 1 /RU SYSTEM /TR "cmd /c cd /d C:\Users\user\Documents\01.STICKWISEE\backend && C:\path\ke\php.exe artisan stockwise:integrations"
   ```

   **Cloud Run**: buat Cloud Run Job dari image, service account, dan pengaturan yang sama dengan job `stockwise-migrate`, dengan perintah `php artisan stockwise:integrations`. Jalankan tiap menit (`* * * * *`) lewat Cloud Scheduler.

   **Linux atau Docker**: cron

   ```
   * * * * * cd /var/www/html && php artisan stockwise:integrations
   ```

   atau satu proses yang terus berjalan di supervisor: `php artisan stockwise:integrations --loop`. Mulai ulang proses ini setiap kali kode diperbarui.

   Dua worker sekaligus tidak masalah: hanya satu yang bekerja. Di lebih dari satu server, `CACHE_STORE` harus `database` atau `redis`.

`APP_KEY` mengenkripsi kredensial. Kalau diganti, simpan kunci lama di `APP_PREVIOUS_KEYS`.

## Memberi sistem lain akses ke STOCKWISE

1. **Integrations → New integration**, isi nama. Base URL boleh kosong.
2. Di langkah Authentication, centang haknya, batasi alamat IP jika perlu, lalu buat API key. Key hanya tampil sekali.
3. Activate.
4. **Copy API docs link** menghasilkan link dokumentasi untuk developer mereka. Isinya hanya hak integrasi itu, berlaku 14 hari.

```
curl https://alamat-stockwise/api/v1/ping -H "Authorization: Bearer swk_..."
curl "https://alamat-stockwise/api/v1/inventory/stock?warehouse_code=GUDANG" -H "Authorization: Bearer swk_..."
```

Membuat dokumen butuh `Idempotency-Key` yang baru untuk tiap dokumen. Item Request mengikuti verifikasi dan approval biasa. Permintaan pembelian masuk sebagai Draft Purchase Request.

## Mengambil dari atau mengirim ke sistem lain

1. Isi Base URL dan kredensialnya.
2. **Requests**: tambah request, isi letak datanya (mis. `data.items`), lalu Send test request.
3. **Field mapping**: hubungkan field, atau Match by name, lalu coba dengan contoh data. Tidak ada yang disimpan saat mencoba.
4. **Synchronization**: pilih mapping, request, dan jadwalnya.

Yang dijaga saat data masuk:

- Data dicari dari ID luar, lalu kode (atau nama untuk customer dan vendor), sehingga tidak dobel.
- Kode dan satuan barang yang sudah ada tidak bisa diganti. Stok tidak pernah diubah.
- Kalau data juga diubah di STOCKWISE: data mereka yang dipakai, data STOCKWISE yang dipakai, atau ditanyakan dulu ("Ask me").

## Webhook

- **STOCKWISE mengirim**: ditandatangani `X-Stockwise-Signature: t=<waktu>,v1=<HMAC-SHA256 dari "<t>.<isi>">`. Kalau gagal, dicoba lagi setelah 1, 5, 30, 120, dan 720 menit, lalu bisa dikirim ulang dari layar.
- **STOCKWISE menerima**: tiap webhook punya alamat dan secret sendiri. Event dengan ID yang sama hanya diproses sekali.

## Menambah konektor atau endpoint

- **Konektor** (mis. SOAP): buat class yang mengikuti `App\Services\Integration\Connectors\Connector`, lalu daftarkan di `ConnectorRegistry::CONNECTORS`. Mesin sinkronisasi tidak berubah.
- **Endpoint baru**: tambahkan di `ApiCatalog::endpoints()` dan datanya di `DataReader::ENTITIES`. Route, izin, dan dokumentasi mengikuti.

## Test

`php artisan test tests/Feature/Integration` dan `npm run e2e -- integration`.
