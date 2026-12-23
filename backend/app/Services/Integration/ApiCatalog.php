<?php

namespace App\Services\Integration;

/**
 * What STOCKWISE publishes to other systems: the rights, the endpoints and the events. The routes, the
 * documentation (OpenApi) and the screens all read this list. An endpoint is written here, in code; the
 * administrator switches it on or off, limits it and decides which integration may use it.
 */
final class ApiCatalog
{
    public const SCOPES = [
        'items.read' => 'Read the product master',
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
        'opname.read' => 'Read stock opnames',
        'prices.read' => 'See prices in purchase and sales documents',
    ];

    /** event => [what happened, the scope an integration needs to receive it] */
    public const EVENTS = [
        'item.created' => ['An item was added to the product master', 'items.read'],
        'item.updated' => ['An item of the product master changed', 'items.read'],
        'stock.updated' => ['The stock of an item changed in a warehouse', 'stock.read'],
        'stock.opname.completed' => ['A stock opname was approved and posted', 'opname.read'],
        'request.created' => ['An item request was made', 'requests.read'],
        'request.approved' => ['An item request passed its last approval', 'requests.read'],
        'npbg.created' => ['A delivery order was prepared', 'delivery_orders.read'],
        'npbg.completed' => ['The goods of a delivery order were handed over', 'delivery_orders.read'],
        'purchasing.order.created' => ['A purchase order was made', 'purchase_orders.read'],
        'purchasing.order.approved' => ['A purchase order was approved', 'purchase_orders.read'],
        'sales.order.approved' => ['A sales order was approved', 'sales_orders.read'],
    ];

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

    private const SEARCH = ['search' => ['string', 'Words in the code or name']];

    /** @return array<string, array{method:string, path:string, scope:string, entity:?string, group:string, summary:string, params:array<string, array{0:string,1:string}>, one?:string, body?:array<string,mixed>}> */
    public static function endpoints(): array
    {
        return [
            'items.index' => self::list('/items', 'items.read', 'items', 'Items', 'List items', self::SEARCH + ['kind' => ['string', 'BARANG, JASA or LIQUID'], 'is_active' => ['boolean', 'Only active (true) or inactive (false) items']]),
            'items.show' => self::one('/items/{code}', 'items.read', 'items', 'Items', 'One item by its code', 'code'),
            'stock.index' => self::list('/inventory/stock', 'stock.read', 'stock', 'Inventory', 'Stock per item and warehouse', self::SEARCH + ['item_code' => ['string', 'One item'], 'warehouse_code' => ['string', 'One warehouse']]),
            'movements.index' => self::list('/inventory/movements', 'stock.read', 'movements', 'Inventory', 'Stock movements, newest first', ['item_code' => ['string', 'One item'], 'warehouse_code' => ['string', 'One warehouse'], 'date_from' => self::DATES['date_from'], 'date_to' => self::DATES['date_to']]),
            'warehouses.index' => self::list('/warehouses', 'warehouses.read', 'warehouses', 'Warehouse', 'List warehouses'),
            'locations.index' => self::list('/warehouse/locations', 'warehouses.read', 'locations', 'Warehouse', 'List warehouse locations', ['warehouse_code' => ['string', 'One warehouse']]),
            'customers.index' => self::list('/customers', 'partners.read', 'customers', 'Partners', 'List customers', self::SEARCH),
            'vendors.index' => self::list('/vendors', 'partners.read', 'vendors', 'Partners', 'List vendors', self::SEARCH),
            'requests.index' => self::list('/requests', 'requests.read', 'requests', 'Item requests', 'List item requests', self::DATES + ['status' => ['string', 'One status']]),
            'requests.show' => self::one('/requests/{number}', 'requests.read', 'requests', 'Item requests', 'One item request by its number', 'number'),
            'requests.store' => ['method' => 'POST', 'path' => '/requests', 'scope' => 'requests.create', 'entity' => 'requests', 'group' => 'Item requests',
                'summary' => 'Create an item request; the warehouse verifies it and it follows the normal approval', 'params' => [], 'body' => [
                    'requester_name' => ['string', true, 'Who asks', 'Budi Santoso'], 'division' => ['string', false, 'Division of the requester', 'IT'],
                    'contact' => ['string', false, 'Phone or email of the requester', '0812000000'], 'needed_date' => ['date', true, 'When it is needed', '2027-01-15'],
                    'note' => ['string', false, 'Purpose', 'New workstation'], 'items' => ['items', true, 'The goods asked, 1 to 50', null],
                ]],
            'delivery_orders.index' => self::list('/delivery-orders', 'delivery_orders.read', 'delivery_orders', 'Delivery orders', 'List delivery orders (NPBG)', self::DATES),
            'receipts.index' => self::list('/receipts', 'receipts.read', 'receipts', 'Receipts', 'List receipts (RI)', self::DATES),
            'purchase_requests.index' => self::list('/purchase-requests', 'purchase_requests.read', 'purchase_requests', 'Purchasing', 'List purchase requests (PPB)', self::DATES),
            'purchase_requests.store' => ['method' => 'POST', 'path' => '/purchase-requests', 'scope' => 'purchase_requests.create', 'entity' => null, 'group' => 'Purchasing',
                'summary' => 'Create a draft purchase request; STOCKWISE submits it, approves it and picks vendor and price', 'params' => [], 'body' => [
                    'requester_name' => ['string', false, 'Who asks', 'Budi Santoso'], 'division' => ['string', false, 'Division', 'GUDANG'],
                    'needed_date' => ['date', false, 'When it is needed', '2027-01-15'], 'note' => ['string', false, 'Remarks', 'Order 4711 of the ERP'],
                    'items' => ['items', true, 'The goods to buy, 1 to 50', null],
                ]],
            'purchase_orders.index' => self::list('/purchase-orders', 'purchase_orders.read', 'purchase_orders', 'Purchasing', 'List purchase orders', self::DATES + ['status' => ['string', 'One status']]),
            'sales_orders.index' => self::list('/sales-orders', 'sales_orders.read', 'sales_orders', 'Sales', 'List sales orders', self::DATES + ['status' => ['string', 'One status']]),
            'stock_opnames.index' => self::list('/stock-opnames', 'opname.read', 'stock_opnames', 'Inventory', 'List stock opnames', self::DATES + ['status' => ['string', 'One status']]),
        ];
    }

    private static function list(string $path, string $scope, string $entity, string $group, string $summary, array $params = []): array
    {
        return ['method' => 'GET', 'path' => $path, 'scope' => $scope, 'entity' => $entity, 'group' => $group, 'summary' => $summary, 'params' => $params + self::LIST];
    }

    private static function one(string $path, string $scope, string $entity, string $group, string $summary, string $key): array
    {
        return ['method' => 'GET', 'path' => $path, 'scope' => $scope, 'entity' => $entity, 'group' => $group, 'summary' => $summary, 'params' => [], 'one' => $key];
    }
}
