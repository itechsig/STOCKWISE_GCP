<?php

namespace App\Support\Rbac;

/**
 * Single source of truth for RBAC (docs/roles-permissions.md).
 * Consumed by RoleSeeder / PermissionSeeder and by the `permission` middleware
 * (to reject unknown slugs early).
 */
final class Rbac
{
    /** roleSlug => [name, description]; the description lists its tasks, one per line (≤ 255 characters) */
    /**
     * The six roles, one per job. Each description lists what the role can do, one feature per line.
     * Merged on 2026-11-20 (migration simplify_roles): Anak Gudang + Lapangan Gudang -> Gudang, BOS -> Direktur.
     */
    public const ROLES = [
        'super_admin' => ['Super Admin', "Akses penuh ke semua fitur
Kelola user, role & hak akses
Pengaturan & audit log"],
        'direktur' => ['Direktur', "Approval akhir: Request Barang, PPB, NPBG & PO
Dashboard executive & semua laporan
Keputusan akhir klarifikasi NPBG
Important Request: buat & pantau
Approval Stock Adjustment (selisih Stock Opname)"],
        'admin_gudang' => ['Gudang', "Master Produk, stok & Kartu Stock
Request Barang: verifikasi & serah terima
PPB, RI, Retur Pembelian
Stock opname: jadwal, hitung, review & ajukan approval
Tracking, Manufaktur & sync Accurate"],
        'purchasing' => ['Purchasing', "Lengkapi PO dari PPB yang disetujui (vendor & harga), ajukan ke Direktur
Upload bukti pembelian (status Sudah dibeli)
Vendor, Purchase Information, Retur Pembelian & laporan pengadaan"],
        'sales' => ['Sales', "Sales Quotation: buat, kirim ke pelanggan, catat PO pelanggan, konfirmasi jadi Sales Order
Sales Information & Master Pelanggan
Pantau pengiriman (Item Request & Delivery Order)"],
        'manager' => ['Manager', "Approval tahap 1: Request Barang, PPB & NPBG manual
Ubah jumlah disetujui & beri catatan
Approval Stock Adjustment (selisih Stock Opname)"],
        'karyawan' => ['Karyawan', "Buat Request Barang / Jasa & pantau statusnya
Dapat notifikasi saat barang siap diambil"],
        // 2026-12-22, migration accounting_foundation
        'keuangan' => ['Keuangan', "Bagan akun & akun per kategori barang
Saldo awal & nilai persediaan
Jurnal otomatis, jurnal umum & laporan"],
    ];

    /** group => [slug => human name] */
    public const PERMISSIONS = [
        'profile' => [
            'profile.view_own' => 'Lihat profil sendiri',
            'profile.update_own' => 'Ubah profil sendiri',
            'notification.view_own' => 'Lihat notifikasi sendiri',
        ],
        'user_management' => [
            'user.view' => 'Lihat user',
            'user.create' => 'Buat user',
            'user.update' => 'Ubah user',
            'user.delete' => 'Hapus user',
            'user.assign_role' => 'Assign role ke user',
            'role.view' => 'Lihat role',
            'role.manage' => 'Kelola role',
            'permission.view' => 'Lihat permission',
            'permission.manage' => 'Kelola permission',
        ],
        'master_data' => [
            'master.category.view' => 'Lihat kategori',
            'master.category.manage' => 'Kelola kategori',
            'master.unit.view' => 'Lihat satuan',
            'master.unit.manage' => 'Kelola satuan',
            'master.warehouse.view' => 'Lihat gudang',
            'master.warehouse.manage' => 'Kelola gudang',
            'master.location.view' => 'Lihat rak',
            'master.location.manage' => 'Kelola rak',
            'master.site.view' => 'Lihat site',
            'master.site.manage' => 'Kelola site',
            'master.vendor.view' => 'Lihat vendor',
            'master.vendor.manage' => 'Kelola vendor',
            'master.customer.view' => 'Lihat pelanggan',
            'master.customer.manage' => 'Kelola pelanggan',
            'master.project.view' => 'Lihat proyek',
            'master.project.manage' => 'Kelola proyek',
            'master.workshop.view' => 'Lihat bengkel',
            'master.workshop.manage' => 'Kelola bengkel',
            'master.department.view' => 'Lihat divisi',
            'master.department.manage' => 'Kelola divisi',
            'master.employee.view' => 'Lihat karyawan (roster)',
            'master.employee.manage' => 'Kelola karyawan (roster)',
        ],
        'item_inventory' => [
            'item.view' => 'Lihat Master Produk',
            'item.lookup' => 'Cari barang (untuk Request Barang / PPB)',
            'item.create' => 'Tambah barang / jasa ke Master Produk',
            'item.update' => 'Ubah barang di Master Produk',
            'item.delete' => 'Hapus barang dari Master Produk',
            'item.import' => 'Import barang dari Excel',
            'item.safety_stock.view' => 'Lihat safety stock',
            'item.safety_stock.update' => 'Ubah safety stock',
            'item.safety_stock.resolve_conflict' => 'Selesaikan konflik safety stock',
            'item.lead_time.update' => 'Ubah lead time',
            'item.alias.view' => 'Lihat alias barang',
            'item.alias.match' => 'Cocokkan barang (alias)',
            'inventory.view' => 'Lihat stok (inventory)',
            'inventory.view_analysis' => 'Lihat Analisis & Safety Stock (Restock)',
            'inventory.transfer' => 'Transfer stok antar gudang',
            'stock_movement.view' => 'Lihat Kartu Stock (pergerakan stok)',
        ],
        // NPBG asli — mirror ARINV/ARINVDET dari Accurate (read-mostly, hanya field
        // kepemilikan Stockwise yang bisa diubah). Diisi lewat Sync Accurate.
        // Request Barang (ItemRequestController) — karyawan request, admin gudang jadikan NPBG / PPB
        'item_request' => [
            'item_request.create' => 'Buat Request Barang & pantau milik sendiri',
            'item_request.view' => 'Lihat semua Request Barang',
            'item_request.process' => 'Verifikasi Request Barang (cocokkan barang & jumlah, kirim ke approval)',
            'item_request.approve_manager' => 'Approval Manager: Request Barang (ubah jumlah & catatan)',
            'item_request.approve_director' => 'Approval Direktur: Request Barang (akhir, bisa langsung tanpa Manager)',
            'item_request.handover' => 'Gudang: siapkan & serah terima (tetapkan jumlah, foto, tanda tangan)',
        ],
        'npbg' => [
            'npbg.view' => 'Lihat NPBG',
            // NPBG manual (Tambah NPBG, bukan dari request): Manager lalu Direktur
            'npbg.approve_manager' => 'Approval Manager: NPBG manual',
            'npbg.approve_director' => 'Approval Direktur: NPBG manual (setelah Manager)',
            'npbg.create' => 'Buat NPBG manual (perlu approval Manager & Direktur)',
            'npbg.update' => 'Ubah field NPBG (tipe/klasifikasi/proyek/dll)',
        ],
        // Klarifikasi/Verifikasi Barang — kasus barang beda type/spesifikasi.
        'npbg_verification' => [
            'npbg.verification.view' => 'Lihat klarifikasi/verifikasi barang NPBG',
            'npbg.verification.manage' => 'Ajukan/proses/tawarkan alternatif/eskalasi klarifikasi',
            'npbg.verification.respond' => 'Terima/tolak barang alternatif (Maintenance)',
            'npbg.verification.bos_decide' => 'Keputusan akhir BOS untuk klarifikasi',
        ],
        'stock_opname' => [
            'opname.view' => 'Lihat stock opname',
            'opname.schedule' => 'Jadwalkan stock opname',
            'opname.count' => 'Input stok fisik',
            'opname.submit' => 'Submit hasil opname',
            'opname.review' => 'Review hasil opname',
            'opname.approve' => 'Approve opname (buat adjustment)',
            'opname.reject' => 'Reject opname',
            'opname.request_recount' => 'Minta hitung ulang',
            'opname.view_variance' => 'Lihat stok sistem & selisih opname (auditor, tanpa aksi)',
        ],
        // three people by rule (StockAdjustmentService): creator, approver and poster are never the same user
        'stock_adjustment' => [
            'adjustment.view' => 'Lihat Stock Adjustment',
            'adjustment.create' => 'Buat & submit Stock Adjustment',
            'adjustment.approve' => 'Approve / reject Stock Adjustment (bukan buatan sendiri)',
            'adjustment.post' => 'Posting Stock Adjustment yang sudah disetujui ke stok',
        ],
        // Mirror Accurate REQUISITION/REQUISITIONDET — read-only (sync), tapi bisa juga dibuat manual.
        'ppb' => [
            'ppb.view' => 'Lihat PPB',
            'ppb.create' => 'Draft PPB & ajukan PPB (dari Request Barang / Restock)',
            'ppb.approve' => 'Approve PPB Accurate (satu tahap)',
            // PPB STOCKWISE (bukan dari Accurate): dua tahap, Manager lalu Direktur
            'ppb.approve_manager' => 'Approval Manager: PPB STOCKWISE',
            'ppb.approve_director' => 'Approval Direktur: PPB STOCKWISE (lalu jadi Menunggu PO)',
        ],
        // Mirror Accurate APINV/APITMDET — read-only, lihat AccurateSyncService::syncRi().
        // Terpisah dari grup 'receiving' (alur internal DRAFT->CHECKING->CONFIRMED).
        'ri' => [
            'ri.view' => 'Lihat RI',
            'ri.create' => 'Buat RI dari PO (partial atau selesai), dari pengembalian bekas, atau manual',
            // a wrong receipt is corrected / cancelled only through a request somebody else approves (RiCorrectionService)
            'ri.correct' => 'Ajukan koreksi / pembatalan RI',
            'ri.correct_approve' => 'Setujui koreksi / pembatalan RI (bukan ajuan sendiri)',
        ],
        'purchase_return' => [
            'purchase_return.view' => 'Lihat retur pembelian',
            'purchase_return.manage' => 'Buat & kelola retur pembelian (kirim ke vendor, selesaikan, batalkan)',
        ],
        'purchasing' => [
            'rfq.view' => 'Lihat Price List',
            'rfq.create' => 'Buat Price List',
            'rfq.update' => 'Ubah Price List',
            'rfq.send' => 'Kirim Price List ke vendor',
            'rfq.select' => 'Pilih quote Price List',
            'po.view' => 'Lihat PO',
            'po.create' => 'Buat / lengkapi PO (vendor & harga) dan upload bukti pembelian',
            'po.update' => 'Ubah PO',
            'po.approve' => 'Approve PO non-STOCKWISE',
            // PO STOCKWISE (bukan dari Accurate) disetujui Direktur
            'po.approve_director' => 'Approval Direktur: PO STOCKWISE',
            'po.send' => 'Kirim PO ke vendor & upload bukti pembelian (Sudah dibeli)',
            'po.cancel' => 'Batalkan PO',
        ],
        'tracking' => [
            'lend.view' => 'Lihat Lend', 'lend.create' => 'Buat Lend', 'lend.update' => 'Ubah Lend', 'lend.return' => 'Proses pengembalian Lend',
            'borrow.view' => 'Lihat Borrow', 'borrow.create' => 'Buat Borrow', 'borrow.update' => 'Ubah Borrow', 'borrow.return' => 'Proses pengembalian Borrow',
            'stpp.view' => 'Lihat STPP', 'stpp.create' => 'Buat STPP', 'stpp.update' => 'Ubah STPP', 'stpp.return' => 'Proses penarikan STPP',
            'tyre.view' => 'Lihat Ban Luar', 'tyre.create' => 'Buat penggantian ban', 'tyre.update' => 'Ubah penggantian ban', 'tyre.close' => 'Tutup (RI ban lama)',
            'maintenance.view' => 'Lihat Maintenance', 'maintenance.create' => 'Buat SPK', 'maintenance.update' => 'Ubah SPK', 'maintenance.complete' => 'Selesaikan SPK',
            'manufacturing.view' => 'Lihat Manufaktur', 'manufacturing.create' => 'Buat MA/MJ', 'manufacturing.update' => 'Ubah MA/MJ', 'manufacturing.complete' => 'Selesaikan MA/MJ',
            'used_return.view' => 'Lihat Pengembalian Bekas', 'used_return.create' => 'Buat pengembalian bekas', 'used_return.update' => 'Ubah pengembalian bekas', 'used_return.close' => 'Tutup pengembalian bekas',
        ],
        'mrp' => [
            'mrp.view' => 'Manufacturing: lihat BoM, Manufacturing Order, riwayat & laporan produksi',
            'mrp.bom.manage' => 'Manufacturing: buat, ubah, aktifkan & arsipkan BoM',
            'mrp.create' => 'Manufacturing: buat & ubah Manufacturing Order draft',
            'mrp.confirm' => 'Manufacturing: ajukan MO ke approval, ubah material setelah disetujui',
            'mrp.approve_manager' => 'Manufacturing: approval MO tahap Manager',
            'mrp.approve_director' => 'Manufacturing: approval MO tahap Direktur',
            'mrp.record' => 'Manufacturing: mulai produksi, catat pemakaian komponen, hasil & scrap',
            'mrp.validate' => 'Manufacturing: validasi & posting MO, izinkan pemakaian/hasil di luar rencana, tandai sudah dicatat di Accurate',
            'mrp.cancel' => 'Manufacturing: batalkan MO & balik posting MO selesai',
        ],
        // Sales Order: barangnya keluar lewat Item Request → Delivery Order (Penjualan)
        'sales' => [
            'so.view' => 'Sales Order: lihat',
            'so.create' => 'Sales Order: buat, ubah draft & ajukan ke approval',
            'so.approve_manager' => 'Sales Order: approval tahap Manager',
            'so.approve_director' => 'Sales Order: approval tahap Direktur',
            'so.process' => 'Sales Order: minta barang ke gudang & selesaikan',
            'so.cancel' => 'Sales Order: batalkan',
            // Sales Quotation: harga & syarat disetujui Direktur sebelum jadi Sales Order
            'sq.view' => 'Sales Quotation: lihat',
            'sq.create' => 'Sales Quotation: buat, revisi, kirim ke pelanggan, catat & cek PO pelanggan, konfirmasi jadi SO',
            'sq.approve' => 'Sales Quotation: approval Direktur (setujui, tolak, minta revisi)',
            // Sales Information: data referensi penjualan (harga per pelanggan, spesifikasi, syarat)
            'si.view' => 'Sales Information: lihat',
            'si.manage' => 'Sales Information: buat & ubah',
        ],
        'disassembly' => [
            'disassembly.view' => 'Disassembly: lihat Disassembly Order, riwayat & laporan pembongkaran',
            'disassembly.create' => 'Disassembly: buat & ubah Disassembly Order draft',
            'disassembly.confirm' => 'Disassembly: ajukan pembongkaran ke approval, ubah komponen setelah disetujui',
            'disassembly.approve_manager' => 'Disassembly: approval tahap Manager',
            'disassembly.approve_director' => 'Disassembly: approval tahap Direktur',
            'disassembly.record' => 'Disassembly: mulai pembongkaran, catat hasil baik, scrap & hilang',
            'disassembly.validate' => 'Disassembly: validasi & posting, izinkan hasil di luar rencana, tandai sudah dicatat di Accurate',
            'disassembly.cancel' => 'Disassembly: batalkan & balik posting pembongkaran selesai',
        ],
        'dashboard_report' => [
            'dashboard.karyawan' => 'Dashboard Karyawan',
            'dashboard.gudang' => 'Dashboard Gudang',
            'dashboard.opname' => 'Dashboard Opname',
            'dashboard.lapangan' => 'Dashboard Lapangan',
            'dashboard.purchasing' => 'Dashboard Purchasing',
            'dashboard.executive' => 'Dashboard Executive',
            'report.items' => 'Laporan Master Barang',
            'report.inventory' => 'Laporan inventory',
            'report.npbg' => 'Laporan NPBG',
            'report.ppb' => 'Laporan PPB',
            'report.ri' => 'Laporan RI',
            'report.opname' => 'Laporan opname',
            'report.stock_movement' => 'Laporan stock movement',
            'report.procurement' => 'Laporan procurement',
            'export.excel' => 'Export Excel',
            'export.csv' => 'Export CSV',
            'export.pdf' => 'Export PDF',
        ],
        'system' => [
            'audit_log.view' => 'Lihat audit log',
            'settings.view' => 'Lihat settings',
            'settings.update' => 'Ubah settings',
            'print_template.manage' => 'Kelola desain cetakan (template cetak dokumen)',
        ],
        // Accounting step 1 (docs/accounting-flow.html): values never reach the warehouse
        'accounting' => [
            'accounting.view' => 'Accounting: lihat bagan akun, jurnal, persediaan bernilai & laporan',
            'accounting.setup' => 'Accounting: kelola bagan akun, akun per kategori, saldo awal & revaluasi persediaan',
            'accounting.journal' => 'Accounting: buat jurnal umum & jurnal balik',
        ],
        // API & Integration (docs/api-integration-plan.md): Super Admin only
        'integration' => [
            'integration.view' => 'API & Integration: lihat integrasi, webhook & sinkronisasi',
            'integration.manage' => 'API & Integration: kelola integrasi, mapping, webhook & sinkronisasi',
            'integration.credentials' => 'API & Integration: kelola API key & kredensial',
            'integration.logs' => 'API & Integration: lihat, ekspor & ulangi log API',
        ],
        'important_request' => [
            'important_request.access' => 'Important Request: lihat & kerjakan tugas yang ditugaskan, berdiskusi',
            'important_request.create' => 'Important Request: buat & tugaskan instruksi, review hasil',
            'important_request.view_all' => 'Important Request: pantau semua request (admin)',
            'important_request.analytics' => 'Important Request: analitik (Tracking & Analytic)',
        ],
    ];

    /**
     * roleSlug => list of permission slugs, or ['*'] for all.
     * Mirrors the matrix in docs/roles-permissions.md §3.
     */
    public const MATRIX = [
        'super_admin' => ['*'],

        'karyawan' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access',
            'item.lookup', 'item_request.create',
            'dashboard.karyawan',
            'export.excel', 'export.csv', 'export.pdf',
        ],

        'admin_gudang' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access', 'important_request.create',
            'master.category.view', 'master.unit.view', 'master.warehouse.view', 'master.warehouse.manage', 'master.location.view', 'master.location.manage',
            'master.site.view', 'master.vendor.view', 'master.customer.view', 'master.project.view',
            'master.workshop.view', 'master.department.view', 'master.employee.view',
            'item.view', 'item.create', 'item.update', 'item.delete', 'item.import',
            'item.safety_stock.view', 'item.safety_stock.update', 'item.safety_stock.resolve_conflict',
            'item.lead_time.update', 'item.alias.view', 'item.alias.match',
            'inventory.view', 'inventory.view_analysis', 'inventory.transfer', 'stock_movement.view',
            'npbg.view', 'npbg.create', 'npbg.update',
            'item_request.create', 'item_request.view', 'item_request.process', 'item_request.handover',
            'npbg.verification.view', 'npbg.verification.manage', 'npbg.verification.respond',
            'opname.view', 'opname.schedule', 'opname.count', 'opname.submit',
            // a stock adjustment is approved by the Manager or the Direktur, not by who counted and reviewed it
            'opname.review', 'opname.request_recount', 'opname.view_variance',
            // made by one, posted by another of the warehouse after the Manager / Direktur approved
            'adjustment.view', 'adjustment.create', 'adjustment.post',
            'ppb.view', 'ppb.create', 'ri.view', 'ri.create', 'ri.correct',
            'purchase_return.view', 'purchase_return.manage',
            'lend.view', 'lend.create', 'lend.update', 'lend.return',
            'borrow.view', 'borrow.create', 'borrow.update', 'borrow.return',
            'stpp.view', 'stpp.create', 'stpp.update', 'stpp.return',
            'tyre.view', 'tyre.create', 'tyre.update', 'tyre.close',
            'maintenance.view', 'maintenance.create', 'maintenance.update', 'maintenance.complete',
            'manufacturing.view', 'manufacturing.create', 'manufacturing.update', 'manufacturing.complete',
            'used_return.view', 'used_return.create', 'used_return.update', 'used_return.close',
            'mrp.view', 'mrp.bom.manage', 'mrp.create', 'mrp.confirm', 'mrp.record', 'mrp.validate', 'mrp.cancel',
            'disassembly.view', 'disassembly.create', 'disassembly.confirm', 'disassembly.record', 'disassembly.validate', 'disassembly.cancel',
            'so.view',
            'dashboard.gudang', 'dashboard.lapangan', 'dashboard.opname',
            'report.items', 'report.inventory', 'report.npbg', 'report.ppb', 'report.ri', 'report.opname',
            'report.stock_movement', 'report.procurement',
            'export.excel', 'export.csv', 'export.pdf',
            'audit_log.view', 'settings.view',
        ],

        'purchasing' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access', 'important_request.create',
            'master.vendor.view', 'master.vendor.manage', 'master.category.view', 'master.unit.view',
            'master.warehouse.view',
            'item.view', 'item.alias.view',
            'inventory.view', 'inventory.view_analysis', 'stock_movement.view',
            'ppb.view', 'ri.view',
            'purchase_return.view', 'purchase_return.manage',
            'rfq.view', 'rfq.create', 'rfq.update', 'rfq.send', 'rfq.select',
            'po.view', 'po.create', 'po.update', 'po.approve', 'po.send', 'po.cancel',
            'dashboard.purchasing',
            'report.procurement', 'report.ppb', 'report.ri', 'export.excel', 'export.csv', 'export.pdf',
        ],

        'sales' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access', 'important_request.create',
            'master.customer.view', 'master.customer.manage', 'master.unit.view', 'master.warehouse.view',
            'item.lookup', 'item.view', 'item.alias.view', 'inventory.view',
            'item_request.create',
            'so.view', 'so.create', 'so.process', 'so.cancel',
            'sq.view', 'sq.create', 'si.view', 'si.manage',
            'export.excel', 'export.csv', 'export.pdf',
        ],

        'manager' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access', 'important_request.create',
            'item_request.approve_manager',
            'ppb.view', 'ppb.approve_manager', 'npbg.view', 'npbg.approve_manager', 'ri.correct_approve',
            'mrp.view', 'mrp.approve_manager', 'disassembly.view', 'disassembly.approve_manager',
            'so.view', 'so.approve_manager', 'sq.view', 'si.view',
            // Stock Adjustment: approve (post to the Stock Ledger) or send back the opname's variances
            'opname.view', 'opname.view_variance', 'opname.approve', 'opname.reject',
            'adjustment.view', 'adjustment.approve', 'adjustment.post',
        ],

        // Direktur: approval akhir + everything BOS / Management used to see (read only)
        'direktur' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access', 'important_request.create', 'important_request.view_all', 'important_request.analytics',
            'item_request.approve_director',
            'ppb.view', 'ppb.approve_director', 'po.view', 'po.approve_director', 'npbg.view', 'npbg.approve_director',
            'mrp.approve_director', 'disassembly.approve_director', 'so.view', 'so.approve_director',
            'sq.view', 'sq.approve', 'si.view',
            'inventory.view', 'inventory.view_analysis', 'stock_movement.view', 'item.view',
            'npbg.verification.view', 'npbg.verification.bos_decide',
            'ri.view', 'purchase_return.view', 'ri.correct_approve',
            'opname.view', 'opname.view_variance', 'opname.approve', 'opname.reject',
            'adjustment.view', 'adjustment.approve', 'adjustment.post',
            'lend.view', 'borrow.view', 'stpp.view', 'tyre.view', 'maintenance.view',
            'manufacturing.view', 'used_return.view', 'mrp.view', 'disassembly.view',
            'dashboard.executive',
            'report.items', 'report.inventory', 'report.npbg', 'report.ppb', 'report.ri', 'report.opname',
            'report.stock_movement', 'report.procurement',
            'export.excel', 'export.csv', 'export.pdf',
            'audit_log.view',
            'accounting.view',
        ],

        'keuangan' => [
            'profile.view_own', 'profile.update_own', 'notification.view_own',
            'important_request.access',
            'item.view', 'inventory.view', 'stock_movement.view', 'po.view', 'ri.view', 'so.view',
            'accounting.view', 'accounting.setup', 'accounting.journal',
            'export.excel', 'export.csv', 'export.pdf',
        ],
    ];

    /** Flat list of every known permission slug. */
    public static function allPermissionSlugs(): array
    {
        return array_merge(...array_map('array_keys', array_values(self::PERMISSIONS)));
    }

    /** Resolve a role's permission slugs, expanding the ['*'] wildcard. */
    public static function permissionsForRole(string $roleSlug): array
    {
        $entries = self::MATRIX[$roleSlug] ?? [];

        if ($entries === ['*']) {
            return self::allPermissionSlugs();
        }

        return $entries;
    }
}
