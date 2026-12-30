<?php

namespace App\Services\Integration;

use App\Support\SalesRows;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** The other modules of STOCKWISE for DataReader: masters, warehouse documents, sales, purchasing, production, tracking and accounting. */
trait ModuleData
{
    private const GOODS = ['line' => 'integer', 'item_code' => 'string', 'description' => 'string', 'qty' => 'decimal', 'unit' => 'string'];

    /** entity => [label, the field that names a record, fields] */
    public const MODULES = [
        'item_categories' => ['Item categories', 'id', ['id' => 'integer', 'name' => 'string', 'path' => 'string', 'level' => 'integer', 'parent_id' => 'integer', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'units' => ['Units', 'code', ['code' => 'string', 'name' => 'string', 'category' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'item_units' => ['Unit conversions of items', 'id', ['id' => 'integer', 'item_code' => 'string', 'unit' => 'string', 'ratio' => 'decimal', 'base_unit' => 'string', 'updated_at' => 'datetime']],
        'customer_addresses' => ['Customer addresses', 'id', ['id' => 'integer', 'customer_id' => 'integer', 'customer' => 'string', 'name' => 'string', 'address' => 'string', 'contact_person' => 'string', 'phone' => 'string', 'email' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'projects' => ['Projects', 'id', ['id' => 'integer', 'code' => 'string', 'name' => 'string', 'customer' => 'string', 'status' => 'string', 'updated_at' => 'datetime']],
        'sites' => ['Sites', 'code', ['code' => 'string', 'name' => 'string', 'address' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'departments' => ['Departments', 'id', ['id' => 'integer', 'code' => 'string', 'name' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'employees' => ['Employees', 'id', ['id' => 'integer', 'name' => 'string', 'position' => 'string', 'department' => 'string', 'education' => 'string', 'phone' => 'string', 'office_phone' => 'string', 'site_code' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'stock_analysis' => ['Stock analysis', 'item_code', ['item_code' => 'string', 'item_name' => 'string', 'unit' => 'string', 'on_hand' => 'decimal', 'available' => 'decimal', 'safety_stock' => 'decimal', 'lead_time_days' => 'integer', 'status' => 'string', 'priority' => 'string', 'recommendation' => 'string', 'recommended_qty' => 'decimal', 'computed_at' => 'datetime', 'updated_at' => 'datetime']],
        'stock_transfers' => ['Stock transfers', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'from_warehouse_code' => 'string', 'to_warehouse_code' => 'string', 'note' => 'string', 'updated_at' => 'datetime', 'items' => self::GOODS]],
        'stock_adjustments' => ['Stock adjustments', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'warehouse_code' => 'string', 'reason' => 'string', 'note' => 'string', 'posted_at' => 'datetime', 'updated_at' => 'datetime', 'items' => ['line' => 'integer', 'item_code' => 'string', 'description' => 'string', 'system_qty' => 'decimal', 'actual_qty' => 'decimal', 'difference' => 'decimal', 'unit' => 'string']]],
        'purchase_information' => ['Purchase information', 'id', ['id' => 'integer', 'item_code' => 'string', 'item_name' => 'string', 'vendor' => 'string', 'unit' => 'string', 'price' => 'decimal', 'min_qty' => 'decimal', 'lead_time_days' => 'integer', 'valid_from' => 'date', 'valid_until' => 'date', 'status' => 'string', 'is_preferred' => 'boolean', 'updated_at' => 'datetime']],
        'purchase_returns' => ['Purchase returns', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'vendor' => 'string', 'receipt_number' => 'string', 'po_number' => 'string', 'resolution' => 'string', 'reason' => 'string', 'updated_at' => 'datetime', 'items' => self::GOODS + ['price' => 'decimal']]],
        'sales_quotations' => ['Sales quotations', 'id', ['id' => 'string', 'number' => 'string', 'revision' => 'integer', 'date' => 'date', 'valid_until' => 'date', 'status' => 'string', 'customer' => 'string', 'customer_response' => 'string', 'delivery_address' => 'string', 'subtotal' => 'decimal', 'tax' => 'decimal', 'total' => 'decimal', 'updated_at' => 'datetime', 'items' => self::GOODS + ['price' => 'decimal', 'discount_percent' => 'decimal', 'total' => 'decimal']]],
        'sales_information' => ['Sales information', 'id', ['id' => 'integer', 'kind' => 'string', 'title' => 'string', 'customer' => 'string', 'item_code' => 'string', 'unit' => 'string', 'content' => 'string', 'price' => 'decimal', 'discount_percent' => 'decimal', 'valid_from' => 'date', 'valid_until' => 'date', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'boms' => ['Bills of materials', 'number', ['number' => 'string', 'revision' => 'integer', 'name' => 'string', 'status' => 'string', 'item_code' => 'string', 'item_name' => 'string', 'output_qty' => 'decimal', 'unit' => 'string', 'updated_at' => 'datetime', 'items' => self::GOODS]],
        'production_orders' => ['Manufacturing orders', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'item_code' => 'string', 'item_name' => 'string', 'planned_qty' => 'decimal', 'finished_qty' => 'decimal', 'unit' => 'string', 'bom_number' => 'string', 'planned_start' => 'date', 'planned_finish' => 'date', 'done_at' => 'datetime', 'updated_at' => 'datetime', 'items' => self::GOODS]],
        'disassemblies' => ['Disassembly orders', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'item_code' => 'string', 'item_name' => 'string', 'planned_qty' => 'decimal', 'done_qty' => 'decimal', 'unit' => 'string', 'done_at' => 'datetime', 'updated_at' => 'datetime', 'items' => self::GOODS]],
        'loans' => ['Goods lent out', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'item_code' => 'string', 'description' => 'string', 'qty' => 'decimal', 'unit' => 'string', 'borrower' => 'string', 'purpose' => 'string', 'due_date' => 'date', 'return_date' => 'date', 'qty_returned' => 'decimal', 'updated_at' => 'datetime']],
        'borrowings' => ['Goods borrowed', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'item_code' => 'string', 'description' => 'string', 'qty' => 'decimal', 'unit' => 'string', 'lender' => 'string', 'return_date' => 'date', 'qty_returned' => 'decimal', 'updated_at' => 'datetime']],
        'custody' => ['Goods in custody (STPP)', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'item_code' => 'string', 'description' => 'string', 'serial_number' => 'string', 'qty' => 'decimal', 'unit' => 'string', 'holder' => 'string', 'placement' => 'string', 'return_date' => 'date', 'updated_at' => 'datetime']],
        'assets' => ['Assets & vehicles', 'code', ['code' => 'string', 'name' => 'string', 'type' => 'string', 'brand_model' => 'string', 'site_code' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'maintenance_orders' => ['Vehicle maintenance', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'vehicle' => 'string', 'problem' => 'string', 'completed_at' => 'date', 'updated_at' => 'datetime', 'items' => ['line' => 'integer', 'problem' => 'string', 'workshop' => 'string', 'status' => 'string', 'finish_date' => 'date', 'result' => 'string']]],
        'tyre_changes' => ['Tyre changes', 'id', ['id' => 'integer', 'date' => 'date', 'status' => 'string', 'vehicle' => 'string', 'position' => 'string', 'new_tyre' => 'string', 'new_serial_number' => 'string', 'old_tyre' => 'string', 'old_serial_number' => 'string', 'returned_date' => 'date', 'reason' => 'string', 'updated_at' => 'datetime']],
        'used_returns' => ['Used goods returned', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'delivery_order_number' => 'string', 'note' => 'string', 'updated_at' => 'datetime', 'items' => self::GOODS + ['condition' => 'string', 'into_stock' => 'boolean']]],
        'workshop_orders' => ['Workshop jobs', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'kind' => 'string', 'product' => 'string', 'location' => 'string', 'completed_at' => 'date', 'updated_at' => 'datetime', 'items' => ['line' => 'integer', 'product' => 'string', 'serial_number' => 'string', 'process' => 'string', 'status' => 'string', 'finish_date' => 'date']]],
        'accounts' => ['Chart of accounts', 'code', ['code' => 'string', 'name' => 'string', 'type' => 'string', 'parent_code' => 'string', 'is_header' => 'boolean', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'journals' => ['Journals', 'number', ['number' => 'string', 'date' => 'date', 'source' => 'string', 'description' => 'string', 'total' => 'decimal', 'updated_at' => 'datetime', 'items' => ['line' => 'integer', 'account_code' => 'string', 'account_name' => 'string', 'debit' => 'decimal', 'credit' => 'decimal', 'item_code' => 'string', 'memo' => 'string']]],
        'stock_values' => ['Stock value', 'item_code', ['item_code' => 'string', 'item_name' => 'string', 'unit' => 'string', 'qty' => 'decimal', 'average_cost' => 'decimal', 'value' => 'decimal', 'updated_at' => 'datetime']],
    ];

    /** entity => [its table (a server where it is not made yet answers an empty list), the right that opens it] */
    private const SOURCES = [
        'item_categories' => ['categories', 'masters.read'], 'units' => ['units', 'masters.read'], 'item_units' => ['item_unit_conversions', 'masters.read'],
        'customer_addresses' => ['customer_locations', 'partners.read'], 'projects' => ['projects', 'projects.read'],
        'sites' => ['sites', 'organization.read'], 'departments' => ['departments', 'organization.read'], 'employees' => ['employees', 'organization.read'],
        'stock_analysis' => ['inventory_snapshots', 'stock_analysis.read'], 'stock_transfers' => ['stock_transfers', 'transfers.read'], 'stock_adjustments' => ['stock_adjustment_docs', 'adjustments.read'],
        'purchase_information' => ['vendor_prices', 'purchase_information.read'], 'purchase_returns' => ['purchase_returns', 'purchase_returns.read'],
        'sales_quotations' => ['sales_quotations', 'sales_quotations.read'], 'sales_information' => ['sales_informations', 'sales_information.read'],
        'boms' => ['mrp_boms', 'boms.read'], 'production_orders' => ['mrp_productions', 'production.read'], 'disassemblies' => ['disassembly_orders', 'production.read'],
        'loans' => ['lend_transactions', 'loans.read'], 'borrowings' => ['borrow_transactions', 'loans.read'], 'custody' => ['stpp_transactions', 'custody.read'],
        'assets' => ['assets', 'fleet.read'], 'maintenance_orders' => ['maintenance_orders', 'fleet.read'], 'tyre_changes' => ['tyre_changes', 'fleet.read'],
        'used_returns' => ['used_returns', 'used_returns.read'], 'workshop_orders' => ['manufacturing_orders', 'workshop.read'],
        'accounts' => ['acc_accounts', 'accounting.read'], 'journals' => ['acc_journals', 'accounting.read'], 'stock_values' => ['item_costs', 'accounting.read'],
    ];

    /** @param  Builder  $q  newest first by $order; each row becomes one record without lines */
    private function flat(Builder $q, string $order, ?string $since, string $updated, callable $map): array
    {
        $q->when($since, fn ($q) => $q->where($updated, '>=', $since));

        return [$q, $order, fn (Collection $c) => $c->map(fn ($r) => $map($r) + ['updated_at' => self::time($r->updated_at)])];
    }

    /** Documents with lines: $lines is the query of all lines, $owner its column that names the document. */
    private function withLines(Builder $q, string $order, Builder $lines, string $owner, callable $head, callable $line): array
    {
        return [$q, $order, function (Collection $c) use ($lines, $owner, $head, $line) {
            $all = $lines->whereIn($owner, $c->pluck('id'))->get()->groupBy('owner_id');

            return $c->map(fn ($r) => $head($r) + ['updated_at' => self::time($r->updated_at), 'items' => $this->lines($all->get($r->id), $line)]);
        }];
    }

    /** the lines of a document with the code, name and unit of their item */
    private function goods(string $table, string $owner): Builder
    {
        return DB::table("{$table} as l")->leftJoin('items', 'items.id', '=', 'l.item_id')->leftJoin('units as iu', 'iu.id', '=', 'items.unit_id')->orderBy('l.id')
            ->select('l.*', "l.{$owner} as owner_id", 'items.code as item_code', 'items.description as item_name', 'iu.code as item_unit');
    }

    private function qItemCategories(array $f, ?string $since): array
    {
        $q = DB::table('categories');
        $this->words($q, $f['search'] ?? null, ['name', 'path']);

        return $this->flat($q, 'id', $since, 'updated_at', fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'path' => $r->path, 'level' => (int) $r->level,
            'parent_id' => $r->parent_id === null ? null : (int) $r->parent_id, 'is_active' => (bool) $r->is_active]);
    }

    private function qUnits(array $f, ?string $since): array
    {
        $q = DB::table('units as u')->leftJoin('uom_categories as c', 'c.id', '=', 'u.uom_category_id')->select('u.*', 'c.name as category');
        $this->words($q, $f['search'] ?? null, ['u.code', 'u.name']);

        return $this->flat($q, 'u.id', $since, 'u.updated_at', fn ($r) => ['code' => $r->code, 'name' => $r->name, 'category' => $r->category, 'is_active' => (bool) $r->is_active]);
    }

    private function qItemUnits(array $f, ?string $since): array
    {
        $q = DB::table('item_unit_conversions as c')->join('items', 'items.id', '=', 'c.item_id')->join('units as u', 'u.id', '=', 'c.unit_id')->leftJoin('units as b', 'b.id', '=', 'c.base_unit_id')
            ->when($f['item_code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))->select('c.*', 'items.code as item_code', 'u.code as unit', 'b.code as base_unit');

        return $this->flat($q, 'c.id', $since, 'c.updated_at', fn ($r) => ['id' => (int) $r->id, 'item_code' => $r->item_code, 'unit' => $r->unit, 'ratio' => self::num($r->ratio), 'base_unit' => $r->base_unit]);
    }

    private function qCustomerAddresses(array $f, ?string $since): array
    {
        $q = DB::table('customer_locations as l')->join('customers as c', 'c.id', '=', 'l.customer_id')->select('l.*', 'c.name as customer');
        $this->words($q, $f['search'] ?? null, ['c.name', 'l.name', 'l.address']);

        return $this->flat($q, 'l.id', $since, 'l.updated_at', fn ($r) => ['id' => (int) $r->id, 'customer_id' => (int) $r->customer_id, 'customer' => $r->customer, 'name' => $r->name,
            'address' => $r->address, 'contact_person' => $r->contact_person, 'phone' => $r->phone, 'email' => $r->email ?? null, 'is_active' => (bool) ($r->is_active ?? true)]);
    }

    private function qProjects(array $f, ?string $since): array
    {
        $q = DB::table('projects as p')->leftJoin('customers as c', 'c.id', '=', 'p.customer_id')->when($f['status'] ?? null, fn ($q, $v) => $q->where('p.status', strtoupper($v)))->select('p.*', 'c.name as customer');
        $this->words($q, $f['search'] ?? null, ['p.code', 'p.name']);

        return $this->flat($q, 'p.id', $since, 'p.updated_at', fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'customer' => $r->customer, 'status' => $r->status]);
    }

    private function qSites(array $f, ?string $since): array
    {
        return $this->flat(DB::table('sites'), 'id', $since, 'updated_at', fn ($r) => ['code' => $r->code, 'name' => $r->name, 'address' => $r->address, 'is_active' => (bool) $r->is_active]);
    }

    private function qDepartments(array $f, ?string $since): array
    {
        return $this->flat(DB::table('departments'), 'id', $since, 'updated_at', fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name, 'is_active' => (bool) $r->is_active]);
    }

    private function qEmployees(array $f, ?string $since): array
    {
        $q = DB::table('employees as e')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')->leftJoin('sites as s', 's.id', '=', 'e.site_id')->select('e.*', 'd.name as department', 's.code as site_code');
        $this->words($q, $f['search'] ?? null, ['e.name']);

        return $this->flat($q, 'e.id', $since, 'e.updated_at', fn ($r) => ['id' => (int) $r->id, 'name' => $r->name, 'position' => $r->position, 'department' => $r->department,
            'education' => $r->education ?? null, 'phone' => $r->phone_wa, 'office_phone' => $r->phone_office, 'site_code' => $r->site_code, 'is_active' => (bool) $r->is_active]);
    }

    private function qStockAnalysis(array $f, ?string $since): array
    {
        $q = DB::table('inventory_snapshots as n')->join('items', 'items.id', '=', 'n.item_id')->leftJoin('units as u', 'u.id', '=', 'items.unit_id')->whereNull('n.warehouse_id')->whereNull('items.deleted_at')
            ->when($f['item_code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))->when($f['status'] ?? null, fn ($q, $v) => $q->where('n.status', strtoupper($v)))
            ->select('n.*', 'items.code as item_code', 'items.description as item_name', 'u.code as unit');

        return $this->flat($q, 'n.id', $since, 'n.updated_at', fn ($r) => ['item_code' => $r->item_code, 'item_name' => $r->item_name, 'unit' => $r->unit, 'on_hand' => self::num($r->actual), 'available' => self::num($r->available),
            'safety_stock' => self::num($r->safety_stock), 'lead_time_days' => $r->lead_time_days === null ? null : (int) $r->lead_time_days, 'status' => $r->status, 'priority' => $r->priority_level,
            'recommendation' => $r->recommendation, 'recommended_qty' => self::num($r->recommended_qty), 'computed_at' => self::time($r->computed_at)]);
    }

    private function qStockTransfers(array $f, ?string $since): array
    {
        $q = DB::table('stock_transfers as t')->leftJoin('warehouses as a', 'a.id', '=', 't.from_warehouse_id')->leftJoin('warehouses as b', 'b.id', '=', 't.to_warehouse_id')->select('t.*', 'a.code as from_code', 'b.code as to_code');
        $this->document($q, $f, 't.number', 't.transfer_date', $since, 't.updated_at', 't.status');

        return $this->withLines($q, 't.id', $this->goods('stock_transfer_lines', 'stock_transfer_id'), 'l.stock_transfer_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->transfer_date), 'status' => $r->status, 'from_warehouse_code' => $r->from_code, 'to_warehouse_code' => $r->to_code, 'note' => $r->notes],
            fn ($l) => ['item_code' => $l->item_code, 'description' => $l->item_name, 'qty' => (float) $l->qty, 'unit' => $l->item_unit]);
    }

    private function qStockAdjustments(array $f, ?string $since): array
    {
        $q = DB::table('stock_adjustment_docs as d')->leftJoin('warehouses as w', 'w.id', '=', 'd.warehouse_id')->select('d.*', 'w.code as warehouse_code');
        $this->document($q, $f, 'd.number', 'd.adjustment_date', $since, 'd.updated_at', 'd.status');

        return $this->withLines($q, 'd.id', $this->goods('stock_adjustment_lines', 'stock_adjustment_doc_id'), 'l.stock_adjustment_doc_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->adjustment_date), 'status' => $r->status, 'warehouse_code' => $r->warehouse_code, 'reason' => $r->reason, 'note' => $r->notes, 'posted_at' => self::time($r->posted_at)],
            fn ($l) => ['item_code' => $l->item_code, 'description' => $l->item_name, 'system_qty' => self::num($l->system_qty), 'actual_qty' => self::num($l->actual_qty), 'difference' => self::num($l->difference), 'unit' => $l->item_unit]);
    }

    private function qPurchaseInformation(array $f, ?string $since): array
    {
        $q = DB::table('vendor_prices as p')->join('items', 'items.id', '=', 'p.item_id')->join('vendors as v', 'v.id', '=', 'p.vendor_id')->leftJoin('units as u', 'u.id', '=', 'p.unit_id')
            ->when($f['item_code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))->when($f['status'] ?? null, fn ($q, $v) => $q->where('p.status', strtoupper($v)))
            ->select('p.*', 'items.code as item_code', 'items.description as item_name', 'v.name as vendor', 'u.code as unit');

        return $this->flat($q, 'p.id', $since, 'p.updated_at', fn ($r) => ['id' => (int) $r->id, 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'vendor' => $r->vendor, 'unit' => $r->unit, 'price' => self::num($r->price),
            'min_qty' => self::num($r->min_qty), 'lead_time_days' => $r->lead_time_days === null ? null : (int) $r->lead_time_days, 'valid_from' => self::date($r->valid_from), 'valid_until' => self::date($r->valid_until),
            'status' => $r->status, 'is_preferred' => (bool) ($r->is_preferred ?? false)]);
    }

    private function qPurchaseReturns(array $f, ?string $since): array
    {
        $q = DB::table('purchase_returns');
        $this->document($q, $f, 'number', 'tgl_retur', $since);

        return $this->withLines($q, 'id', DB::table('purchase_return_lines as l')->orderBy('l.id')->select('l.*', 'l.purchase_return_id as owner_id'), 'l.purchase_return_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->tgl_retur), 'status' => $r->status, 'vendor' => $r->vendor, 'receipt_number' => $r->no_ri, 'po_number' => $r->no_po, 'resolution' => $r->resolution, 'reason' => $r->reason],
            fn ($l) => ['item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => (float) $l->qty, 'unit' => $l->satuan, 'price' => self::num($l->harga_satuan)]);
    }

    private function qSalesQuotations(array $f, ?string $since): array
    {
        $q = DB::table('sales_quotations');
        $this->document($q, $f, 'number', 'quotation_date', $since);

        // a revision is a record of its own; the internal link of a quotation is never given
        return $this->withLines($q, 'id', SalesRows::counted(DB::table('sales_quotation_lines'))->orderBy('sort')->orderBy('id')->select('*', 'sales_quotation_id as owner_id'), 'sales_quotation_id',
            fn ($r) => ['id' => "{$r->number}@{$r->revision}", 'number' => $r->number, 'revision' => (int) $r->revision, 'date' => self::date($r->quotation_date), 'valid_until' => self::date($r->valid_until), 'status' => $r->status, 'customer' => $r->customer_name,
                'customer_response' => $r->customer_response, 'delivery_address' => $r->delivery_address, 'subtotal' => (float) $r->subtotal, 'tax' => (float) $r->ppn_amount, 'total' => (float) $r->total],
            fn ($l) => ['item_code' => $l->item_code, 'description' => $l->description, 'qty' => (float) $l->qty, 'unit' => $l->unit, 'price' => (float) $l->price, 'discount_percent' => (float) $l->discount_pct, 'total' => (float) $l->line_total]);
    }

    private function qSalesInformation(array $f, ?string $since): array
    {
        $q = DB::table('sales_informations as i')->leftJoin('customers as c', 'c.id', '=', 'i.customer_id')->leftJoin('items', 'items.id', '=', 'i.item_id')
            ->when($f['item_code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))->when($f['kind'] ?? null, fn ($q, $v) => $q->where('i.kind', strtoupper($v)))
            ->select('i.*', 'c.name as customer', 'items.code as item_code');

        return $this->flat($q, 'i.id', $since, 'i.updated_at', fn ($r) => ['id' => (int) $r->id, 'kind' => $r->kind, 'title' => $r->title, 'customer' => $r->customer, 'item_code' => $r->item_code, 'unit' => $r->unit, 'content' => $r->content,
            'price' => self::num($r->price), 'discount_percent' => self::num($r->discount_pct ?? null), 'valid_from' => self::date($r->valid_from), 'valid_until' => self::date($r->valid_until), 'is_active' => (bool) $r->is_active]);
    }

    private function qBoms(array $f, ?string $since): array
    {
        $q = DB::table('mrp_boms as b')->leftJoin('items', 'items.id', '=', 'b.item_id')->select('b.*', 'items.code as item_code', 'items.description as item_name');
        $this->document($q, ['date_from' => null, 'date_to' => null] + $f, 'b.code', 'b.created_at', $since, 'b.updated_at', 'b.status', time: true);

        return $this->withLines($q, 'b.id', $this->goods('mrp_bom_lines', 'mrp_bom_id'), 'l.mrp_bom_id',
            fn ($r) => ['number' => $r->code, 'revision' => (int) $r->revision, 'name' => $r->name, 'status' => $r->status, 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'output_qty' => (float) ($r->output_qty ?? 1), 'unit' => $r->base_unit],
            fn ($l) => ['item_code' => $l->item_code, 'description' => $l->item_name, 'qty' => (float) $l->qty, 'unit' => $l->base_unit]);
    }

    private function qProductionOrders(array $f, ?string $since): array
    {
        $made = DB::table('mrp_production_entries')->where('kind', 'OUTPUT')->whereNull('voided_at')->groupBy('mrp_production_id')->selectRaw('mrp_production_id, SUM(base_qty) as made');
        $q = DB::table('mrp_productions as p')->leftJoinSub($made, 'm', 'm.mrp_production_id', '=', 'p.id')->select('p.*', 'm.made');
        $dated = \App\Support\SchemaCache::hasColumn('mrp_productions', 'order_date');
        $this->document($q, $f, 'p.number', $dated ? 'p.order_date' : 'p.created_at', $since, 'p.updated_at', 'p.status', time: ! $dated);

        return $this->withLines($q, 'p.id', DB::table('mrp_production_components as l')->orderBy('l.id')->select('l.*', 'l.mrp_production_id as owner_id'), 'l.mrp_production_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->order_date ?? null) ?? self::localDate($r->created_at), 'status' => $r->status, 'item_code' => $r->product_code, 'item_name' => $r->product_name, 'planned_qty' => (float) $r->planned_qty, 'finished_qty' => (float) $r->made,
                'unit' => $r->base_unit, 'bom_number' => $r->bom_code, 'planned_start' => self::date($r->planned_start), 'planned_finish' => self::date($r->planned_finish), 'done_at' => self::time($r->done_at)],
            fn ($l) => ['item_code' => $l->product_code, 'description' => $l->description, 'qty' => (float) $l->required_qty, 'unit' => $l->base_unit]);
    }

    private function qDisassemblies(array $f, ?string $since): array
    {
        $q = DB::table('disassembly_orders');
        $dated = \App\Support\SchemaCache::hasColumn('disassembly_orders', 'order_date');
        $this->document($q, $f, 'number', $dated ? 'order_date' : 'created_at', $since, time: ! $dated);

        return $this->withLines($q, 'id', DB::table('disassembly_components as l')->orderBy('l.id')->select('l.*', 'l.disassembly_order_id as owner_id'), 'l.disassembly_order_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->order_date ?? null) ?? self::localDate($r->created_at), 'status' => $r->status, 'item_code' => $r->product_code, 'item_name' => $r->product_name, 'planned_qty' => (float) $r->planned_qty, 'done_qty' => (float) $r->done_qty,
                'unit' => $r->base_unit, 'done_at' => self::time($r->done_at)],
            fn ($l) => ['item_code' => $l->product_code, 'description' => $l->description, 'qty' => (float) $l->planned_qty, 'unit' => $l->base_unit]);
    }

    /** a tracking record of one item: its own words when it names no item of the master */
    private function tracked(string $table, string $date, array $f, ?string $since): Builder
    {
        $q = DB::table("{$table} as t")->leftJoin('items', 'items.id', '=', 't.item_id')->leftJoin('units as u', 'u.id', '=', 't.unit_id')
            ->select('t.*', 'items.code as item_code', 'items.description as item_name', 'u.code as unit_code');
        $this->document($q, $f, 't.number', "t.{$date}", $since, 't.updated_at', 't.status');

        return $q;
    }

    private static function goodsOf(object $r, string $date): array
    {
        return ['number' => $r->number, 'date' => self::date($r->{$date}), 'status' => $r->status, 'item_code' => $r->item_code, 'description' => $r->description_raw ?: $r->item_name, 'qty' => self::num($r->qty), 'unit' => $r->unit_code ?? $r->unit_raw];
    }

    private function qLoans(array $f, ?string $since): array
    {
        return $this->flat($this->tracked('lend_transactions', 'out_date', $f, $since), 't.id', null, 't.updated_at', fn ($r) => self::goodsOf($r, 'out_date') + ['borrower' => $r->borrower_name, 'purpose' => $r->purpose,
            'due_date' => self::date($r->due_date), 'return_date' => self::date($r->return_date), 'qty_returned' => self::num($r->qty_returned)]);
    }

    private function qBorrowings(array $f, ?string $since): array
    {
        return $this->flat($this->tracked('borrow_transactions', 'borrowed_at', $f, $since), 't.id', null, 't.updated_at', fn ($r) => self::goodsOf($r, 'borrowed_at') + ['lender' => $r->lender_name,
            'return_date' => self::date($r->returned_at), 'qty_returned' => self::num($r->qty_returned)]);
    }

    private function qCustody(array $f, ?string $since): array
    {
        $q = $this->tracked('stpp_transactions', 'out_date', $f, $since)->leftJoin('employees as e', 'e.id', '=', 't.holder_id')->leftJoin('departments as d', 'd.id', '=', 't.placement_department_id')->addSelect('e.name as holder', 'd.name as placement');

        return $this->flat($q, 't.id', null, 't.updated_at', fn ($r) => self::goodsOf($r, 'out_date') + ['serial_number' => $r->serial_no_raw, 'holder' => $r->holder ?? $r->holder_name_raw,
            'placement' => $r->placement ?? $r->placement_raw, 'return_date' => self::date($r->return_date)]);
    }

    private function qAssets(array $f, ?string $since): array
    {
        $q = DB::table('assets as a')->leftJoin('sites as s', 's.id', '=', 'a.site_id')->select('a.*', 's.code as site_code');
        $this->words($q, $f['search'] ?? null, ['a.code', 'a.name']);

        return $this->flat($q, 'a.id', $since, 'a.updated_at', fn ($r) => ['code' => $r->code, 'name' => $r->name, 'type' => $r->asset_type, 'brand_model' => $r->brand_model, 'site_code' => $r->site_code, 'is_active' => (bool) $r->is_active]);
    }

    private function qMaintenanceOrders(array $f, ?string $since): array
    {
        $q = DB::table('maintenance_orders as m')->leftJoin('assets as a', 'a.id', '=', 'm.asset_id')->select('m.*', 'a.code as asset_code');
        $this->document($q, $f, 'm.number', 'm.report_date', $since, 'm.updated_at', 'm.status');

        return $this->withLines($q, 'm.id', DB::table('maintenance_order_subs as l')->leftJoin('workshops as w', 'w.id', '=', 'l.workshop_id')->orderBy('l.sub_no')->orderBy('l.id')->select('l.*', 'l.maintenance_order_id as owner_id', 'w.name as workshop'), 'l.maintenance_order_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->report_date), 'status' => $r->status, 'vehicle' => $r->asset_code ?? $r->nopol_raw, 'problem' => $r->problem_summary, 'completed_at' => self::date($r->completed_at)],
            fn ($l) => ['problem' => $l->problem_detail, 'workshop' => $l->workshop ?? $l->workshop_raw, 'status' => $l->status, 'finish_date' => self::date($l->finish_date), 'result' => $l->result_note]);
    }

    private function qTyreChanges(array $f, ?string $since): array
    {
        $q = DB::table('tyre_changes as t')->leftJoin('assets as a', 'a.id', '=', 't.asset_id')->select('t.*', 'a.code as asset_code')
            ->when($f['status'] ?? null, fn ($q, $v) => $q->where('t.status', strtoupper($v)))
            ->when($f['date_from'] ?? null, fn ($q, $v) => $q->where('t.change_date', '>=', $v))->when($f['date_to'] ?? null, fn ($q, $v) => $q->where('t.change_date', '<=', $v));

        return $this->flat($q, 't.id', $since, 't.updated_at', fn ($r) => ['id' => (int) $r->id, 'date' => self::date($r->change_date), 'status' => $r->status, 'vehicle' => $r->asset_code ?? $r->nopol_raw, 'position' => $r->position,
            'new_tyre' => $r->new_tyre_desc, 'new_serial_number' => $r->new_serial_raw, 'old_tyre' => $r->old_tyre_desc, 'old_serial_number' => $r->old_serial_raw, 'returned_date' => self::date($r->in_date), 'reason' => $r->reason]);
    }

    private function qUsedReturns(array $f, ?string $since): array
    {
        $q = DB::table('used_returns');
        $this->document($q, $f, 'number', 'return_date', $since);

        return $this->withLines($q, 'id', $this->goods('used_return_items', 'used_return_id')->leftJoin('units as lu', 'lu.id', '=', 'l.unit_id')->addSelect('lu.code as line_unit'), 'l.used_return_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->return_date), 'status' => $r->status, 'delivery_order_number' => $r->npbg_ref_raw, 'note' => $r->note],
            fn ($l) => ['item_code' => $l->item_code, 'description' => $l->description_raw ?: $l->item_name, 'qty' => self::num($l->qty), 'unit' => $l->line_unit ?? $l->item_unit, 'condition' => $l->condition, 'into_stock' => (bool) $l->into_stock]);
    }

    private function qWorkshopOrders(array $f, ?string $since): array
    {
        $q = DB::table('manufacturing_orders');
        $this->document($q, $f, 'number', 'date', $since);

        return $this->withLines($q, 'id', DB::table('manufacturing_order_subs as l')->orderBy('l.sub_no')->orderBy('l.id')->select('l.*', 'l.manufacturing_order_id as owner_id'), 'l.manufacturing_order_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->date), 'status' => $r->status, 'kind' => $r->kind, 'product' => $r->product_name, 'location' => $r->location, 'completed_at' => self::date($r->completed_at)],
            fn ($l) => ['product' => $l->product_name, 'serial_number' => $l->serial_no_raw, 'process' => $l->process, 'status' => $l->status, 'finish_date' => self::date($l->finish_date)]);
    }

    private function qAccounts(array $f, ?string $since): array
    {
        $q = DB::table('acc_accounts as a')->leftJoin('acc_accounts as p', 'p.id', '=', 'a.parent_id')->select('a.*', 'p.code as parent_code');
        $this->words($q, $f['search'] ?? null, ['a.code', 'a.name']);

        return $this->flat($q, 'a.id', $since, 'a.updated_at', fn ($r) => ['code' => $r->code, 'name' => $r->name, 'type' => $r->type, 'parent_code' => $r->parent_code, 'is_header' => (bool) $r->is_header, 'is_active' => (bool) $r->is_active]);
    }

    private function qJournals(array $f, ?string $since): array
    {
        $q = DB::table('acc_journals');
        $this->document($q, ['status' => null] + $f, 'number', 'date', $since);

        return $this->withLines($q, 'id', DB::table('acc_journal_lines as l')->join('acc_accounts as a', 'a.id', '=', 'l.account_id')->leftJoin('items', 'items.id', '=', 'l.item_id')->orderBy('l.id')
            ->select('l.*', 'l.journal_id as owner_id', 'a.code as account_code', 'a.name as account_name', 'items.code as item_code'), 'l.journal_id',
            fn ($r) => ['number' => $r->number, 'date' => self::date($r->date), 'source' => $r->source, 'description' => $r->description, 'total' => (float) $r->total],
            fn ($l) => ['account_code' => $l->account_code, 'account_name' => $l->account_name, 'debit' => (float) $l->debit, 'credit' => (float) $l->credit, 'item_code' => $l->item_code, 'memo' => $l->memo]);
    }

    private function qStockValues(array $f, ?string $since): array
    {
        $q = DB::table('item_costs as c')->join('items', 'items.id', '=', 'c.item_id')->leftJoin('units as u', 'u.id', '=', 'items.unit_id')->when($f['item_code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))
            ->select('c.*', 'items.code as item_code', 'items.description as item_name', 'u.code as unit');

        return $this->flat($q, 'c.item_id', $since, 'c.updated_at', fn ($r) => ['item_code' => $r->item_code, 'item_name' => $r->item_name, 'unit' => $r->unit, 'qty' => (float) $r->qty, 'average_cost' => self::num($r->avg_cost), 'value' => (float) $r->value]);
    }

    private static function localDate(?string $v): ?string
    {
        return $v ? Carbon::parse($v)->timezone(self::ZONE)->toDateString() : null;
    }
}
