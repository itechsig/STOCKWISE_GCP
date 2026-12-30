<?php

namespace App\Services\Integration;

use App\Services\PpbApprovalService;
use App\Support\SalesRows;
use App\Support\SchemaCache;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator as Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The records STOCKWISE gives to other systems, in the one shape the published API, the outbound
 * synchronization and the documentation share. Access decides which fields go along.
 */
class DataReader
{
    use ModuleData;
    use PickupData;

    private const ZONE = 'Asia/Jakarta';

    private const LINE = ['line' => 'integer', 'item_code' => 'string', 'description' => 'string', 'qty' => 'decimal', 'unit' => 'string'];

    /** entity => [label, the field that names a record, fields (name => type; an array is a list of lines), date column] */
    public const ENTITIES = [
        'items' => ['Items', 'code', ['code' => 'string', 'name' => 'string', 'kind' => 'string', 'type' => 'string', 'unit' => 'string', 'category' => 'string', 'category_path' => 'string', 'serial_numbers' => 'boolean', 'is_active' => 'boolean', 'created_at' => 'datetime', 'updated_at' => 'datetime']],
        'stock' => ['Stock', 'id', ['id' => 'string', 'item_code' => 'string', 'item_name' => 'string', 'unit' => 'string', 'warehouse_code' => 'string', 'warehouse_name' => 'string', 'on_hand' => 'decimal', 'reserved' => 'decimal', 'available' => 'decimal', 'updated_at' => 'datetime']],
        'movements' => ['Stock movements', 'id', ['id' => 'integer', 'date' => 'datetime', 'type' => 'string', 'direction' => 'integer', 'item_code' => 'string', 'item_name' => 'string', 'warehouse_code' => 'string', 'qty' => 'decimal', 'balance' => 'decimal', 'note' => 'string']],
        'warehouses' => ['Warehouses', 'code', ['code' => 'string', 'name' => 'string', 'address' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'locations' => ['Warehouse locations', 'id', ['id' => 'string', 'code' => 'string', 'description' => 'string', 'warehouse_code' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'customers' => ['Customers', 'id', ['id' => 'integer', 'code' => 'string', 'name' => 'string', 'tax_no' => 'string', 'address' => 'string', 'phone' => 'string', 'email' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'vendors' => ['Vendors', 'id', ['id' => 'integer', 'code' => 'string', 'name' => 'string', 'address' => 'string', 'phone' => 'string', 'email' => 'string', 'is_active' => 'boolean', 'updated_at' => 'datetime']],
        'requests' => ['Item requests', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'requester' => 'string', 'division' => 'string', 'needed_date' => 'date', 'note' => 'string', 'updated_at' => 'datetime', 'items' => self::LINE + ['qty_approved' => 'decimal', 'qty_given' => 'decimal']]],
        'delivery_orders' => ['Delivery orders', 'number', ['number' => 'string', 'date' => 'date', 'type' => 'string', 'customer' => 'string', 'division' => 'string', 'requester' => 'string', 'ship_to' => 'string', 'ship_date' => 'date', 'status' => 'string', 'updated_at' => 'datetime', 'items' => self::LINE]],
        'receipts' => ['Receipts', 'number', ['number' => 'string', 'date' => 'date', 'vendor' => 'string', 'po_number' => 'string', 'delivery_note' => 'string', 'updated_at' => 'datetime', 'items' => self::LINE + ['price' => 'decimal']]],
        'purchase_requests' => ['Purchase requests', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'division' => 'string', 'requester' => 'string', 'needed_date' => 'date', 'note' => 'string', 'updated_at' => 'datetime', 'items' => self::LINE]],
        'purchase_orders' => ['Purchase orders', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'vendor' => 'string', 'created_by' => 'string', 'created_by_id' => 'integer', 'division' => 'string', 'expected_date' => 'date', 'total' => 'decimal', 'updated_at' => 'datetime', 'items' => self::LINE + ['qty_received' => 'decimal', 'price' => 'decimal', 'total' => 'decimal']]],
        'sales_orders' => ['Sales orders', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'progress' => 'string', 'customer' => 'string', 'customer_po' => 'string', 'delivery_date' => 'date', 'delivery_address' => 'string', 'delivery_method' => 'string', 'delivery_note' => 'string', 'created_by' => 'string', 'created_by_id' => 'integer', 'division' => 'string', 'created_at' => 'datetime', 'responsible' => 'string', 'responsible_id' => 'integer', 'confirmed_by' => 'string', 'confirmed_at' => 'datetime', 'done_by' => 'string', 'done_at' => 'datetime', 'subtotal' => 'decimal', 'tax' => 'decimal', 'total' => 'decimal', 'updated_at' => 'datetime', 'items' => self::LINE + ['warehouse_code' => 'string', 'warehouse_name' => 'string', 'warehouse_address' => 'string', 'price' => 'decimal', 'discount_percent' => 'decimal', 'total' => 'decimal'], 'pickups' => self::PICKUP]],
        'stock_opnames' => ['Stock opnames', 'number', ['number' => 'string', 'date' => 'date', 'status' => 'string', 'warehouse_code' => 'string', 'method' => 'string', 'posted_at' => 'datetime', 'updated_at' => 'datetime', 'items' => ['line' => 'integer', 'item_code' => 'string', 'description' => 'string', 'system_qty' => 'decimal', 'counted_qty' => 'decimal', 'difference' => 'decimal']]],
    ] + self::MODULES;

    /** fields that hold money, given only with the right to the prices of that entity */
    public const MONEY = ['receipts' => [[], ['price']], 'purchase_orders' => [['total'], ['price', 'total']], 'sales_orders' => [['subtotal', 'tax', 'total'], ['price', 'discount_percent', 'total']],
        'sales_quotations' => [['subtotal', 'tax', 'total'], ['price', 'discount_percent', 'total']], 'purchase_returns' => [[], ['price']], 'purchase_information' => [['price'], []], 'sales_information' => [['price', 'discount_percent', 'content'], []]];

    /** the right that lets an integration read an entity */
    public static function scope(string $entity): string
    {
        return Access::reading($entity);
    }

    /** the older right it belongs to, which may open several entities */
    public static function right(string $entity): string
    {
        return match ($entity) {
            'items' => 'items.read', 'stock', 'movements' => 'stock.read', 'warehouses', 'locations' => 'warehouses.read',
            'customers', 'vendors' => 'partners.read', 'requests' => 'requests.read', 'delivery_orders' => 'delivery_orders.read',
            'receipts' => 'receipts.read', 'purchase_requests' => 'purchase_requests.read', 'purchase_orders' => 'purchase_orders.read',
            'sales_orders' => 'sales_orders.read', 'stock_opnames' => 'opname.read',
            default => self::SOURCES[$entity][1],
        };
    }

    /**
     * @param  array<string, mixed>  $f  the validated filters
     * @param  bool  $steady  for the synchronization
     */
    public function page(string $entity, array $f, Access $access, bool $steady = false): LengthAwarePaginator
    {
        $per = max(1, min(100, (int) ($f['per_page'] ?? 25)));
        $page = max(1, (int) ($f['page'] ?? 1));
        if (isset(self::SOURCES[$entity]) && ! SchemaCache::hasTable(self::SOURCES[$entity][0])) {
            return new Page([], 0, $per, $page);
        }
        $since = isset($f['updated_since']) ? Carbon::parse($f['updated_since'])->timezone(config('app.timezone'))->toDateTimeString() : null;
        [$query, $order, $rows] = $this->{'q'.str_replace('_', '', ucwords($entity, '_'))}($f, $since);
        if ($entity === 'sales_orders' && $access->limited($entity)) {
            $this->onlyPrepared($query);
        }
        // $steady: an order no edit changes, so a run over many pages leaves nothing out
        $steady ? $query->orderBy($order === 'last_id' ? $query->groups[0] : $order) : $query->orderBy($order, $entity === 'items' ? 'asc' : 'desc');
        $p = $query->paginate($per, ['*'], 'page', $page);
        $p->setCollection($rows($p->getCollection())->map(fn ($r) => $access->trim($entity, $r))->values());

        return $p;
    }

    public function find(string $entity, string $key, Access $access): ?array
    {
        $field = $entity === 'items' ? 'code' : 'number';

        return $this->page($entity, [$field => $key, 'per_page' => 1], $access)->first();
    }

    // --- one query per entity: [query, order column, rows → records] ---

    private function qItems(array $f, ?string $since): array
    {
        $q = DB::table('items')->leftJoin('units', 'units.id', '=', 'items.unit_id')->leftJoin('categories', 'categories.id', '=', 'items.category_id')
            ->whereNull('items.deleted_at')
            ->select('items.*', 'units.code as unit', 'categories.name as category', 'categories.path as category_path');
        $this->words($q, $f['search'] ?? null, ['items.code', 'items.description']);
        $q->when($f['code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))
            ->when($f['kind'] ?? null, fn ($q, $v) => $q->where('items.product_kind', strtoupper($v)))
            ->when(isset($f['is_active']), fn ($q) => $q->where('items.is_active', filter_var($f['is_active'], FILTER_VALIDATE_BOOL)))
            ->when($since, fn ($q) => $q->where('items.updated_at', '>=', $since));

        return [$q, 'items.code', fn (Collection $c) => $c->map(fn ($r) => [
            'code' => $r->code, 'name' => $r->description, 'kind' => $r->product_kind, 'type' => $r->item_type, 'unit' => $r->unit, 'category' => $r->category,
            'category_path' => $r->category_path, 'serial_numbers' => (bool) $r->manage_sn, 'is_active' => (bool) $r->is_active,
            'created_at' => self::time($r->created_at), 'updated_at' => self::time($r->updated_at),
        ])];
    }

    private function qStock(array $f, ?string $since): array
    {
        $q = DB::table('inventory')->join('items', 'items.id', '=', 'inventory.item_id')->join('warehouses', 'warehouses.id', '=', 'inventory.warehouse_id')
            ->leftJoin('units', 'units.id', '=', 'items.unit_id')->whereNull('items.deleted_at')
            ->select('inventory.*', 'items.code as item_code', 'items.description as item_name', 'units.code as unit', 'warehouses.code as warehouse_code', 'warehouses.name as warehouse_name');
        $this->words($q, $f['search'] ?? null, ['items.code', 'items.description']);
        $this->itemAndWarehouse($q, $f);
        $q->when($since, fn ($q) => $q->where('inventory.updated_at', '>=', $since));

        return [$q, 'inventory.id', fn (Collection $c) => $c->map(fn ($r) => [
            'id' => "{$r->item_code}@{$r->warehouse_code}", 'item_code' => $r->item_code, 'item_name' => $r->item_name, 'unit' => $r->unit,
            'warehouse_code' => $r->warehouse_code, 'warehouse_name' => $r->warehouse_name, 'on_hand' => (float) $r->actual_qty,
            'reserved' => (float) $r->reserved_qty, 'available' => round((float) $r->actual_qty - (float) $r->reserved_qty, 2), 'updated_at' => self::time($r->updated_at),
        ])];
    }

    private function qMovements(array $f, ?string $since): array
    {
        $q = DB::table('stock_movements as m')->join('items', 'items.id', '=', 'm.item_id')->join('warehouses', 'warehouses.id', '=', 'm.warehouse_id')
            ->select('m.*', 'items.code as item_code', 'items.description as item_name', 'warehouses.code as warehouse_code');
        $this->itemAndWarehouse($q, $f);
        $q->when($since, fn ($q) => $q->where('m.created_at', '>=', $since))
            ->when($f['date_from'] ?? null, fn ($q, $v) => $q->where('m.created_at', '>=', self::day($v)))
            ->when($f['date_to'] ?? null, fn ($q, $v) => $q->where('m.created_at', '<', self::day($v, 1)));

        return [$q, 'm.id', fn (Collection $c) => $c->map(fn ($r) => [
            'id' => (int) $r->id, 'date' => self::time($r->created_at), 'type' => $r->movement_type, 'direction' => (int) $r->direction, 'item_code' => $r->item_code,
            'item_name' => $r->item_name, 'warehouse_code' => $r->warehouse_code, 'qty' => (float) $r->qty, 'balance' => (float) $r->actual_after, 'note' => $r->note,
        ])];
    }

    private function qWarehouses(array $f, ?string $since): array
    {
        $q = DB::table('warehouses')->when($since, fn ($q) => $q->where('updated_at', '>=', $since));

        return [$q, 'id', fn (Collection $c) => $c->map(fn ($r) => ['code' => $r->code, 'name' => $r->name, 'address' => $r->address ?? null,
            'is_active' => (bool) $r->is_active, 'updated_at' => self::time($r->updated_at)])];
    }

    private function qLocations(array $f, ?string $since): array
    {
        $q = DB::table('warehouse_locations as l')->join('warehouses', 'warehouses.id', '=', 'l.warehouse_id')->select('l.*', 'warehouses.code as warehouse_code')
            ->when($f['warehouse_code'] ?? null, fn ($q, $v) => $q->where('warehouses.code', $v))
            ->when($since, fn ($q) => $q->where('l.updated_at', '>=', $since));

        return [$q, 'l.id', fn (Collection $c) => $c->map(fn ($r) => ['id' => "{$r->warehouse_code}@{$r->code}", 'code' => $r->code, 'description' => $r->description,
            'warehouse_code' => $r->warehouse_code, 'is_active' => (bool) $r->is_active, 'updated_at' => self::time($r->updated_at)])];
    }

    private function qCustomers(array $f, ?string $since): array
    {
        return $this->partners('customers', $f, $since);
    }

    private function qVendors(array $f, ?string $since): array
    {
        return $this->partners('vendors', $f, $since);
    }

    private function partners(string $table, array $f, ?string $since): array
    {
        $q = DB::table($table)->when($since, fn ($q) => $q->where('updated_at', '>=', $since));
        $this->words($q, $f['search'] ?? null, ['code', 'name']);

        return [$q, 'id', fn (Collection $c) => $c->map(fn ($r) => ['id' => (int) $r->id, 'code' => $r->code, 'name' => $r->name]
            + ($table === 'customers' ? ['tax_no' => $r->tax_no] : []) + ['address' => $r->address, 'phone' => $r->phone, 'email' => $r->email,
                'is_active' => (bool) $r->is_active, 'updated_at' => self::time($r->updated_at)])];
    }

    private function qRequests(array $f, ?string $since): array
    {
        $q = DB::table('item_requests');
        $dated = \App\Support\SchemaCache::hasColumn('item_requests', 'request_date');
        $this->document($q, $f, 'number', $dated ? 'request_date' : 'created_at', $since, time: ! $dated);

        return [$q, 'id', function (Collection $c) {
            $lines = DB::table('item_request_lines')->whereIn('item_request_id', $c->pluck('id'))->orderBy('id')->get()->groupBy('item_request_id');

            return $c->map(fn ($r) => ['number' => $r->number, 'date' => self::date($r->request_date ?? null) ?? Carbon::parse($r->created_at)->timezone(self::ZONE)->toDateString(), 'status' => $r->status, 'requester' => $r->requester_name,
                'division' => $r->divisi, 'needed_date' => self::date($r->needed_date), 'note' => $r->note, 'updated_at' => self::time($r->updated_at),
                'items' => $this->lines($lines->get($r->id), fn ($l) => ['item_code' => $l->kode_barang, 'description' => $l->deskripsi_barang, 'qty' => (float) $l->qty,
                    'unit' => $l->satuan, 'qty_approved' => self::num($l->approved_qty), 'qty_given' => (float) $l->fulfilled_qty])]);
        }];
    }

    private function qDeliveryOrders(array $f, ?string $since): array
    {
        return $this->perLine('npbg', 'no_npbg', 'tgl_npbg', $f, $since, function (Collection $docs) {
            $status = DB::table('item_request_fulfillments')->whereIn('no_npbg', $docs->keys())->pluck('status', 'no_npbg');

            return fn ($no, $h) => ['type' => $h->tipe_npbg, 'customer' => $h->pelanggan, 'division' => $h->divisi, 'requester' => $h->peminta,
                'ship_to' => $h->alamat_kirim, 'ship_date' => self::date($h->shipdate), 'status' => $status[$no] ?? null];
        });
    }

    private function qReceipts(array $f, ?string $since): array
    {
        return $this->perLine('ri', 'no_ri', 'tgl_ri', $f, $since,
            fn () => fn ($no, $h) => ['vendor' => $h->vendor, 'po_number' => $h->no_po, 'delivery_note' => $h->no_surat_jalan],
            fn ($l) => ['price' => self::num($l->harga_satuan)]);
    }

    private function qPurchaseRequests(array $f, ?string $since): array
    {
        return $this->perLine('ppb', 'no_ppb', 'tgl_ppb', $f, $since, fn () => fn ($no, $h) => ['status' => $h->status, 'division' => $h->divisi,
            'requester' => $h->peminta, 'needed_date' => self::date($h->tgl_diperlukan), 'note' => $h->keterangan]);
    }

    private function qPurchaseOrders(array $f, ?string $since): array
    {
        // a "Menunggu PO" entry is not a purchase order yet
        $q = DB::table('purchase_orders as p')->leftJoin('vendors', 'vendors.id', '=', 'p.vendor_id')->where('p.status', '!=', PpbApprovalService::WAITING)
            ->select('p.*', 'vendors.name as vendor');
        $this->document($q, $f, 'p.number', 'p.date', $since, 'p.updated_at', 'p.status');

        return [$q, 'p.id', function (Collection $c) {
            $lines = DB::table('purchase_order_items as l')->leftJoin('items', 'items.id', '=', 'l.item_id')->leftJoin('units', 'units.id', '=', 'l.unit_id')
                ->whereIn('l.purchase_order_id', $c->pluck('id'))->orderBy('l.id')->select('l.*', 'items.code as item_code', 'units.code as unit')->get()->groupBy('purchase_order_id');
            $people = $this->people($c->pluck('created_by'));

            return $c->map(fn ($r) => ['number' => $r->number, 'date' => self::date($r->date), 'status' => $r->status, 'vendor' => $r->vendor,
                'created_by' => $people->get($r->created_by)?->name, 'created_by_id' => $r->created_by, 'division' => $r->divisi ?: $people->get($r->created_by)?->division,
                'expected_date' => self::date($r->expected_date), 'total' => (float) $r->total, 'updated_at' => self::time($r->updated_at),
                'items' => $this->lines($lines->get($r->id), fn ($l) => ['item_code' => $l->item_code, 'description' => $l->description_raw, 'qty' => (float) $l->qty, 'unit' => $l->unit,
                    'qty_received' => (float) $l->qty_received, 'price' => (float) $l->unit_price, 'total' => (float) $l->line_total])]);
        }];
    }

    private function qSalesOrders(array $f, ?string $since): array
    {
        $q = DB::table('sales_orders');
        $this->document($q, $f, 'number', 'order_date', null);
        if ($since) {
            $this->ordersChangedSince($q, $since);
        }

        return [$q, 'id', function (Collection $c) {
            $lines = SalesRows::counted(DB::table('sales_order_lines'))->whereIn('sales_order_id', $c->pluck('id'))->orderBy('sort')->orderBy('id')->get()->groupBy('sales_order_id');
            [$pickups, $changed, $work] = $this->pickups($c->pluck('id'));
            // where each item is to be picked up from, as the order says; what was really prepared is in pickups
            $from = DB::table('warehouses')->whereIn('id', $lines->flatten(1)->map(fn ($l) => $l->warehouse_id ?? null)->filter()->unique())->get()->keyBy('id');
            $people = $this->people($c->flatMap(fn ($r) => [$r->created_by, $r->responsible_id, $r->confirmed_by, $r->done_by]));

            return $c->map(fn ($r) => ['number' => $r->number, 'date' => self::date($r->order_date), 'status' => $r->status, 'progress' => self::progress($r, $work->get($r->id, collect()), $pickups->get($r->id, [])), 'customer' => $r->customer_name,
                'customer_po' => $r->customer_po, 'delivery_date' => self::date($r->delivery_date), 'delivery_address' => $r->delivery_address, 'delivery_method' => $r->delivery_method ?? null, 'delivery_note' => $r->delivery_note ?? null,
                'created_by' => $people->get($r->created_by)?->name, 'created_by_id' => $r->created_by, 'division' => $people->get($r->created_by)?->division, 'created_at' => self::time($r->created_at),
                'responsible' => $people->get($r->responsible_id)?->name, 'responsible_id' => $r->responsible_id,
                'confirmed_by' => $people->get($r->confirmed_by)?->name, 'confirmed_at' => self::time($r->confirmed_at), 'done_by' => $people->get($r->done_by)?->name, 'done_at' => self::time($r->done_at),
                'subtotal' => (float) $r->subtotal, 'tax' => (float) $r->ppn_amount, 'total' => (float) $r->total, 'updated_at' => self::time(max($r->updated_at, $changed->get($r->id))),
                'items' => $this->lines($lines->get($r->id), fn ($l) => ['item_code' => $l->item_code, 'description' => $l->description, 'qty' => (float) $l->qty, 'unit' => $l->unit,
                    'warehouse_code' => $from->get($l->warehouse_id ?? 0)?->code, 'warehouse_name' => $from->get($l->warehouse_id ?? 0)?->name, 'warehouse_address' => $from->get($l->warehouse_id ?? 0)?->address ?? null,
                    'price' => (float) $l->price, 'discount_percent' => (float) $l->discount_pct, 'total' => (float) $l->line_total]),
                'pickups' => $pickups->get($r->id, [])]);
        }];
    }

    private function qStockOpnames(array $f, ?string $since): array
    {
        $q = DB::table('stock_opnames as o')->leftJoin('warehouses', 'warehouses.id', '=', 'o.warehouse_id')->select('o.*', 'warehouses.code as warehouse_code');
        $this->document($q, $f, 'o.number', 'o.scheduled_date', $since, 'o.updated_at', 'o.status');

        return [$q, 'o.id', function (Collection $c) {
            $lines = DB::table('stock_opname_items as l')->join('items', 'items.id', '=', 'l.item_id')->whereIn('l.stock_opname_id', $c->pluck('id'))->orderBy('l.id')
                ->select('l.*', 'items.code as item_code', 'items.description as item_name')->get()->groupBy('stock_opname_id');

            return $c->map(fn ($r) => ['number' => $r->number, 'date' => self::date($r->scheduled_date), 'status' => $r->status, 'warehouse_code' => $r->warehouse_code,
                'method' => $r->count_method, 'posted_at' => self::time($r->posted_at), 'updated_at' => self::time($r->updated_at),
                'items' => $this->lines($lines->get($r->id), fn ($l) => ['item_code' => $l->item_code, 'description' => $l->item_name, 'system_qty' => (float) $l->system_qty,
                    'counted_qty' => self::num($l->physical_qty), 'difference' => self::num($l->difference)])]);
        }];
    }

    /** NPBG, RI and PPB keep one row per line; a document is all rows of one number. */
    private function perLine(string $table, string $number, string $date, array $f, ?string $since, callable $head, ?callable $extra = null): array
    {
        $q = DB::table($table)->whereNotNull($number)->select($number)->selectRaw('MAX(id) as last_id')->groupBy($number);
        $q->when($f['number'] ?? null, fn ($q, $v) => $q->where($number, $v))
            ->when($f['date_from'] ?? null, fn ($q, $v) => $q->where($date, '>=', $v))
            ->when($f['date_to'] ?? null, fn ($q, $v) => $q->where($date, '<=', $v))
            ->when($since, fn ($q) => $q->havingRaw('MAX(updated_at) >= ?', [$since]));

        return [$q, 'last_id', function (Collection $c) use ($table, $number, $date, $head, $extra) {
            $docs = DB::table($table)->whereIn($number, $c->pluck($number))->orderBy('id')->get()->groupBy($number);
            $make = $head($docs);

            return $c->map(fn ($r) => ['number' => $r->{$number}, 'date' => self::date($docs[$r->{$number}][0]->{$date})] + $make($r->{$number}, $docs[$r->{$number}][0])
                + ['updated_at' => self::time($docs[$r->{$number}]->max('updated_at')), 'items' => $this->lines($docs[$r->{$number}], fn ($l) => ['item_code' => $l->kode_barang,
                    'description' => $l->deskripsi_barang, 'qty' => (float) $l->kuantitas, 'unit' => $l->satuan] + ($extra ? $extra($l) : []))]);
        }];
    }

    private function document(Builder $q, array $f, string $number, string $date, ?string $since, string $updated = 'updated_at', string $status = 'status', bool $time = false): void
    {
        $q->when($f['number'] ?? null, fn ($q, $v) => $q->where($number, $v))
            ->when($f['status'] ?? null, fn ($q, $v) => $q->whereIn($status, array_map('trim', explode(',', strtoupper($v)))))
            ->when($f['date_from'] ?? null, fn ($q, $v) => $q->where($date, '>=', $time ? self::day($v) : $v))
            ->when($f['date_to'] ?? null, fn ($q, $v) => $time ? $q->where($date, '<', self::day($v, 1)) : $q->where($date, '<=', $v))
            ->when($since, fn ($q) => $q->where($updated, '>=', $since));
    }

    private function itemAndWarehouse(Builder $q, array $f): void
    {
        $q->when($f['item_code'] ?? null, fn ($q, $v) => $q->where('items.code', $v))
            ->when($f['warehouse_code'] ?? null, fn ($q, $v) => $q->where('warehouses.code', $v));
    }

    /** @param  list<string>  $columns */
    private function words(Builder $q, ?string $text, array $columns): void
    {
        foreach (preg_split('/\s+/', trim((string) $text), -1, PREG_SPLIT_NO_EMPTY) as $w) {
            $w = '%'.addcslashes($w, '%_\\').'%';
            $q->where(fn ($x) => collect($columns)->each(fn ($c) => $x->orWhere($c, 'like', $w)));
        }
    }

    /** the users of documents by id: their name and the division they work in */
    private function people(Collection $ids): Collection
    {
        return DB::table('users as u')->leftJoin('employees as e', 'e.id', '=', 'u.employee_id')->leftJoin('departments as d', 'd.id', '=', 'e.department_id')
            ->whereIn('u.id', $ids->filter()->unique())->select('u.id', 'u.name', 'd.name as division')->get()->keyBy('id');
    }

    private function lines(?Collection $lines, callable $map): array
    {
        return ($lines ?? collect())->values()->map(fn ($l, $i) => ['line' => $i + 1] + $map($l))->all();
    }

    /** the start of a day here (UTC+7) as the database keeps time */
    private static function day(string $date, int $add = 0): string
    {
        return Carbon::parse($date, self::ZONE)->startOfDay()->addDays($add)->timezone(config('app.timezone'))->toDateTimeString();
    }

    private static function time(?string $v): ?string
    {
        return $v ? Carbon::parse($v)->toIso8601String() : null;
    }

    private static function date(?string $v): ?string
    {
        return $v ? substr($v, 0, 10) : null;
    }

    private static function num(mixed $v): ?float
    {
        return $v === null ? null : (float) $v;
    }
}
