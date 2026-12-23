<?php

namespace App\Services\Accounting;

use App\Models\Npbg;
use App\Models\Ri;
use App\Models\StockMovement;
use App\Support\Accounting\AccountRoles as R;
use Illuminate\Support\Facades\DB;

/**
 * Which accounts a valued stock movement is booked to (docs/accounting-flow.html). The movement's own document
 * decides: a receipt of a PO against "hutang belum ditagih", goods handed over for a sale to the cost of sales,
 * for a Manufacturing / Disassembly Order to work in progress, any other hand-over to the usage expense of the
 * item's category, a count difference to the inventory gain / loss. A transfer between warehouses books nothing.
 */
final class StockJournal
{
    /** goods out to production (work in progress) */
    private const WIP_OUT = ['MRP_CONSUME', 'MRP_SCRAP', 'MRP_REVERSE_OUT', 'DISASSEMBLY_OUT', 'DISASSEMBLY_REVERSE_OUT'];

    /** goods in from production */
    private const WIP_IN = ['MRP_PRODUCE', 'MRP_REVERSE_IN', 'DISASSEMBLY_IN', 'DISASSEMBLY_REVERSE_IN'];

    /** @var array<int, string> npbg id => SALE / WIP / USE */
    private static array $npbgUse = [];

    /**
     * @return array{debit:?int, credit:?int, dimension:?string}|null  null: nothing to book (a transfer)
     */
    public static function accounts(StockMovement $m, int $direction): ?array
    {
        $type = $m->movement_type;
        if (in_array($type, ['TRANSFER_IN', 'TRANSFER_OUT', 'RESERVATION', 'RELEASE_RESERVATION'], true)) {
            return null;
        }
        $item = (int) $m->item_id;
        $inventory = CategoryAccounts::forItem($item, R::INVENTORY);
        $ref = $m->reference;
        $dimension = null;

        // the other side of the inventory account
        $other = match (true) {
            in_array($type, ['RECEIVING', 'RI_CORRECTION_IN', 'RI_CORRECTION_OUT'], true) => self::receiptAccount($ref instanceof Ri ? $ref : null),
            $type === 'STOCK_OUT' => (function () use ($ref, $item, &$dimension) {
                $use = $ref instanceof Npbg ? self::npbgUse($ref) : 'USE';
                $dimension = $ref instanceof Npbg ? trim(implode(' · ', array_filter([$ref->divisi, $ref->pelanggan]))) ?: null : null;

                return match ($use) {
                    'SALE' => CategoryAccounts::forItem($item, R::COGS),
                    'WIP' => R::id(R::WIP),
                    default => CategoryAccounts::forItem($item, R::EXPENSE),
                };
            })(),
            $type === 'RETURN_OUT' => R::id(R::RETURN_CLAIM),
            in_array($type, ['STOCK_ADJUSTMENT', 'ACCURATE_SYNC'], true) => R::id($direction > 0 ? R::ADJUST_GAIN : R::ADJUST_LOSS),
            $type === 'OPENING_BALANCE' => R::id(R::OPENING_EQUITY),
            in_array($type, self::WIP_OUT, true), in_array($type, self::WIP_IN, true) => R::id(R::WIP),
            $type === 'RETURN' => CategoryAccounts::forItem($item, R::EXPENSE), // goods back from use
            default => R::id(R::OTHER_RECEIPT), // STOCK_IN and anything else coming in
        };

        return $direction > 0
            ? ['debit' => $inventory, 'credit' => $other, 'dimension' => $dimension]
            : ['debit' => $other, 'credit' => $inventory, 'dimension' => $dimension];
    }

    /** A receipt of a PO: hutang belum ditagih; of a Manufacturing Order: work in progress; any other: other receipts. */
    private static function receiptAccount(?Ri $ri): ?int
    {
        return match ($ri?->source()) {
            'PO' => R::id(R::GRIR),
            'MO' => R::id(R::WIP),
            default => R::id(R::OTHER_RECEIPT),
        };
    }

    /** What the goods of a Delivery Order are for: the request's Sales Order, MO / Disassembly Order, else own use. */
    public static function npbgUse(Npbg $npbg): string
    {
        if (isset(self::$npbgUse[$npbg->id])) {
            return self::$npbgUse[$npbg->id];
        }
        $owner = DB::table('item_request_fulfillment_lines as l')
            ->join('item_request_fulfillments as f', 'f.id', '=', 'l.item_request_fulfillment_id')
            ->join('warehouse_gate_links as g', 'g.item_request_id', '=', 'f.item_request_id')
            ->where('l.npbg_id', $npbg->id)->value('g.owner_type');
        $use = match (true) {
            $owner === 'SO' => 'SALE',
            in_array($owner, ['MO', 'DSA'], true) => 'WIP',
            mb_strtolower(trim((string) $npbg->tipe_npbg)) === 'penjualan' => 'SALE',
            default => 'USE',
        };

        return self::$npbgUse[$npbg->id] = $use;
    }

    public static function forget(): void
    {
        self::$npbgUse = [];
    }
}
