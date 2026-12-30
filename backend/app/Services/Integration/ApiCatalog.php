<?php

namespace App\Services\Integration;

use App\Services\DeliveryTracking;

/**
 * What STOCKWISE publishes to other systems: the rights, the endpoints and the events. The routes, the
 * documentation (OpenApi) and the screens all read this list. An endpoint is written here, in code; the
 * administrator switches it on or off, limits it and decides which integration may use it.
 */
final class ApiCatalog
{
    /** the rights by module; Access makes them finer: per kind of data, per field, prices apart */
    public const SCOPES = [
        'items.read' => 'Read the product master',
        'masters.read' => 'Read item categories, units and unit conversions',
        'projects.read' => 'Read projects',
        'organization.read' => 'Read sites, departments and employees (education and phone numbers can be left out)',
        'stock_analysis.read' => 'Read stock analysis (safety stock, what to reorder)',
        'transfers.read' => 'Read stock transfers',
        'adjustments.read' => 'Read stock adjustments',
        'purchase_information.read' => 'Read purchase information (items per vendor)',
        'purchase_returns.read' => 'Read purchase returns',
        'sales_quotations.read' => 'Read sales quotations',
        'sales_information.read' => 'Read sales information',
        'boms.read' => 'Read bills of materials',
        'production.read' => 'Read manufacturing and disassembly orders',
        'loans.read' => 'Read goods lent and borrowed',
        'custody.read' => 'Read goods in custody (STPP)',
        'fleet.read' => 'Read vehicles, their maintenance and tyres',
        'used_returns.read' => 'Read used goods returned',
        'workshop.read' => 'Read workshop jobs',
        'accounting.read' => 'Read accounts, journals and stock value (with amounts)',
        'stock.read' => 'Read stock and stock movements',
        'warehouses.read' => 'Read warehouses and locations',
        'partners.read' => 'Read customers and vendors',
        'requests.read' => 'Read item requests',
        'requests.create' => 'Create item requests (verified and approved in STOCKWISE)',
        'delivery_orders.read' => 'Read delivery orders (NPBG)',
        'receipts.read' => 'Read receipts (RI)',
        'purchase_requests.read' => 'Read purchase requests (PPB)',
        'purchase_requests.create' => 'Create draft purchase requests',
        'purchase_orders.read' => 'Read purchase orders',
        'sales_orders.read' => 'Read sales orders',
        'deliveries.update' => 'Report the delivery of sales orders (driver, on the way, delivered)',
        'opname.read' => 'Read stock opnames',
        'prices.read' => 'See prices in purchase and sales data',
    ];

    /** the rights per module; the screen offers what each one opens (Access::choices) */
    public const GROUPS = [
        'Master data' => ['items.read', 'masters.read', 'warehouses.read', 'partners.read', 'projects.read', 'organization.read'],
        'Inventory' => ['stock.read', 'stock_analysis.read', 'transfers.read', 'adjustments.read', 'opname.read'],
        'Requests & deliveries' => ['requests.read', 'requests.create', 'delivery_orders.read', 'deliveries.update'],
        'Purchasing' => ['purchase_requests.read', 'purchase_requests.create', 'purchase_information.read', 'purchase_orders.read', 'receipts.read', 'purchase_returns.read'],
        'Sales' => ['sales_quotations.read', 'sales_orders.read', 'sales_information.read'],
        'Manufacturing' => ['boms.read', 'production.read'],
        'Tracking' => ['loans.read', 'custody.read', 'fleet.read', 'used_returns.read', 'workshop.read'],
        'Accounting' => ['accounting.read'],
    ];

    /** a kind of data => [the right that narrows it, what the screen says, the event that would tell of the rest] */
    public const LIMITS = [
        'sales_orders' => ['only:sales_orders.prepared', 'Only after the warehouse has prepared the goods', 'sales.order.approved'],
    ];

    /** event => [what happened, the scope an integration needs to receive it] */
    public const EVENTS = [
        'item.created' => ['An item was added to the product master', 'items.read'],
        'item.updated' => ['An item of the product master changed', 'items.read'],
        'stock.updated' => ['The stock of an item changed in a warehouse', 'read:stock'],
        'stock.opname.completed' => ['A stock opname was approved and posted', 'opname.read'],
        'request.created' => ['An item request was made', 'requests.read'],
        'request.approved' => ['An item request passed its last approval', 'requests.read'],
        'npbg.created' => ['A delivery order was prepared', 'delivery_orders.read'],
        'npbg.ready' => ['The goods of a delivery order are ready to ship', 'delivery_orders.read'],
        'npbg.completed' => ['The goods of a delivery order were handed over', 'delivery_orders.read'],
        'purchasing.order.created' => ['A purchase order was made', 'purchase_orders.read'],
        'purchasing.order.approved' => ['A purchase order was approved', 'purchase_orders.read'],
        'sales.order.approved' => ['A sales order was approved', 'sales_orders.read'],
    ];

    /** the kind of data an event tells about; its hidden fields stay out of the event too */
    public static function eventEntity(string $type): string
    {
        $right = self::EVENTS[$type][1] ?? '';

        return collect(DataReader::ENTITIES)->keys()->first(fn ($e) => DataReader::scope($e) === $right, 'items');
    }

    private const LIST = [
        'page' => ['integer', 'Page number, from 1'],
        'per_page' => ['integer', 'Rows per page, 25 by default, at most 100'],
        'updated_since' => ['string', 'Only what changed at or after this time (ISO 8601)'],
    ];

    private const DATES = [
        'date_from' => ['string', 'Document date from (YYYY-MM-DD)'],
        'date_to' => ['string', 'Document date to (YYYY-MM-DD)'],
        'number' => ['string', 'One document number'],
    ];

    private const STATUS = ['status' => ['string', 'One status']];

    private const ITEM = ['item_code' => ['string', 'One item']];

    private const SEARCH = ['search' => ['string', 'Words in the code or name']];

    /** @return array<string, array{method:string, path:string, scope:string, entity:?string, group:string, summary:string, params:array<string, array{0:string,1:string}>, one?:string, body?:array<string,mixed>}> */
    public static function endpoints(): array
    {
        return [
            'items.index' => self::list('/items', 'items', 'Items', 'List items', self::SEARCH + ['kind' => ['string', 'BARANG, JASA or LIQUID'], 'is_active' => ['boolean', 'Only active (true) or inactive (false) items']]),
            'items.show' => self::one('/items/{code}', 'items', 'Items', 'One item by its code', 'code'),
            'stock.index' => self::list('/inventory/stock', 'stock', 'Inventory', 'Stock per item and warehouse', self::SEARCH + ['item_code' => ['string', 'One item'], 'warehouse_code' => ['string', 'One warehouse']]),
            'movements.index' => self::list('/inventory/movements', 'movements', 'Inventory', 'Stock movements, newest first', ['item_code' => ['string', 'One item'], 'warehouse_code' => ['string', 'One warehouse'], 'date_from' => self::DATES['date_from'], 'date_to' => self::DATES['date_to']]),
            'warehouses.index' => self::list('/warehouses', 'warehouses', 'Warehouse', 'List warehouses'),
            'locations.index' => self::list('/warehouse/locations', 'locations', 'Warehouse', 'List warehouse locations', ['warehouse_code' => ['string', 'One warehouse']]),
            'customers.index' => self::list('/customers', 'customers', 'Partners', 'List customers', self::SEARCH),
            'vendors.index' => self::list('/vendors', 'vendors', 'Partners', 'List vendors', self::SEARCH),
            'requests.index' => self::list('/requests', 'requests', 'Item requests', 'List item requests', self::DATES + ['status' => ['string', 'One status']]),
            'requests.show' => self::one('/requests/{number}', 'requests', 'Item requests', 'One item request by its number', 'number'),
            'requests.store' => ['method' => 'POST', 'path' => '/requests', 'scope' => 'requests.create', 'entity' => 'requests', 'group' => 'Item requests',
                'summary' => 'Create an item request; the warehouse verifies it and it follows the normal approval', 'params' => [], 'body' => [
                    'requester_name' => ['string', true, 'Who asks', 'Budi Santoso'], 'division' => ['string', false, 'Division of the requester', 'IT'],
                    'contact' => ['string', false, 'Phone or email of the requester', '0812000000'], 'needed_date' => ['date', true, 'When it is needed', '2027-01-15'],
                    'note' => ['string', false, 'Purpose', 'New workstation'], 'items' => ['items', true, 'The goods asked, 1 to 50', null],
                ]],
            'delivery_orders.index' => self::list('/delivery-orders', 'delivery_orders', 'Delivery orders', 'List delivery orders (NPBG)', self::DATES),
            'receipts.index' => self::list('/receipts', 'receipts', 'Receipts', 'List receipts (RI)', self::DATES),
            'purchase_requests.index' => self::list('/purchase-requests', 'purchase_requests', 'Purchasing', 'List purchase requests (PPB)', self::DATES),
            'purchase_requests.store' => ['method' => 'POST', 'path' => '/purchase-requests', 'scope' => 'purchase_requests.create', 'entity' => null, 'group' => 'Purchasing',
                'summary' => 'Create a draft purchase request; STOCKWISE submits it, approves it and picks vendor and price', 'params' => [], 'body' => [
                    'requester_name' => ['string', false, 'Who asks', 'Budi Santoso'], 'division' => ['string', false, 'Division', 'GUDANG'],
                    'needed_date' => ['date', false, 'When it is needed', '2027-01-15'], 'note' => ['string', false, 'Remarks', 'Order 4711 of the ERP'],
                    'items' => ['items', true, 'The goods to buy, 1 to 50', null],
                ]],
            'purchase_orders.index' => self::list('/purchase-orders', 'purchase_orders', 'Purchasing', 'List purchase orders', self::DATES + ['status' => ['string', 'One status']]),
            'sales_orders.index' => self::list('/sales-orders', 'sales_orders', 'Sales', 'List sales orders with the admin who made them; items[].warehouse_* is the warehouse each item is to be picked up from, pickups[] what the warehouse has prepared, with the photos taken when the goods were ready and when they were picked up; progress is how far the order is: DRAFT, WAITING_APPROVAL, APPROVED, IN_VERIFICATION, IN_REQUEST_APPROVAL, WAITING_PURCHASE (not in stock, being bought), AT_WAREHOUSE, PREPARED, READY_FOR_PICKUP, PARTLY_PICKED_UP, PICKED_UP, DONE, CANCELLED; a driver may leave from READY_FOR_PICKUP on; the goods in pickups[] are already reserved for the order, so they are no longer in the available stock; a connection may be limited to orders whose goods were prepared; delivery_method is DELIVERY (delivered by us), PICKUP or COURIER', self::DATES + ['status' => ['string', 'One status or several with a comma: CONFIRMED (in process), DONE, CANCELLED, DRAFT, WAITING']]),
            'pickup_photos.show' => ['method' => 'GET', 'path' => '/pickup-photos/{photo}', 'scope' => 'sales_orders.read', 'entity' => null, 'group' => 'Sales', 'file' => 'image/*',
                'summary' => 'The photo at pickups[].ready_photo_url or pickup_photo_url of a sales order, fetched with the same API key', 'params' => [], 'one' => 'photo'],
            'item_categories.index' => self::module('/item-categories', 'item_categories', 'Items', self::SEARCH),
            'units.index' => self::module('/units', 'units', 'Items', self::SEARCH),
            'item_units.index' => self::module('/item-units', 'item_units', 'Items', self::ITEM),
            'customer_addresses.index' => self::module('/customer-addresses', 'customer_addresses', 'Partners', self::SEARCH),
            'projects.index' => self::module('/projects', 'projects', 'Partners', self::SEARCH + self::STATUS),
            'sites.index' => self::module('/organization/sites', 'sites', 'Organization'),
            'departments.index' => self::module('/organization/departments', 'departments', 'Organization'),
            'employees.index' => self::module('/organization/employees', 'employees', 'Organization', self::SEARCH),
            'stock_analysis.index' => self::module('/inventory/analysis', 'stock_analysis', 'Inventory', self::ITEM + self::STATUS),
            'stock_transfers.index' => self::module('/stock-transfers', 'stock_transfers', 'Inventory', self::DATES + self::STATUS),
            'stock_adjustments.index' => self::module('/stock-adjustments', 'stock_adjustments', 'Inventory', self::DATES + self::STATUS),
            'purchase_information.index' => self::module('/purchase-information', 'purchase_information', 'Purchasing', self::ITEM + self::STATUS),
            'purchase_returns.index' => self::module('/purchase-returns', 'purchase_returns', 'Purchasing', self::DATES + self::STATUS),
            'sales_quotations.index' => self::module('/sales-quotations', 'sales_quotations', 'Sales', self::DATES + self::STATUS),
            'sales_information.index' => self::module('/sales-information', 'sales_information', 'Sales', self::ITEM + ['kind' => ['string', 'One kind, e.g. PRICE']]),
            'boms.index' => self::module('/production/boms', 'boms', 'Manufacturing', ['number' => self::DATES['number']] + self::STATUS),
            'production_orders.index' => self::module('/production/orders', 'production_orders', 'Manufacturing', self::DATES + self::STATUS),
            'disassemblies.index' => self::module('/production/disassemblies', 'disassemblies', 'Manufacturing', self::DATES + self::STATUS),
            'loans.index' => self::module('/tracking/loans', 'loans', 'Tracking', self::DATES + self::STATUS),
            'borrowings.index' => self::module('/tracking/borrowings', 'borrowings', 'Tracking', self::DATES + self::STATUS),
            'custody.index' => self::module('/tracking/custody', 'custody', 'Tracking', self::DATES + self::STATUS),
            'assets.index' => self::module('/tracking/assets', 'assets', 'Tracking', self::SEARCH),
            'deliveries.update' => ['method' => 'POST', 'path' => '/delivery-updates', 'scope' => 'deliveries.update', 'entity' => null, 'group' => 'Sales',
                'summary' => 'Report one step of the delivery of a sales order; it shows on the order at once. It moves no stock and leaves the order\'s status as it is', 'params' => [], 'body' => [
                    'order_number' => ['string', true, 'The sales order (delivery_method DELIVERY, status CONFIRMED or DONE)', 'SO/XII/26/007'],
                    'delivery_number' => ['string', true, 'The number of the delivery in your system; every step of it sends the same one', 'DMS-0001'],
                    'status' => ['string', true, 'One of: '.implode(', ', DeliveryTracking::STATUSES), 'ON_THE_WAY'],
                    'status_label' => ['string', false, 'The status in your own words, shown on the order instead of ours', null],
                    'happened_at' => ['string', false, 'When it happened (ISO 8601 with offset); default: now', '2026-12-26T09:30:00+07:00'],
                    'driver' => ['string', false, 'Name of the driver; later steps need not repeat it', 'Budi'], 'vehicle' => ['string', false, 'Vehicle or plate number', 'B 1234 XY'],
                    'delivery_order' => ['string', false, 'The delivery_order of the pickups this delivery carries', 'NPBG/MANUAL/XII/26/003'],
                    'received_by' => ['string', false, 'Who received the goods, with DELIVERED', 'Ibu Sinta'], 'note' => ['string', false, 'Remarks, or why it failed', null],
                ]],
            'maintenance_orders.index' => self::module('/tracking/maintenance', 'maintenance_orders', 'Tracking', self::DATES + self::STATUS),
            'tyre_changes.index' => self::module('/tracking/tyres', 'tyre_changes', 'Tracking', array_diff_key(self::DATES, ['number' => 0]) + self::STATUS),
            'used_returns.index' => self::module('/tracking/used-returns', 'used_returns', 'Tracking', self::DATES + self::STATUS),
            'workshop_orders.index' => self::module('/tracking/workshop-jobs', 'workshop_orders', 'Tracking', self::DATES + self::STATUS),
            'accounts.index' => self::module('/accounting/accounts', 'accounts', 'Accounting', self::SEARCH),
            'journals.index' => self::module('/accounting/journals', 'journals', 'Accounting', self::DATES),
            'stock_values.index' => self::module('/accounting/stock-values', 'stock_values', 'Accounting', self::ITEM),
            'stock_opnames.index' => self::list('/stock-opnames', 'stock_opnames', 'Inventory', 'List stock opnames', self::DATES + ['status' => ['string', 'One status']]),
        ];
    }

    /** a list whose right and name come from its entity (ModuleData) */
    private static function module(string $path, string $entity, string $group, array $params = []): array
    {
        return self::list($path, $entity, $group, 'List '.lcfirst(DataReader::ENTITIES[$entity][0]), $params);
    }

    private static function list(string $path, string $entity, string $group, string $summary, array $params = []): array
    {
        return ['method' => 'GET', 'path' => $path, 'scope' => DataReader::scope($entity), 'entity' => $entity, 'group' => $group, 'summary' => $summary, 'params' => $params + self::LIST];
    }

    private static function one(string $path, string $entity, string $group, string $summary, string $key): array
    {
        return ['method' => 'GET', 'path' => $path, 'scope' => DataReader::scope($entity), 'entity' => $entity, 'group' => $group, 'summary' => $summary, 'params' => [], 'one' => $key];
    }
}
