# STOCKWISE — Status Flow (state machines)

> Diperbarui 2026-12-21 dari kode yang berjalan (model + service). Status di sini = nilai kolom `status` di database.
> Semua transisi diberlakukan di **service layer**, bukan dari client. Aksi yang menggerakkan stok berjalan dalam
> satu DB transaction lewat `StockLedgerService` (lihat [calculation-engine.md §6](calculation-engine.md)).
> Approval umum: **Manager → Direktur**; Direktur boleh menyetujui saat masih menunggu Manager (langkah Manager
> dicatat otomatis). Gambar alur: [`../README.md`](../README.md#alur-sistem).

Desain awal (Material Request 12 status, RFQ, Receiving `CHECKING`) sudah diganti; lihat riwayat git file ini.

---

## 1. Item Request (Request Barang) — `ItemRequestService`, `ItemRequestApprovalService`, `ItemRequestFulfillmentService`

Sumber: karyawan, link form publik, **Sales Order** (otomatis saat SO `CONFIRMED`), **MO / Disassembly** (bahan).

```
MENUNGGU ──admin gudang verifikasi (process)──▶ [CEK_LAPANGAN: hanya dari SO] ──▶ APPROVAL_MANAGER ──▶ APPROVAL_DIREKTUR ──▶ (pemenuhan)
   │  DIPROSES = sedang diverifikasi
   └─ approver: kembalikan ──▶ PERLU_PERBAIKAN ──▶ (verifikasi ulang)   ·  tolak ──▶ DITOLAK

pemenuhan (recompute dari baris & NPBG):
   DISIAPKAN          ada NPBG yang sedang disiapkan
   SIAP_DISERAHKAN    NPBG siap diserahkan
   DIPENUHI_SEBAGIAN  sebagian sudah diserahkan
   MENUNGGU_PENGADAAN sisa menunggu PR / PO
   MENUNGGU_BARANG    PO sudah ada, menunggu RI
   SELESAI            tidak ada sisa (diserahkan semua atau ditutup dengan alasan)
DIBATALKAN            sebelum ada yang diserahkan
```

- Verifikasi: admin gudang memilih item master + qty usulan. Request dari SO / MO: item tidak boleh ditukar; SO harus
  masih `CONFIRMED`.
- **Ready Order** (`CEK_LAPANGAN`, sejak 2026-12-31): orang gudang lain, bukan yang memverifikasi, mencocokkan barang fisik dengan
  jumlah di sistem (`item_request.handover`). Tidak cocok → kembali ke admin gudang. Dilewati kalau tidak ada stok sama sekali.
  Setelah Direktur setuju, NPBG-nya langsung `SIAP` kalau jumlahnya sama dengan yang dicek (stok berubah → dicek lagi); barang yang dibeli belakangan tetap ditandai Ready Order sesudahnya.
- Approver boleh mengubah qty disetujui. Qty disetujui = kebutuhan resmi; pemenuhan tidak mengubahnya.
- Kekurangan stok → Draft PR (`allocate`, `shortage_to_ppb`).

## 2. NPBG / Delivery Order (pemenuhan per tahap) — `ItemRequestFulfillmentService`

```
prepare ──▶ DISIAPKAN ──confirm──▶ SIAP ──handover──▶ DISERAHKAN
```

| Langkah | Efek stok |
|---|---|
| `prepare` (NPBG #1, #2 lanjutan …) | `RESERVATION` — stok masih di gudang, tidak bebas lagi |
| `confirm` (qty benar-benar diserahkan) | yang dikurangi: `RELEASE_RESERVATION` |
| `handover` (foto, tanda tangan penerima) | `RELEASE_RESERVATION` + **`STOCK_OUT`** |
| `close` sisa baris (alasan wajib) | tidak ada |

Verifikasi NPBG (alternatif barang, eskalasi ke Bos) — `NpbgVerificationService`:
`DIAJUKAN → DIPROSES → ALTERNATIF_DITAWARKAN → MENUNGGU_RESPON → (PERLU_VERIFIKASI_BOS) → DISETUJUI / DITOLAK → SELESAI`.

## 3. Purchase Request (PPB) — `PpbDraftService`, `PpbApprovalService`

```
Draft PR (DRAFT ──submit──▶ DIAJUKAN)  ← restock Safety Stock / kekurangan Item Request
PPB: MENUNGGU ──Manager (APPROVE_MANAGER)──▶ MENUNGGU_DIREKTUR ──Direktur (APPROVE)──▶ DISETUJUI
     ├─ RETURN (catatan wajib) ──▶ revisi ──DIAJUKAN_ULANG──▶ Manager lagi
     └─ REJECT (alasan) ──▶ DITOLAK
```

Status PPB = log terakhir di `ppb_approvals`. `DISETUJUI` membuat entri PO **`MENUNGGU_PO`** (nomor PO/PPB/…, tanpa
vendor / harga).

**Forecast** (`Inventory\Forecast`, sejak 2027-01-02) = stok − sisa Item Request yang belum diserahkan + PR dan PO yang berjalan.
Permintaan hanya dari Item Request (asal SO / MO ditampilkan). Draft PR tidak ikut dihitung. Di Draft PR, Qty terisi otomatis
sebesar kekurangannya dan tetap bisa diubah.

## 4. Purchase Information → Purchase Order — `PoDraftService`, `PurchaseOrderService`

```
MENUNGGU_PO ──Create PO (createFromPi: vendor + harga pilihan Direktur di PI, 1 PO = 1 supplier)──▶ DRAFT
DRAFT ──Direktur approve──▶ APPROVED ──kirim──▶ SENT ──bukti beli diunggah──▶ DIBELI
APPROVED/SENT/DIBELI ──RI sebagian──▶ PARTIAL_RECEIVED ──RI penuh──▶ RECEIVED
DRAFT ──reject──▶ (kembali DRAFT dengan catatan)   ·  sebelum ada RI ──cancel (alasan)──▶ CANCELLED
```

- Item tanpa pilihan vendor di PI dibuatkan PI dulu. Alur lama Penawaran Harga (`quote_stage` PENAWARAN →
  MENUNGGU_DIREKTUR → DIPILIH) hanya untuk baris yang sudah terlanjur di sana.
- Baris PO: `line_status` `PARTIAL_RECEIVED` / `RECEIVED` dari `qty_received`.

## 5. Receipt (RI) — `RiController`, `RiCorrectionService`, `PurchaseReturnService`

- **RI langsung final**: dibuat = stok masuk (`RECEIVING`) ke gudang yang dipilih, SN dicatat, `qty_received` PO
  naik. Tidak ada approval. Sumber lain: hasil / sisa MO, Disassembly, pengganti retur, barang bekas.
- **Gudang** (sejak 2027-01-02): item baru tidak wajib punya gudang; RI yang menentukan. Item yang sudah punya gudang tetapi
  RI-nya ke gudang lain: pengguna ditanya dulu per item mau disimpan di mana; tanpa jawaban server menolak (`warehouse_id`).
  Gudang di Product Master tidak ikut berubah.
- **Koreksi / batal RI**: `PENDING` (gudang, alasan) ──orang lain dengan `ri.correct_approve`──▶ `APPROVED`
  (`RI_CORRECTION_IN` / `_OUT`, PO dan SN ikut) · `REJECTED` · `CANCELLED` (ditarik pengaju).
- **Retur pembelian**: `DIBUAT ──▶ DIKIRIM` (stok keluar, SN ikut) `──▶ SELESAI` (GANTI_BARANG lewat
  *Receive replacement* / POTONG_TAGIHAN) · `DIBATALKAN` sebelum dikirim.

`ReceivingService` (`DRAFT → CHECKING → CONFIRMED`) adalah desain awal; sekarang hanya dipakai Pengembalian Bekas.

## 6. Sales Quotation — `SalesQuotationService`

```
DRAFT / REVISION ──submit──▶ WAITING ──Direktur──┬─ APPROVED (dibekukan, email + WA ke customer)
                                                 ├─ REJECTED
                                                 └─ REVISION (kembali ke Sales)
APPROVED ──customer terima──▶ CONFIRMED (CLOSED di layar; harga masuk Sales Information)
APPROVED tidak bisa direvisi atau diedit lagi (sejak 2026-12-31): batalkan, lalu buat baru. Revisi (revision + 1) hanya dari REJECTED  ·  CANCELLED
```

Tidak menggerakkan stok.

**Baris SQ & SO** (`App\Support\SalesRows`, menu ⋮): item, section (`SECT`), subsection (`GROUP`), dan note (`NOTE`).
Section berlaku sampai section berikutnya; subsection sampai judul berikutnya. `lines()` = yang dihitung;
`rows()` = semuanya. Item opsional yang belum dipilih tidak masuk total, Sales Information, permintaan ke gudang, maupun API.
Saat customer menerima SQ, Sales mencatat opsi yang diambil; total dihitung ulang tanpa approval baru. `hide_prices` /
`hide_composition` hanya berlaku di dokumen customer (PDF dan Desain Cetakan). Barang yang sama boleh ada di beberapa baris;
di SQ satuan, harga, dan diskonnya harus sama.

## 7. Sales Order — `SalesOrderService`

```
DRAFT ──▶ WAITING (Manager → Direktur) ──▶ CONFIRMED ──semua terkirim / ditutup dengan alasan──▶ DONE
CANCELLED sebelum ada yang diserahkan
```

Harga diambil dari Sales Information. `CONFIRMED` membuat Item Request (customer + tipe "Penjualan"); stok keluar di
serah terima Delivery Order. SO sendiri tidak menggerakkan stok.

**Sales Delivery (SD, surat jalan)** — `SalesDeliveryService`, sejak 2027-01-02: terbentuk sendiri begitu barang SO disiapkan,
satu per pengiriman, nomor `SD/<bulan>/<tahun>/<urut>`, tanpa harga dan tanpa gerakan stok. Status mengikuti pengirimannya:
PREPARED → READY → SHIPPED → DELIVERED. Nomornya ikut ke DMS (`delivery_note_number`).

**Ke DMS (API):** sistem pengiriman baru menerima SO setelah gudang menyiapkan barangnya (hak `only:sales_orders.prepared`),
bukan saat `CONFIRMED`. `progress`: IN_VERIFICATION → IN_REQUEST_APPROVAL → WAITING_PURCHASE → **READY_FOR_PICKUP**
(masuk DMS begitu Direktur setuju, karena Ready Order dicek sebelum approval; PREPARED hanya untuk barang yang dibeli belakangan. Driver boleh berangkat) → PICKED_UP.

## 8. Manufacturing Order & Disassembly — `Mrp\ProductionService`, `Disassembly\DisassemblyService`

```
DRAFT ──▶ WAITING (Manager → Direktur) ──▶ CONFIRMED ──▶ IN_PROGRESS ──▶ TO_CLOSE ──validasi──▶ DONE
CANCELLED sebelum DONE
```

- `CONFIRMED`: bahan diminta lewat Item Request (stok keluar di serah terima DO).
- `IN_PROGRESS`: konsumsi / hasil / scrap dicatat, stok tidak bergerak.
- `DONE`: bahan benar-benar diserahkan gudang dan hasil + sisa material masuk lewat RI sumber MO.
- Disassembly: status sama; komponen hasil bongkar masuk lewat RI.

## 9. Stock Opname — `StockOpname\OpnameWorkflowService`

```
DRAFT ──▶ CONFIRMED ──▶ COUNTING ──▶ REVIEW ──▶ WAITING_APPROVAL ──approve (posting)──▶ POSTED ──▶ DONE
REVIEW ──▶ RECOUNT ──▶ REVIEW   ·  WAITING_APPROVAL ──reject──▶ REVIEW   ·  sebelum POSTED ──▶ CANCELLED
```

Qty buku dibekukan saat mulai hitung; selisih (hitung − beku) diposting `STOCK_ADJUSTMENT`. Barang ber-SN yang turun:
pilih SN yang hilang.

## 10. Stock Adjustment — `StockAdjustmentService`

```
DRAFT ──▶ SUBMITTED ──approve (stok langsung berubah)──▶ POSTED
SUBMITTED ──reject (alasan)──▶ REJECTED ──▶ DRAFT   ·  belum posting ──▶ CANCELLED
```

Pembuat tidak boleh menyetujui dokumennya sendiri. Barang ber-SN yang turun: approver memilih SN yang hilang.
`APPROVED` hanya untuk dokumen lama yang disetujui sebelum 2026-12-31: diposting manual atau dikembalikan ke draft. `POSTED` final; koreksi lewat dokumen reversal.

## 11. Stock Transfer — `StockTransferService`

`POSTED` (langsung, tanpa approval: `TRANSFER_OUT` + `TRANSFER_IN`) ──cancel + alasan──▶ `REVERSED`.
Hanya stok bebas; ditolak bila item sedang dihitung opname di salah satu gudang.

## 12. Modul tracking (desain awal, belum diperiksa ulang terhadap kode)

- **Lend**: `ON_LOAN → PARTIAL_RETURN → RETURNED`, `OVERDUE` bila lewat `due_date`.
- **Borrow**: `BORROWED → PARTIAL → RETURNED`.
- **STPP**: `ACTIVE ⇄ PASSIVE` (RI penarikan / NPBG baru).
- **Ban luar**: `PENDING_RI → CLEAR` (`is_opening` langsung `CLEAR`).
- **Maintenance**: order `OPEN → ON_GOING → COMPLETED`, sub `ON_GOING → COMPLETED`.
- **Pengembalian bekas**: `PENDING → CLEAR` saat RI bekas `CONFIRMED`.

---

## Ringkasan event → stock movement

| Kejadian | Movement |
|---|---|
| NPBG disiapkan | `RESERVATION` |
| NPBG dikurangi / dibatalkan | `RELEASE_RESERVATION` |
| NPBG diserahkan | `STOCK_OUT` |
| RI dibuat (PO, MO, Disassembly, pengganti retur) | `RECEIVING` |
| Koreksi RI disetujui | `RI_CORRECTION_IN` / `RI_CORRECTION_OUT` |
| Retur ke vendor dikirim | `RETURN_OUT` |
| Opname / Adjustment diposting | `STOCK_ADJUSTMENT` |
| Stock Transfer | `TRANSFER_OUT` + `TRANSFER_IN` |
| Go-live | `OPENING_BALANCE` |

Rekomendasi flow akuntansi: [`accounting-flow.html`](accounting-flow.html) (artifact *Flow accounting STOCKWISE*).

## 13. Accounting tahap 1 — `Accounting\InventoryValuation`, `StockJournal`, `JournalService` (migrasi `2026_12_22_100000_accounting_foundation`)

- Sebelum Keuangan menekan **Start valuation**, ledger tetap hanya mencatat qty. Setelahnya setiap movement yang
  mengubah qty aktual mendapat `unit_cost` dan `value` (rata-rata bergerak per item, `item_costs`) dan satu jurnal `STOCK`.
- Saldo awal: harga PO terakhir → harga Purchase Information → ketik sendiri; satu jurnal `OPENING`
  (Persediaan / Ekuitas saldo awal). Barang tanpa harga bernilai 0, diperbaiki lewat **Revalue** (jurnal `REVALUE`).
- Akun: per kategori barang (persediaan, beban pemakaian, HPP; kosong = induknya) lalu akun otomatis per peran.

| Movement | Debit | Kredit |
|---|---|---|
| RI sumber PO | Persediaan | Hutang belum ditagih |
| RI sumber MO | Persediaan | Barang dalam proses |
| RI manual | Persediaan | Penerimaan lain |
| DO untuk SO / tipe Penjualan | HPP | Persediaan |
| DO untuk MO / Disassembly | Barang dalam proses | Persediaan |
| DO lainnya | Beban pemakaian (dimensi divisi · pelanggan) | Persediaan |
| Retur dikirim | Klaim retur ke vendor | Persediaan |
| Opname / Adjustment ± | Persediaan / Beban selisih | Pendapatan selisih / Persediaan |
| Koreksi RI ± | seperti RI asal, @ harga RI | |
| Stock Transfer | — (nilai item tetap) | |

Jurnal tidak pernah diedit. Jurnal umum (`MANUAL`) bisa dibalik (`REVERSAL`); jurnal dari stok dibalik oleh
dokumennya sendiri. Gagal menilai tidak pernah menghentikan gudang (savepoint, dilaporkan ke log).
