<?php

namespace App\Support\Printing;

use App\Models\DisassemblyOrder;
use App\Models\ImportantRequest;
use App\Models\ItemRequest;
use App\Models\MrpBom;
use App\Models\MrpProduction;
use App\Models\Npbg;
use App\Models\Ppb;
use App\Models\PpbDraft;
use App\Models\PriceListDraft;
use App\Models\PurchaseOrder;
use App\Models\PurchaseReturn;
use App\Models\Ri;
use App\Models\SalesOrder;
use App\Models\SalesQuotation;
use App\Models\StockAdjustmentDoc;
use App\Models\StockOpname;
use App\Models\StockTransfer;
use App\Models\User;
use App\Support\Prices;
use App\Support\SalesRows;
use Illuminate\Support\Facades\DB;

/**
 * The documents a print design (Desain Cetakan) can be made for, the data fields each offers to a design and how
 * one document is read into them. A field is [label, type]: text, date, datetime, number or money. Money is left
 * empty for who may not see prices (Prices: purchase or sale).
 *
 * Every document gives `header` (one value per field) and `lines` (one row per item, the item table's columns).
 */
final class PrintCatalog
{
    /** shared by every document: placed anywhere in a design */
    public const COMMON = [
        'company_name' => ['Nama perusahaan', 'text'],
        'company_address' => ['Alamat perusahaan', 'text'],
        'company_phone' => ['Telepon perusahaan', 'text'],
        'company_email' => ['Email perusahaan', 'text'],
        'doc_title' => ['Judul dokumen', 'text'],
        'printed_at' => ['Tanggal cetak', 'datetime'],
        'printed_by' => ['Dicetak oleh', 'text'],
        'page' => ['Halaman', 'number'],
        'pages' => ['Jumlah halaman', 'number'],
        'line_count' => ['Jumlah baris barang', 'number'],
    ];

    /** records a document links to: "feature" => its columns (image = a picture, e.g. a user's signature) */
    public const GROUPS = [
        'vendor' => ['name' => ['Nama', 'text'], 'code' => ['Kode', 'text'], 'phone' => ['Telepon', 'text'], 'email' => ['Email', 'text'], 'address' => ['Alamat', 'text']],
        'customer' => ['name' => ['Nama', 'text'], 'code' => ['Kode', 'text'], 'address' => ['Alamat', 'text'], 'phone' => ['Telepon', 'text'], 'email' => ['Email', 'text'], 'tax_no' => ['NPWP', 'text']],
        'warehouse' => ['code' => ['Kode', 'text'], 'name' => ['Nama', 'text'], 'address' => ['Alamat', 'text'], 'notes' => ['Catatan', 'text']],
        'user' => ['name' => ['Nama', 'text'], 'position' => ['Jabatan', 'text'], 'email' => ['Email', 'text'], 'phone' => ['Telepon', 'text'], 'signature' => ['Tanda tangan', 'image']],
        'company' => ['name' => ['Nama', 'text'], 'address' => ['Alamat', 'text'], 'phone' => ['Telepon', 'text'], 'email' => ['Email', 'text'], 'website' => ['Website', 'text'], 'logo' => ['Logo', 'image']],
        'item' => ['code' => ['Kode', 'text'], 'name' => ['Nama', 'text'], 'unit' => ['Satuan stok', 'text'], 'category' => ['Kategori', 'text'],
            'category_parent' => ['Kategori induk (Accurate)', 'text'], 'kind' => ['Jenis (Barang / Jasa / Liquid)', 'text'], 'type' => ['Tipe', 'text'],
            'serial' => ['Pakai nomor seri', 'bool'], 'lead_time' => ['Lead time (hari)', 'number'], 'default_warehouse' => ['Gudang default', 'text'], 'stock' => ['Stok saat ini', 'number']],
    ];

    /** per document: path => [group, label] */
    public const RELATIONS = [
        'DO' => ['creator' => ['user', 'Dibuat oleh']],
        'PR' => ['creator' => ['user', 'Dibuat oleh']],
        'PO' => ['vendor' => ['vendor', 'Supplier'], 'creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui oleh']],
        'RI' => ['vendor' => ['vendor', 'Vendor'], 'wh' => ['warehouse', 'Gudang penerima'], 'creator' => ['user', 'Dibuat oleh']],
        'SQ' => ['customer' => ['customer', 'Customer'], 'sales' => ['user', 'Sales'], 'creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui oleh']],
        'SO' => ['customer' => ['customer', 'Customer'], 'sales' => ['user', 'Sales'], 'creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui Direktur']],
        'SD' => ['customer' => ['customer', 'Customer'], 'sales' => ['user', 'Sales']],
        'OPNAME' => ['wh' => ['warehouse', 'Gudang'], 'creator' => ['user', 'Dibuat oleh'], 'counter_user' => ['user', 'Penghitung'], 'approver' => ['user', 'Disetujui oleh']],
        'ADJUSTMENT' => ['wh' => ['warehouse', 'Gudang'], 'creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui oleh']],
        'TRANSFER' => ['from_wh' => ['warehouse', 'Gudang asal'], 'to_wh' => ['warehouse', 'Gudang tujuan'], 'creator' => ['user', 'Dibuat oleh']],
        'RETURN' => ['vendor' => ['vendor', 'Vendor'], 'creator' => ['user', 'Dibuat oleh']],
        'REQ' => ['creator' => ['user', 'Peminta']],
        'PRDRAFT' => ['creator' => ['user', 'Dibuat oleh']],
        'PI' => ['creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui oleh']],
        'MO' => ['creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui Direktur']],
        'BOM' => ['creator' => ['user', 'Dibuat oleh']],
        'DSA' => ['creator' => ['user', 'Dibuat oleh'], 'approver' => ['user', 'Disetujui Direktur']],
        'IR' => ['creator' => ['user', 'Dibuat oleh']],
    ];

    public const SYSTEM = [
        'doc_title' => ['Judul dokumen', 'text'], 'printed_at' => ['Tanggal cetak', 'datetime'], 'printed_by' => ['Dicetak oleh', 'text'],
        'page' => ['Halaman', 'number'], 'pages' => ['Jumlah halaman', 'number'], 'line_count' => ['Jumlah baris barang', 'number'],
    ];

    /** @return array<string, array{label:string, title:string, permissions:string[], prices:?string, header:array, lines:array}> */
    public static function types(): array
    {
        return [
            'DO' => [
                'label' => 'Delivery Order (NPBG)', 'title' => 'NOTA PENGELUARAN BARANG GUDANG', 'permissions' => ['npbg.view'], 'prices' => null,
                'header' => [
                    'number' => ['No. NPBG', 'text'], 'date' => ['Tgl. NPBG', 'date'], 'customer' => ['Pelanggan', 'text'],
                    'ship_address' => ['Alamat kirim', 'text'], 'division' => ['Divisi peminta', 'text'], 'type' => ['Tipe NPBG', 'text'],
                    'classification' => ['Klasifikasi', 'text'], 'notes' => ['Keterangan', 'text'], 'project' => ['Nama proyek', 'text'],
                    'requester' => ['Peminta', 'text'], 'issued_by' => ['Dikeluarkan oleh', 'text'], 'total_qty' => ['Total kuantitas', 'number'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Deskripsi barang', 'text'],
                    'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'serials' => ['No. seri', 'text'], 'requester' => ['Peminta', 'text'],
                    'note' => ['Catatan', 'text'], 'warehouse' => ['Gudang', 'text'], 'rack' => ['Rak', 'text'],
                ],
            ],
            'PR' => [
                'label' => 'Purchase Request (PPB)', 'title' => 'PERMINTAAN PEMBELIAN BARANG', 'permissions' => ['ppb.view'], 'prices' => null,
                'header' => [
                    'number' => ['No. PPB', 'text'], 'date' => ['Tgl. PPB', 'date'], 'needed_date' => ['Tgl. diperlukan', 'date'],
                    'division' => ['Divisi', 'text'], 'notes' => ['Keterangan', 'text'], 'status' => ['Status', 'text'], 'requester' => ['Peminta', 'text'],
                    'total_qty' => ['Total kuantitas', 'number'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Deskripsi barang', 'text'],
                    'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'requester' => ['Peminta', 'text'], 'note' => ['Catatan', 'text'],
                    'qty_ordered' => ['Kts dipesan', 'number'], 'qty_received' => ['Kts diterima', 'number'],
                ],
            ],
            'PO' => [
                'label' => 'Purchase Order', 'title' => 'PURCHASE ORDER', 'permissions' => ['po.view'], 'prices' => 'purchase',
                'header' => [
                    'number' => ['No. PO', 'text'], 'date' => ['Tgl. PO', 'date'], 'expected_date' => ['Tgl. diharapkan', 'date'], 'status' => ['Status', 'text'],
                    'vendor_name' => ['Supplier', 'text'], 'vendor_address' => ['Alamat supplier', 'text'], 'vendor_phone' => ['Telepon supplier', 'text'],
                    'ship_to_name' => ['Kirim ke', 'text'], 'ship_to_address' => ['Alamat kirim', 'text'], 'requester' => ['Peminta', 'text'],
                    'division' => ['Divisi', 'text'], 'notes' => ['Catatan', 'text'], 'subtotal' => ['Subtotal', 'money'], 'tax' => ['Pajak', 'money'],
                    'total' => ['Total', 'money'], 'approved_by' => ['Disetujui oleh', 'text'], 'approved_at' => ['Tgl. disetujui', 'date'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Deskripsi barang', 'text'],
                    'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'price' => ['Harga satuan', 'money'], 'amount' => ['Jumlah', 'money'],
                    'qty_received' => ['Kts diterima', 'number'],
                ],
            ],
            'RI' => [
                'label' => 'Receipt (RI)', 'title' => 'PENERIMAAN BARANG', 'permissions' => ['ri.view'], 'prices' => 'purchase',
                'header' => [
                    'number' => ['No. RI', 'text'], 'date' => ['Tgl. RI', 'date'], 'vendor' => ['Vendor', 'text'], 'po_number' => ['No. PO', 'text'],
                    'pr_number' => ['No. PPB', 'text'], 'delivery_note' => ['No. surat jalan', 'text'], 'sender' => ['Pengirim', 'text'],
                    'division' => ['Divisi', 'text'], 'notes' => ['Keterangan', 'text'], 'checker' => ['Pemeriksa', 'text'],
                    'warehouse' => ['Gudang', 'text'], 'source' => ['Sumber', 'text'], 'total_qty' => ['Total kuantitas', 'number'], 'total' => ['Total nilai', 'money'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Deskripsi barang', 'text'],
                    'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'stock_qty' => ['Kts stok', 'number'], 'stock_unit' => ['Satuan stok', 'text'],
                    'serials' => ['No. seri', 'text'], 'rack' => ['Rak', 'text'], 'price' => ['Harga satuan', 'money'], 'amount' => ['Jumlah', 'money'],
                ],
            ],
            'SQ' => [
                'label' => 'Sales Quotation', 'title' => 'PENAWARAN HARGA', 'permissions' => ['sq.view'], 'prices' => 'sale',
                'header' => [
                    'number' => ['No. SQ', 'text'], 'revision' => ['Revisi', 'number'], 'date' => ['Tgl. penawaran', 'date'], 'valid_until' => ['Berlaku sampai', 'date'],
                    'customer' => ['Customer', 'text'], 'contact_person' => ['Contact person', 'text'], 'business_unit' => ['Business unit', 'text'],
                    'billing_address' => ['Alamat penagihan', 'text'], 'ship_address' => ['Alamat kirim', 'text'], 'delivery_terms' => ['Syarat pengiriman', 'text'],
                    'payment_terms' => ['Syarat pembayaran', 'text'], 'rfq_reference' => ['Referensi RFQ', 'text'], 'sender' => ['Pengirim', 'text'],
                    'responsible' => ['Sales', 'text'], 'notes' => ['Catatan', 'text'], 'terms' => ['Terms & conditions', 'text'],
                    'customer_email' => ['Email customer', 'text'], 'customer_whatsapp' => ['WhatsApp customer', 'text'],
                    'subtotal' => ['Subtotal', 'money'], 'ppn_rate' => ['PPN %', 'number'], 'ppn_amount' => ['PPN', 'money'], 'total' => ['Total', 'money'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'section' => ['Bagian', 'text'], 'kind' => ['Jenis', 'text'], 'item_code' => ['Kode barang', 'text'],
                    'description' => ['Deskripsi', 'text'], 'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'price' => ['Harga', 'money'],
                    'discount' => ['Diskon %', 'number'], 'amount' => ['Jumlah', 'money'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'SO' => [
                'label' => 'Sales Order', 'title' => 'SALES ORDER', 'permissions' => ['so.view'], 'prices' => 'sale',
                'header' => [
                    'number' => ['No. SO', 'text'], 'date' => ['Tgl. SO', 'date'], 'delivery_date' => ['Tgl. kirim', 'date'], 'customer' => ['Customer', 'text'],
                    'customer_po' => ['No. PO customer', 'text'], 'contact_person' => ['PIC customer', 'text'], 'billing_address' => ['Alamat penagihan', 'text'], 'ship_address' => ['Alamat kirim', 'text'], 'payment_terms' => ['Syarat pembayaran', 'text'],
                    'delivery_method' => ['Cara kirim', 'text'], 'responsible' => ['Sales', 'text'], 'notes' => ['Catatan', 'text'], 'terms' => ['Terms & conditions', 'text'], 'status' => ['Status', 'text'],
                    'subtotal' => ['Subtotal', 'money'], 'ppn_rate' => ['PPN %', 'number'], 'ppn_amount' => ['PPN', 'money'], 'total' => ['Total', 'money'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Deskripsi', 'text'], 'qty' => ['Kts', 'number'],
                    'unit' => ['Satuan', 'text'], 'price' => ['Harga', 'money'], 'discount' => ['Diskon %', 'number'], 'amount' => ['Jumlah', 'money'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'SD' => [
                'label' => 'Sales Delivery (Surat Jalan)', 'title' => 'SURAT JALAN', 'permissions' => ['so.view'], 'prices' => null,
                'header' => [
                    'number' => ['No. SD', 'text'], 'date' => ['Tanggal', 'date'], 'so_number' => ['No. SO', 'text'], 'customer' => ['Customer', 'text'], 'customer_po' => ['No. PO customer', 'text'],
                    'contact_person' => ['PIC customer', 'text'], 'ship_address' => ['Alamat kirim', 'text'], 'delivery_method' => ['Cara kirim', 'text'], 'driver' => ['Driver / pengambil', 'text'],
                    'vehicle' => ['Kendaraan', 'text'], 'npbg_number' => ['No. NPBG', 'text'], 'notes' => ['Catatan', 'text'], 'total_qty' => ['Total kuantitas', 'number'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'],
                    'serials' => ['No. seri', 'text'],
                ],
            ],
            'OPNAME' => [
                'label' => 'Stock Opname', 'title' => 'LEMBAR STOCK OPNAME', 'permissions' => ['opname.view'], 'prices' => null,
                'header' => [
                    'number' => ['No. opname', 'text'], 'date' => ['Tgl. jadwal', 'date'], 'warehouse' => ['Gudang', 'text'], 'type' => ['Tipe', 'text'],
                    'status' => ['Status', 'text'], 'notes' => ['Catatan', 'text'], 'counter' => ['Penghitung', 'text'], 'responsible' => ['Penanggung jawab', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'unit' => ['Satuan', 'text'],
                    'system_qty' => ['Stok sistem', 'number'], 'physical_qty' => ['Stok fisik', 'number'], 'difference' => ['Selisih', 'number'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'ADJUSTMENT' => [
                'label' => 'Stock Adjustment', 'title' => 'PENYESUAIAN STOK', 'permissions' => ['adjustment.view', 'adjustment.create', 'adjustment.approve', 'adjustment.post'], 'prices' => null,
                'header' => [
                    'number' => ['No. adjustment', 'text'], 'date' => ['Tanggal', 'date'], 'warehouse' => ['Gudang', 'text'], 'reason' => ['Alasan', 'text'],
                    'notes' => ['Catatan', 'text'], 'status' => ['Status', 'text'], 'created_by' => ['Dibuat oleh', 'text'], 'approved_by' => ['Disetujui oleh', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'unit' => ['Satuan', 'text'],
                    'system_qty' => ['Stok sistem', 'number'], 'actual_qty' => ['Stok aktual', 'number'], 'difference' => ['Selisih', 'number'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'TRANSFER' => [
                'label' => 'Stock Transfer', 'title' => 'PEMINDAHAN BARANG', 'permissions' => ['inventory.view', 'inventory.transfer'], 'prices' => null,
                'header' => [
                    'number' => ['No. transfer', 'text'], 'date' => ['Tanggal', 'date'], 'from_warehouse' => ['Dari gudang', 'text'],
                    'to_warehouse' => ['Ke gudang', 'text'], 'notes' => ['Catatan', 'text'], 'status' => ['Status', 'text'], 'created_by' => ['Dibuat oleh', 'text'],
                    'total_qty' => ['Total kuantitas', 'number'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'],
                    'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'RETURN' => [
                'label' => 'Return ke vendor', 'title' => 'RETUR PEMBELIAN', 'permissions' => ['purchase_return.view'], 'prices' => 'purchase',
                'header' => [
                    'number' => ['No. retur', 'text'], 'date' => ['Tgl. retur', 'date'], 'ri_number' => ['No. RI', 'text'], 'po_number' => ['No. PO', 'text'],
                    'vendor' => ['Vendor', 'text'], 'resolution' => ['Penyelesaian', 'text'], 'reason' => ['Alasan', 'text'], 'notes' => ['Catatan', 'text'],
                    'status' => ['Status', 'text'], 'total' => ['Total nilai', 'money'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Deskripsi barang', 'text'],
                    'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'serials' => ['No. seri', 'text'], 'price' => ['Harga satuan', 'money'], 'amount' => ['Jumlah', 'money'],
                ],
            ],
            'REQ' => [
                'label' => 'Item Request', 'title' => 'PERMINTAAN BARANG', 'prices' => null,
                'permissions' => ['item_request.create', 'item_request.view', 'item_request.approve_manager', 'item_request.approve_director', 'item_request.handover'],
                'header' => [
                    'number' => ['No. request', 'text'], 'date' => ['Tanggal', 'date'], 'needed_date' => ['Tgl. dibutuhkan', 'date'], 'requester' => ['Peminta', 'text'],
                    'division' => ['Divisi', 'text'], 'urgency' => ['Urgensi', 'text'], 'status' => ['Status', 'text'], 'origin' => ['Asal dokumen', 'text'],
                    'notes' => ['Catatan', 'text'], 'verify_note' => ['Catatan admin', 'text'], 'total_qty' => ['Total kuantitas', 'number'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'],
                    'qty_approved' => ['Disetujui', 'number'], 'qty_given' => ['Diserahkan', 'number'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'PRDRAFT' => [
                'label' => 'Draft Purchase Request', 'title' => 'DRAFT PERMINTAAN PEMBELIAN', 'permissions' => ['ppb.create'], 'prices' => null,
                'header' => [
                    'number' => ['No. draft', 'text'], 'date' => ['Tanggal', 'date'], 'needed_date' => ['Tgl. diperlukan', 'date'], 'request_number' => ['No. Item Request', 'text'],
                    'status' => ['Status', 'text'], 'created_by' => ['Dibuat oleh', 'text'], 'total_qty' => ['Total kuantitas', 'number'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'PI' => [
                'label' => 'Purchase Information', 'title' => 'INFORMASI HARGA PEMBELIAN', 'permissions' => ['rfq.view', 'po.approve_director'], 'prices' => 'purchase',
                'header' => [
                    'number' => ['No. draft', 'text'], 'date' => ['Tanggal', 'date'], 'status' => ['Status', 'text'], 'created_by' => ['Dibuat oleh', 'text'],
                    'approved_by' => ['Disetujui oleh', 'text'], 'approved_at' => ['Tgl. disetujui', 'date'], 'notes' => ['Catatan', 'text'], 'done_note' => ['Catatan Direktur', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'unit' => ['Satuan', 'text'], 'vendor' => ['Vendor', 'text'],
                    'price' => ['Harga', 'money'], 'chosen' => ['Dipilih', 'text'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'MO' => [
                'label' => 'Manufacturing Order', 'title' => 'PERINTAH PRODUKSI', 'permissions' => ['mrp.view'], 'prices' => null,
                'header' => [
                    'number' => ['No. MO', 'text'], 'date' => ['Tanggal', 'date'], 'product_code' => ['Kode produk', 'text'], 'product' => ['Produk', 'text'],
                    'planned_qty' => ['Rencana produksi', 'number'], 'product_unit' => ['Satuan produk', 'text'], 'bom' => ['BoM', 'text'], 'priority' => ['Prioritas', 'text'],
                    'planned_start' => ['Rencana mulai', 'date'], 'planned_finish' => ['Rencana selesai', 'date'], 'responsible' => ['Penanggung jawab', 'text'],
                    'status' => ['Status', 'text'], 'notes' => ['Catatan', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'qty_per' => ['Per unit', 'number'], 'qty' => ['Kebutuhan', 'number'], 'unit' => ['Satuan', 'text'],
                ],
            ],
            'BOM' => [
                'label' => 'Bill of Materials', 'title' => 'BILL OF MATERIALS', 'permissions' => ['mrp.view'], 'prices' => null,
                'header' => [
                    'number' => ['Kode BoM', 'text'], 'date' => ['Tgl. berlaku', 'date'], 'product_code' => ['Kode produk', 'text'], 'product' => ['Produk', 'text'],
                    'output_qty' => ['Hasil', 'number'], 'product_unit' => ['Satuan produk', 'text'], 'rev' => ['Revisi', 'number'], 'status' => ['Status', 'text'], 'notes' => ['Catatan', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'qty' => ['Kts', 'number'], 'unit' => ['Satuan', 'text'], 'note' => ['Catatan', 'text'],
                ],
            ],
            'DSA' => [
                'label' => 'Disassembly Order', 'title' => 'PERINTAH PEMBONGKARAN', 'permissions' => ['disassembly.view'], 'prices' => null,
                'header' => [
                    'number' => ['No. order', 'text'], 'date' => ['Tanggal', 'date'], 'product_code' => ['Kode produk', 'text'], 'product' => ['Produk', 'text'],
                    'planned_qty' => ['Rencana bongkar', 'number'], 'product_unit' => ['Satuan produk', 'text'], 'bom' => ['BoM', 'text'], 'responsible' => ['Penanggung jawab', 'text'],
                    'from_warehouse' => ['Gudang asal', 'text'], 'to_warehouse' => ['Gudang hasil', 'text'], 'status' => ['Status', 'text'], 'notes' => ['Catatan', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'item_code' => ['Kode barang', 'text'], 'description' => ['Nama barang', 'text'], 'qty_per' => ['Per unit', 'number'], 'qty' => ['Rencana', 'number'], 'unit' => ['Satuan', 'text'],
                ],
            ],
            'IR' => [
                'label' => 'Important Request', 'title' => 'IMPORTANT REQUEST', 'permissions' => ['important_request.access'], 'prices' => null,
                'header' => [
                    'number' => ['No.', 'text'], 'subject' => ['Judul', 'text'], 'date' => ['Tanggal', 'date'], 'deadline' => ['Batas waktu', 'datetime'], 'priority' => ['Prioritas', 'text'], 'category' => ['Kategori', 'text'],
                    'status' => ['Status', 'text'], 'ref_number' => ['Dokumen terkait', 'text'], 'created_by' => ['Dibuat oleh', 'text'], 'notes' => ['Catatan', 'text'], 'description' => ['Isi', 'text'],
                ],
                'lines' => [
                    'no' => ['No.', 'number'], 'description' => ['Ditugaskan kepada', 'text'], 'position' => ['Jabatan', 'text'], 'status' => ['Status', 'text'], 'submitted_at' => ['Diserahkan', 'datetime'],
                ],
            ],
        ];
    }

    public static function exists(string $type): bool
    {
        return isset(self::types()[$type]);
    }

    public static function canView(User $user, string $type): bool
    {
        return (bool) $user->hasAnyPermission(...(self::types()[$type]['permissions'] ?? ['-']));
    }

    /** the document itself, where having the permission is not enough: an Item Request or Important Request of somebody else */
    public static function canViewDoc(User $user, string $type, int $id): bool
    {
        return match ($type) {
            'REQ' => ($r = ItemRequest::find($id)) === null || $r->requester_id === $user->id || $user->hasPermission('item_request.view')
                || $user->hasAnyPermission(...array_values(\App\Services\ItemRequestApprovalService::PERMISSIONS)),
            'IR' => ($r = ImportantRequest::find($id)) === null || app(\App\Services\ImportantRequest\ImportantRequestService::class)->canView($user, $r),
            default => true,
        };
    }

    public static function seesPrices(User $user, string $type): bool
    {
        return match (self::types()[$type]['prices'] ?? null) {
            'purchase' => Prices::purchase($user),
            'sale' => Prices::sale($user),
            default => true,
        };
    }

    /**
     * The fields a design of this type may use, by "feature" (group) then column: `groups` for the document,
     * `lines` for a row of the item table (its own columns and the item's master record).
     */
    public static function fields(string $type): array
    {
        $t = self::types()[$type];
        $list = fn (array $f, string $prefix = '') => collect($f)->map(fn ($v, $k) => ['key' => $prefix.$k, 'label' => $v[0], 'type' => $v[1]])->values()->all();
        $groups = [['key' => '', 'label' => 'Dokumen: '.$t['label'], 'fields' => $list($t['header'])]];
        foreach (self::RELATIONS[$type] ?? [] as $path => [$group, $label]) {
            $groups[] = ['key' => $path, 'label' => $label, 'fields' => $list(self::GROUPS[$group], $path.'.')];
        }
        $groups[] = ['key' => 'company', 'label' => 'Perusahaan', 'fields' => $list(self::GROUPS['company'], 'company.')];
        $groups[] = ['key' => 'system', 'label' => 'Sistem (halaman, cetak)', 'fields' => $list(self::SYSTEM)];

        return [
            'groups' => $groups,
            'lines' => [
                ['key' => '', 'label' => 'Baris barang', 'fields' => $list($t['lines'])],
                ['key' => 'item', 'label' => 'Barang (master)', 'fields' => $list(self::GROUPS['item'], 'item.')],
            ],
            // kept for older designs: the flat lists
            'header' => $list($t['header'] + self::COMMON),
        ];
    }

    /** path => type of every field of a type: the document's, its records', the item table's (lines.*) */
    public static function typesOf(string $type): array
    {
        $out = [];
        foreach (self::fields($type)['groups'] as $g) {
            foreach ($g['fields'] as $f) {
                $out[$f['key']] = $f['type'];
            }
        }
        foreach (self::COMMON as $k => $f) {
            $out[$k] ??= $f[1];
        }
        foreach (self::fields($type)['lines'] as $g) {
            foreach ($g['fields'] as $f) {
                $out['line:'.$f['key']] = $f['type'];
                $out['lines.'.$f['key']] = $f['type'];
            }
        }

        return $out;
    }

    /** the money fields of a type (left empty for who sees no prices) */
    public static function moneyPaths(string $type): array
    {
        $t = self::types()[$type];

        return ['header' => array_keys(array_filter($t['header'], fn ($f) => $f[1] === 'money')), 'lines' => array_keys(array_filter($t['lines'], fn ($f) => $f[1] === 'money'))];
    }

    /** the latest documents of a type, to preview a design with */
    public static function samples(string $type, int $limit = 20): array
    {
        $rows = match ($type) {
            'DO' => self::grouped(Npbg::query(), 'no_npbg', 'tgl_npbg', $limit),
            'PR' => self::grouped(Ppb::query(), 'no_ppb', 'tgl_ppb', $limit),
            'RI' => self::grouped(Ri::query(), 'no_ri', 'tgl_ri', $limit),
            'PO' => PurchaseOrder::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'SQ' => SalesQuotation::orderByDesc('id')->limit($limit)->get(['id', 'number', 'revision'])->map(fn ($r) => [$r->id, $r->number.($r->revision ? " rev {$r->revision}" : '')]),
            'SO' => SalesOrder::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'SD' => \App\Services\SalesDeliveryService::ready() ? DB::table('item_request_fulfillments')->whereNotNull('sd_number')->orderByDesc('id')->limit($limit)->get(['id', 'sd_number'])->map(fn ($r) => [$r->id, $r->sd_number]) : [],
            'OPNAME' => StockOpname::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'ADJUSTMENT' => StockAdjustmentDoc::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'TRANSFER' => StockTransfer::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'RETURN' => PurchaseReturn::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'REQ' => ItemRequest::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'PRDRAFT' => PpbDraft::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'PI' => PriceListDraft::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'MO' => MrpProduction::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            'BOM' => MrpBom::orderByDesc('id')->limit($limit)->get(['id', 'code', 'revision'])->map(fn ($r) => [$r->id, "{$r->code} rev {$r->revision}"]),
            'DSA' => DisassemblyOrder::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
            // without the titles: some are for a few people only
            'IR' => ImportantRequest::orderByDesc('id')->limit($limit)->get(['id', 'number'])->map(fn ($r) => [$r->id, $r->number]),
        };

        return collect($rows)->map(fn ($r) => ['id' => (int) $r[0], 'label' => (string) $r[1]])->values()->all();
    }

    private static function grouped($query, string $no, string $date, int $limit): array
    {
        return $query->whereNotNull($no)->groupBy($no)->selectRaw("MIN(id) as id, {$no} as no, MAX({$date}) as d")
            ->orderByDesc('d')->orderByDesc('id')->limit($limit)->get()->map(fn ($r) => [$r->id, $r->no])->all();
    }

    /**
     * One document read into its fields: ['header' => [key => value], 'lines' => [[key => value]]] (values raw; the
     * renderer formats them by type). Null when it does not exist.
     */
    public static function load(string $type, int $id): ?array
    {
        $data = match ($type) {
            'DO' => self::npbg($id),
            'PR' => self::ppb($id),
            'PO' => self::po($id),
            'RI' => self::ri($id),
            'SQ' => self::sq($id),
            'SO' => self::so($id),
            'SD' => self::sd($id),
            'OPNAME' => self::opname($id),
            'ADJUSTMENT' => self::adjustment($id),
            'TRANSFER' => self::transfer($id),
            'RETURN' => self::purchaseReturn($id),
            'REQ' => self::request($id),
            'PRDRAFT' => self::prDraft($id),
            'PI' => self::purchaseInfo($id),
            'MO' => self::production($id),
            'BOM' => self::bom($id),
            'DSA' => self::disassembly($id),
            'IR' => self::important($id),
            default => null,
        };
        if ($data === null) {
            return null;
        }
        $data['lines'] = array_values(array_map(fn ($l, $i) => $l + ['no' => $i + 1], $data['lines'], array_keys($data['lines'])));

        return self::related($type, $data);
    }

    /** the records a document links to (vendor, users, warehouses…) and each line's item, read into their columns */
    private static function related(string $type, array $data): array
    {
        $ids = [];
        foreach (self::RELATIONS[$type] ?? [] as $path => [$group]) {
            $ids[$group][] = $data['rel'][$path] ?? null;
        }
        $load = fn (string $table, array $keys, string $col = 'id') => ($keys = array_values(array_unique(array_filter($keys, fn ($v) => $v !== null && $v !== '')))) ? DB::table($table)->whereIn($col, $keys)->get()->keyBy($col) : collect();
        $vendors = $load('vendors', $ids['vendor'] ?? []);
        $customers = $load('customers', $ids['customer'] ?? []);
        $warehouses = $load('warehouses', $ids['warehouse'] ?? []);
        $users = $load('users', $ids['user'] ?? []);
        foreach (self::RELATIONS[$type] ?? [] as $path => [$group]) {
            $id = $data['rel'][$path] ?? null;
            // a document may hold the same name as plain text (customer): {{customer}} keeps printing it, {{customer.phone}} reads the record
            $plain = $data['header'][$path] ?? null;
            $record = match ($group) {
                'vendor' => ($r = $vendors->get($id)) ? ['name' => $r->name, 'code' => $r->code, 'phone' => $r->phone, 'email' => $r->email, 'address' => $r->address] : null,
                'customer' => ($r = $customers->get($id)) ? ['name' => $r->name, 'code' => $r->code, 'address' => $r->address, 'phone' => $r->phone, 'email' => $r->email, 'tax_no' => $r->tax_no] : null,
                'warehouse' => ($r = $warehouses->get($id)) ? ['code' => $r->code, 'name' => $r->name, 'address' => $r->address ?? null, 'notes' => $r->notes ?? null] : null,
                'user' => ($r = $users->get($id)) ? ['name' => $r->name, 'position' => $r->position ?? null, 'email' => $r->email, 'phone' => $r->phone ?? null, 'signature' => self::signature($r->signature_path ?? null)] : null,
                default => null,
            };
            $data['header'][$path] = is_string($plain) ? ($record ? $record + [PrintExpression::PLAIN => $plain] : $plain) : $record;
        }
        unset($data['rel']);

        // the item of every line: by id or by code
        $keys = array_column($data['lines'], '_item');
        $byId = array_filter($keys, fn ($k) => is_int($k) || ctype_digit((string) $k));
        $byCode = array_filter($keys, fn ($k) => is_string($k) && $k !== '' && ! ctype_digit($k));
        $items = DB::table('items as i')->leftJoin('units as u', 'u.id', '=', 'i.unit_id')->leftJoin('categories as c', 'c.id', '=', 'i.category_id')
            ->leftJoin('warehouses as w', 'w.id', '=', 'i.default_warehouse_id')
            ->where(fn ($q) => $q->whereIn('i.id', $byId ?: [0])->orWhereIn('i.code', $byCode ?: ['']))
            ->get(['i.id', 'i.code', 'i.description', 'u.code as unit', 'c.name as category', 'i.accurate_category_induk', 'i.product_kind', 'i.item_type', 'i.manage_sn', 'i.lead_time_days', 'w.name as wh']);
        $stock = $items->isEmpty() ? collect() : DB::table('inventory')->whereIn('item_id', $items->pluck('id'))->groupBy('item_id')->selectRaw('item_id, SUM(actual_qty) q')->pluck('q', 'item_id');
        $byIdMap = $items->keyBy('id');
        $byCodeMap = $items->keyBy('code');
        foreach ($data['lines'] as &$l) {
            $k = $l['_item'] ?? null;
            $r = $k === null ? null : ((is_int($k) || ctype_digit((string) $k)) ? $byIdMap->get((int) $k) : $byCodeMap->get($k));
            $l['item'] = $r ? ['code' => $r->code, 'name' => $r->description, 'unit' => $r->unit, 'category' => $r->category, 'category_parent' => $r->accurate_category_induk,
                'kind' => $r->product_kind, 'type' => $r->item_type, 'serial' => (bool) $r->manage_sn, 'lead_time' => $r->lead_time_days, 'default_warehouse' => $r->wh,
                'stock' => round((float) ($stock[$r->id] ?? 0), 2)] : null;
            unset($l['_item']);
        }
        unset($l);

        return $data;
    }

    /** a user's signature as a picture the print can hold */
    private static function signature(?string $path): ?string
    {
        if (! $path || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($path)) {
            return null;
        }

        return 'data:image/png;base64,'.base64_encode((string) \Illuminate\Support\Facades\Storage::disk('local')->get($path));
    }

    private static function sum(array $lines, string $key): float
    {
        return round(array_sum(array_map(fn ($l) => (float) ($l[$key] ?? 0), $lines)), 2);
    }

    private static function npbg(int $id): ?array
    {
        $row = Npbg::find($id);
        if (! $row) {
            return null;
        }
        $rows = $row->no_npbg ? Npbg::where('no_npbg', $row->no_npbg)->orderBy('id')->get() : collect([$row]);
        $lines = $rows->map(fn ($l) => ['_item' => $l->kode_barang, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $l->kuantitas, 'unit' => $l->satuan,
            'serials' => $l->no_seri, 'requester' => $l->peminta, 'note' => $l->deskripsi, 'warehouse' => $l->lokasi_gudang, 'rack' => $l->lokasi_rak])->all();

        return ['header' => ['number' => $row->no_npbg, 'date' => $row->tgl_npbg, 'customer' => $row->pelanggan, 'ship_address' => $row->alamat_kirim,
            'division' => $row->divisi, 'type' => $row->tipe_npbg, 'classification' => $row->klasifikasi, 'notes' => $row->keterangan, 'project' => $row->nama_proyek,
            'requester' => $row->peminta, 'issued_by' => $row->dikeluarkan_oleh, 'total_qty' => self::sum($lines, 'qty')], 'lines' => $lines,
            'rel' => ['creator' => $row->created_by]];
    }

    private static function ppb(int $id): ?array
    {
        $row = Ppb::find($id);
        if (! $row) {
            return null;
        }
        $rows = $row->no_ppb ? Ppb::where('no_ppb', $row->no_ppb)->orderBy('id')->get() : collect([$row]);
        $lines = $rows->map(fn ($l) => ['_item' => $l->kode_barang, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $l->kuantitas, 'unit' => $l->satuan,
            'requester' => $l->peminta, 'note' => $l->catatan_baris, 'qty_ordered' => $l->qty_dipesan, 'qty_received' => $l->qty_diterima])->all();

        return ['header' => ['number' => $row->no_ppb, 'date' => $row->tgl_ppb, 'needed_date' => $row->tgl_diperlukan, 'division' => $row->divisi,
            'notes' => $row->keterangan, 'status' => $row->status, 'requester' => $row->peminta, 'total_qty' => self::sum($lines, 'qty')], 'lines' => $lines,
            'rel' => ['creator' => $row->created_by]];
    }

    private static function po(int $id): ?array
    {
        $po = PurchaseOrder::with(['vendor', 'items.item:id,code,description', 'items.unit:id,code'])->find($id);
        if (! $po) {
            return null;
        }
        $lines = $po->items->sortBy('id')->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->item?->code, 'description' => $l->item?->description ?? $l->description_raw,
            'qty' => $l->qty, 'unit' => $l->unit?->code, 'price' => $l->unit_price, 'amount' => $l->line_total, 'qty_received' => $l->qty_received])->values()->all();

        return ['header' => ['number' => $po->number, 'date' => $po->date, 'expected_date' => $po->expected_date, 'status' => $po->status,
            'vendor_name' => $po->vendor?->name, 'vendor_address' => $po->supplier_address ?: $po->vendor?->address, 'vendor_phone' => $po->vendor?->phone,
            'ship_to_name' => $po->ship_to_name, 'ship_to_address' => $po->ship_to_address, 'requester' => $po->requester_name, 'division' => $po->divisi,
            'notes' => $po->notes, 'subtotal' => $po->subtotal, 'tax' => $po->tax, 'total' => $po->total,
            'approved_by' => $po->approved_by ? DB::table('users')->where('id', $po->approved_by)->value('name') : null, 'approved_at' => $po->approved_at], 'lines' => $lines,
            'rel' => ['vendor' => $po->vendor_id, 'creator' => $po->created_by, 'approver' => $po->approved_by]];
    }

    private static function ri(int $id): ?array
    {
        $row = Ri::find($id);
        if (! $row) {
            return null;
        }
        $rows = $row->no_ri ? Ri::where('no_ri', $row->no_ri)->orderBy('id')->get() : collect([$row]);
        $lines = $rows->map(fn ($l) => ['_item' => $l->kode_barang, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $l->kuantitas, 'unit' => $l->satuan,
            'stock_qty' => $l->stock_qty ?? $l->kuantitas, 'stock_unit' => $l->base_satuan ?: $l->satuan, 'serials' => $l->no_seri, 'rack' => $l->lokasi_rak,
            'price' => $l->harga_satuan, 'amount' => $l->harga_satuan !== null ? round((float) $l->harga_satuan * (float) $l->kuantitas, 2) : null])->all();

        return ['header' => ['number' => $row->no_ri, 'date' => $row->tgl_ri, 'vendor' => $row->vendor, 'po_number' => $row->no_po, 'pr_number' => $row->no_ppb,
            'delivery_note' => $row->no_surat_jalan, 'sender' => $row->pengirim, 'division' => $row->divisi, 'notes' => $row->keterangan, 'checker' => $row->pemeriksa,
            'warehouse' => $row->lokasi_gudang, 'source' => $row->sumber, 'total_qty' => self::sum($lines, 'qty'), 'total' => self::sum($lines, 'amount')], 'lines' => $lines,
            'rel' => ['vendor' => $row->vendor_id, 'creator' => $row->created_by, 'wh' => $row->warehouse_id ?? null]];
    }

    private static function sq(int $id): ?array
    {
        $q = SalesQuotation::with(['rows', 'responsible:id,name'])->find($id);
        if (! $q) {
            return null;
        }
        $lines = SalesRows::forDocument($q->rows);

        return ['header' => ['number' => $q->number, 'revision' => $q->revision, 'date' => $q->quotation_date, 'valid_until' => $q->valid_until,
            'customer' => $q->customer_name, 'contact_person' => $q->contact_person, 'business_unit' => $q->business_unit, 'billing_address' => $q->billing_address,
            'ship_address' => $q->delivery_address, 'delivery_terms' => $q->delivery_terms, 'payment_terms' => $q->payment_terms, 'rfq_reference' => $q->rfq_reference,
            'sender' => $q->sender_name, 'responsible' => $q->responsible?->name, 'notes' => $q->notes, 'terms' => $q->terms_conditions,
            'customer_email' => $q->customer_email, 'customer_whatsapp' => $q->customer_whatsapp,
            'subtotal' => $q->subtotal, 'ppn_rate' => $q->ppn_rate, 'ppn_amount' => $q->ppn_amount, 'total' => $q->total], 'lines' => $lines,
            'rel' => ['customer' => $q->customer_id, 'sales' => $q->responsible_id, 'creator' => $q->created_by, 'approver' => $q->approved_by ?? $q->decided_by]];
    }

    private static function so(int $id): ?array
    {
        $o = SalesOrder::with(['rows', 'responsible:id,name'])->find($id);
        if (! $o) {
            return null;
        }
        $lines = SalesRows::forDocument($o->rows);

        return ['header' => ['number' => $o->number, 'date' => $o->order_date, 'delivery_date' => $o->delivery_date, 'customer' => $o->customer_name,
            'customer_po' => $o->customer_po, 'contact_person' => $o->contact_person, 'billing_address' => $o->billing_address, 'ship_address' => $o->delivery_address, 'payment_terms' => $o->payment_terms,
            'delivery_method' => \App\Services\SalesOrderService::deliveryText($o->delivery_method ?? null, $o->delivery_note ?? null),
            'responsible' => $o->responsible?->name, 'notes' => $o->notes, 'terms' => $o->terms_conditions, 'status' => $o->status,
            'subtotal' => $o->subtotal, 'ppn_rate' => $o->ppn_rate, 'ppn_amount' => $o->ppn_amount, 'total' => $o->total], 'lines' => $lines,
            'rel' => ['customer' => $o->customer_id, 'sales' => $o->responsible_id, 'creator' => $o->created_by, 'approver' => $o->approved_director_by]];
    }

    private static function sd(int $id): ?array
    {
        $d = app(\App\Services\SalesDeliveryService::class)->find($id);
        if (! $d) {
            return null;
        }
        $lines = array_map(fn ($l) => ['_item' => $l['item_id']] + $l, $d['lines']);

        return ['header' => ['number' => $d['number'], 'date' => $d['date'], 'so_number' => $d['sales_order']['number'], 'customer' => $d['customer_name'], 'customer_po' => $d['customer_po'],
            'contact_person' => $d['contact_person'], 'ship_address' => $d['delivery_address'], 'delivery_method' => \App\Services\SalesOrderService::deliveryText($d['delivery_method'], $d['delivery_note']),
            'driver' => $d['driver'] ?? $d['taken_by'], 'vehicle' => $d['vehicle'], 'npbg_number' => $d['npbg'], 'notes' => $d['note'], 'total_qty' => self::sum($lines, 'qty')], 'lines' => $lines,
            'rel' => ['customer' => $d['customer_id'], 'sales' => SalesOrder::whereKey($d['sales_order']['id'])->value('responsible_id')]];
    }

    private static function request(int $id): ?array
    {
        $r = ItemRequest::with('lines.item:id,code,description')->find($id);
        if (! $r) {
            return null;
        }
        $lines = $r->lines->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->kode_barang, 'description' => $l->item?->description ?? $l->requestedText(), 'qty' => $l->qty, 'unit' => $l->satuan,
            'qty_approved' => $l->approved_qty, 'qty_given' => $l->fulfilled_qty, 'note' => $l->note])->values()->all();

        return ['header' => ['number' => $r->number, 'date' => $r->request_date ?? $r->created_at, 'needed_date' => $r->needed_date, 'requester' => $r->requester_name, 'division' => $r->divisi,
            'urgency' => $r->urgency, 'status' => \App\Services\ItemRequestApprovalService::STATUS_LABELS[$r->status] ?? $r->status, 'origin' => \App\Support\RequestOrigin::of($r)['number'] ?? null,
            'notes' => $r->note, 'verify_note' => $r->verify_note, 'total_qty' => self::sum($lines, 'qty')], 'lines' => $lines, 'rel' => ['creator' => $r->requester_id]];
    }

    private static function prDraft(int $id): ?array
    {
        $d = PpbDraft::with('lines', 'creator:id,name', 'itemRequest:id,number')->find($id);
        if (! $d) {
            return null;
        }
        $lines = $d->lines->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $l->qty, 'unit' => $l->satuan, 'note' => $l->catatan])->values()->all();

        return ['header' => ['number' => $d->number, 'date' => $d->created_at, 'needed_date' => $d->tgl_diperlukan, 'request_number' => $d->itemRequest?->number, 'status' => $d->status,
            'created_by' => $d->creator?->name, 'total_qty' => self::sum($lines, 'qty')], 'lines' => $lines, 'rel' => ['creator' => $d->created_by]];
    }

    /** one row per item and vendor that gave a price, the Direktur's pick marked */
    private static function purchaseInfo(int $id): ?array
    {
        $d = PriceListDraft::find($id);
        if (! $d) {
            return null;
        }
        $s = app(\App\Services\PriceListDraftService::class)->show($d);
        [$cells, $chosen, $notes, $own] = [(array) $s['cells'], (array) $s['chosen'], (array) $s['notes'], (array) $s['cell_units']];
        $units = DB::table('units')->whereIn('id', array_values($own) ?: [0])->pluck('code', 'id');
        $lines = [];
        foreach ($s['items'] as $i) {
            $priced = collect($s['vendors'])->filter(fn ($v) => isset($cells["{$i['id']}:{$v['id']}"]));
            foreach ($priced->isEmpty() ? [null] : $priced as $v) {
                $k = $v ? "{$i['id']}:{$v['id']}" : '';
                $lines[] = ['_item' => (int) $i['id'], 'item_code' => $i['code'], 'description' => $i['description'], 'unit' => $units[$own[$k] ?? 0] ?? $i['unit'], 'vendor' => $v['name'] ?? null,
                    'price' => $cells[$k] ?? null, 'chosen' => $v && (int) ($chosen[$i['id']] ?? 0) === (int) $v['id'] ? 'Ya' : null, 'note' => $notes[$k] ?? null];
            }
        }

        return ['header' => ['number' => $d->number, 'date' => $d->created_at, 'status' => $d->status, 'created_by' => $d->creator?->name, 'approved_by' => $d->finisher?->name, 'approved_at' => $d->done_at,
            'notes' => $d->note, 'done_note' => $d->done_note], 'lines' => $lines, 'rel' => ['creator' => $d->created_by, 'approver' => $d->done_by]];
    }

    private static function production(int $id): ?array
    {
        $o = MrpProduction::with('components', 'responsible:id,name')->find($id);
        if (! $o) {
            return null;
        }
        $lines = $o->components->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->product_code, 'description' => $l->description, 'qty_per' => $l->qty_per_unit, 'qty' => $l->required_qty, 'unit' => $l->base_unit])->values()->all();

        return ['header' => ['number' => $o->number, 'date' => $o->order_date ?? $o->created_at, 'product_code' => $o->product_code, 'product' => $o->product_name, 'planned_qty' => $o->planned_qty, 'product_unit' => $o->base_unit,
            'bom' => self::bomText($o), 'priority' => $o->priority, 'planned_start' => $o->planned_start, 'planned_finish' => $o->planned_finish,
            'responsible' => $o->responsible?->name, 'status' => $o->status, 'notes' => $o->notes], 'lines' => $lines, 'rel' => ['creator' => $o->created_by, 'approver' => $o->approved_director_by]];
    }

    private static function bom(int $id): ?array
    {
        $b = MrpBom::with('item:id,code,description', 'lines.item:id,code,description')->find($id);
        if (! $b) {
            return null;
        }
        $lines = $b->lines->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->item?->code, 'description' => $l->item?->description, 'qty' => $l->qty, 'unit' => $l->base_unit, 'note' => $l->note])->values()->all();

        return ['header' => ['number' => $b->code, 'date' => $b->effective_date, 'product_code' => $b->item?->code, 'product' => $b->item?->description, 'output_qty' => $b->output(), 'product_unit' => $b->base_unit,
            'rev' => $b->revision, 'status' => $b->status, 'notes' => $b->notes], 'lines' => $lines, 'rel' => ['creator' => $b->created_by]];
    }

    private static function disassembly(int $id): ?array
    {
        $o = DisassemblyOrder::with('components', 'responsible:id,name', 'sourceWarehouse:id,name', 'destWarehouse:id,name')->find($id);
        if (! $o) {
            return null;
        }
        $lines = $o->components->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->product_code, 'description' => $l->description, 'qty_per' => $l->qty_per_unit, 'qty' => $l->planned_qty, 'unit' => $l->base_unit])->values()->all();

        return ['header' => ['number' => $o->number, 'date' => $o->order_date ?? $o->created_at, 'product_code' => $o->product_code, 'product' => $o->product_name, 'planned_qty' => $o->planned_qty, 'product_unit' => $o->base_unit,
            'bom' => self::bomText($o), 'responsible' => $o->responsible?->name, 'from_warehouse' => $o->sourceWarehouse?->name, 'to_warehouse' => ($o->destWarehouse ?? $o->sourceWarehouse)?->name,
            'status' => $o->status, 'notes' => $o->notes], 'lines' => $lines, 'rel' => ['creator' => $o->created_by, 'approver' => $o->approved_director_by]];
    }

    private static function bomText(MrpProduction|DisassemblyOrder $o): ?string
    {
        return $o->bom_code ? $o->bom_code.($o->bom_revision ? " rev {$o->bom_revision}" : '') : null;
    }

    /** the people it is given to are its rows */
    private static function important(int $id): ?array
    {
        $r = ImportantRequest::with('creator:id,name', 'assignees.user:id,name,position')->find($id);
        if (! $r) {
            return null;
        }
        $label = fn (string $s) => \App\Services\ImportantRequest\ImportantRequestService::STATUS_LABELS[$s] ?? $s;
        $lines = $r->assignees->sortBy('id')->map(fn ($a) => ['description' => $a->user?->name, 'position' => $a->user?->position, 'status' => $label($a->status), 'submitted_at' => $a->submitted_at])->values()->all();

        return ['header' => ['number' => $r->number, 'subject' => $r->title, 'date' => $r->sent_at ?? $r->created_at, 'deadline' => $r->deadline, 'priority' => $r->priority, 'category' => $r->category, 'status' => $label($r->status),
            'ref_number' => $r->ref_number, 'created_by' => $r->creator?->name, 'notes' => $r->note, 'description' => $r->description], 'lines' => $lines, 'rel' => ['creator' => $r->created_by]];
    }

    private static function opname(int $id): ?array
    {
        $o = StockOpname::with(['warehouse:id,code,name', 'counter:id,name', 'responsible:id,name', 'items.item:id,code,description,unit_id', 'items.item.unit:id,code'])->find($id);
        if (! $o) {
            return null;
        }
        $lines = $o->items->sortBy('id')->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->item?->code, 'description' => $l->item?->description, 'unit' => $l->item?->unit?->code,
            'system_qty' => $l->system_qty, 'physical_qty' => $l->physical_qty,
            'difference' => $l->physical_qty !== null ? round((float) $l->physical_qty - (float) $l->system_qty, 2) : null, 'note' => $l->note])->values()->all();

        return ['header' => ['number' => $o->number, 'date' => $o->scheduled_date, 'warehouse' => $o->warehouse?->name, 'type' => $o->type, 'status' => $o->status,
            'notes' => $o->notes, 'counter' => $o->counter?->name, 'responsible' => $o->responsible?->name], 'lines' => $lines,
            'rel' => ['wh' => $o->warehouse_id, 'creator' => $o->created_by, 'counter_user' => $o->counted_by, 'approver' => $o->approved_by]];
    }

    private static function adjustment(int $id): ?array
    {
        $d = StockAdjustmentDoc::with(['warehouse:id,code,name', 'creator:id,name', 'approver:id,name', 'lines.item:id,code,description,unit_id', 'lines.item.unit:id,code', 'lines.unit:id,code'])->find($id);
        if (! $d) {
            return null;
        }
        $lines = $d->lines->sortBy('id')->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->item?->code, 'description' => $l->item?->description, 'unit' => $l->unit?->code ?? $l->item?->unit?->code,
            'system_qty' => $l->system_qty, 'actual_qty' => $l->actual_qty, 'difference' => $l->difference, 'note' => $l->note])->values()->all();

        return ['header' => ['number' => $d->number, 'date' => $d->adjustment_date, 'warehouse' => $d->warehouse?->name, 'reason' => $d->reason, 'notes' => $d->notes,
            'status' => $d->status, 'created_by' => $d->creator?->name, 'approved_by' => $d->approver?->name], 'lines' => $lines,
            'rel' => ['wh' => $d->warehouse_id, 'creator' => $d->created_by, 'approver' => $d->approved_by]];
    }

    private static function transfer(int $id): ?array
    {
        $t = StockTransfer::with(['fromWarehouse:id,code,name', 'toWarehouse:id,code,name', 'creator:id,name', 'lines.item:id,code,description,unit_id', 'lines.item.unit:id,code'])->find($id);
        if (! $t) {
            return null;
        }
        $lines = $t->lines->sortBy('id')->map(fn ($l) => ['_item' => $l->item_id, 'item_code' => $l->item?->code, 'description' => $l->item?->description, 'qty' => $l->qty,
            'unit' => $l->item?->unit?->code, 'note' => $l->note])->values()->all();

        return ['header' => ['number' => $t->number, 'date' => $t->transfer_date, 'from_warehouse' => $t->fromWarehouse?->name, 'to_warehouse' => $t->toWarehouse?->name,
            'notes' => $t->notes, 'status' => $t->status, 'created_by' => $t->creator?->name, 'total_qty' => self::sum($lines, 'qty')], 'lines' => $lines,
            'rel' => ['from_wh' => $t->from_warehouse_id, 'to_wh' => $t->to_warehouse_id, 'creator' => $t->created_by]];
    }

    private static function purchaseReturn(int $id): ?array
    {
        $r = PurchaseReturn::with('lines')->find($id);
        if (! $r) {
            return null;
        }
        $lines = $r->lines->sortBy('id')->map(fn ($l) => ['_item' => $l->kode_barang, 'item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => $l->qty, 'unit' => $l->satuan,
            'serials' => $l->serials, 'price' => $l->harga_satuan, 'amount' => $l->harga_satuan !== null ? round((float) $l->harga_satuan * (float) $l->qty, 2) : null])->values()->all();

        return ['header' => ['number' => $r->number, 'date' => $r->tgl_retur, 'ri_number' => $r->no_ri, 'po_number' => $r->no_po, 'vendor' => $r->vendor,
            'resolution' => $r->resolution, 'reason' => $r->reason, 'notes' => $r->note, 'status' => $r->status, 'total' => self::sum($lines, 'amount')], 'lines' => $lines,
            'rel' => ['vendor' => $r->vendor_id, 'creator' => $r->created_by]];
    }
}
