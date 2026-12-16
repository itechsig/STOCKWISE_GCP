<?php

namespace App\Services;

use App\Models\Item;
use App\Models\SalesInformation;
use App\Models\SalesQuotation;
use App\Models\SalesQuotationLine;
use App\Models\Unit;
use App\Services\Mrp\MrpQty;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * The last price a customer has in Sales Information, per item (or per name, for what was quoted without an item of the
 * master): what a Sales Order is priced with.
 *
 * A price from a quotation counts once the customer accepted it (its answer, or its PO matching), and goes on counting
 * after the quotation's validity: that is the time to accept it. A price typed in Sales Information by hand counts within
 * the dates given there. The customer's own price goes before one for every customer; then the latest.
 */
class SalesPrices
{
    public function __construct(private readonly UomConverter $uom) {}

    /** @return Collection<string, array<string, mixed>> by key(): the price in force */
    public function forCustomer(int $customerId): Collection
    {
        if (! SalesInformation::ready()) {
            return collect();
        }
        $today = now()->timezone('Asia/Jakarta')->toDateString();
        $linked = SalesInformation::fromQuotationReady();
        $rows = SalesInformation::query()->with('item:id,code,description,unit_id,is_active')->where(['kind' => 'PRICE', 'is_active' => true])->whereNotNull('price')
            ->where(fn ($x) => $x->where('customer_id', $customerId)->orWhereNull('customer_id'))
            ->orderByRaw('customer_id IS NULL')->orderByDesc('id')->get();
        $quotations = $linked ? SalesQuotation::whereIn('id', $rows->pluck('sales_quotation_id')->filter()->unique())->get()->keyBy('id') : collect();
        $named = SalesQuotationLine::whereIn('sales_quotation_id', $quotations->keys())->whereNull('item_id')->get()->groupBy('sales_quotation_id');

        $out = collect();
        foreach ($rows as $s) {
            $q = $linked && $s->sales_quotation_id ? $quotations->get($s->sales_quotation_id) : null;
            if ($linked && $s->sales_quotation_id) {
                if (! $q || ! $q->isAccepted() || $q->status === 'CANCELLED') {
                    continue;
                }
            } elseif (($s->valid_from && $s->valid_from->toDateString() > $today) || ($s->valid_until && $s->valid_until->toDateString() < $today)) {
                continue;
            }
            $line = null;
            if (! $s->item_id) {
                // quoted by name only: the row's title is "SQ/… · name", cut at 150 characters
                $name = $q ? mb_substr($s->title, mb_strlen("{$q->label()} · ")) : '';
                $line = $name === '' ? null : $named->get($q->id, collect())->first(fn ($l) => str_starts_with((string) $l->description, $name));
                if (! $line) {
                    continue;
                }
            }
            $key = self::key($s->item_id, $line?->description);
            if ($out->has($key) || ($s->item_id && ! $s->item?->is_active)) {
                continue;
            }
            $out->put($key, [
                'si_id' => $s->id, 'item_id' => $s->item_id, 'item_code' => $s->item?->code, 'description' => $line ? $line->description : $s->item?->description,
                'unit' => $s->unit, 'price' => (string) $s->price, 'discount_pct' => (string) ($s->discount_pct ?? '0'),
                // a service quoted as text: no stock, never asked from the warehouse
                'non_stock' => $line?->line_type === 'TEXT',
                'source' => $q ? $q->label() : $s->title, 'date' => ($s->valid_from ?? $s->created_at)?->toDateString(), 'every_customer' => $s->customer_id === null,
            ]);
        }

        return $out;
    }

    public static function key(?int $itemId, ?string $name): string
    {
        return $itemId ? "item:{$itemId}" : 'name:'.mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', (string) $name)));
    }

    /**
     * The price of one line in the unit it is ordered in, or null when Sales Information has none (or has it in a unit
     * that cannot be converted).
     *
     * @param  Collection<string, array<string, mixed>>  $prices
     * @return array{sales_information_id:int, price:string, discount_pct:string, non_stock:bool}|null
     */
    public function price(Collection $prices, ?Item $item, ?string $name, ?string $unit): ?array
    {
        $hit = $prices->get(self::key($item?->id, $name));
        if (! $hit) {
            return null;
        }
        $price = $hit['price'];
        $unit = mb_strtoupper(trim((string) $unit));
        $from = mb_strtoupper(trim((string) $hit['unit']));
        $item = $item?->product_kind === 'JASA' ? null : $item; // a service: its unit is a word, never converted
        if ($item) {
            $base = Unit::find($item->unit_id);
            $from = $from !== '' ? $from : (string) $base?->code;
            $unit = $unit !== '' ? $unit : (string) $base?->code;
        }
        if ($from !== '' && $unit !== $from) {
            $a = $item ? Unit::fromText($from) : null;
            $b = $item ? Unit::fromText($unit) : null;
            if (! $a || ! $b) {
                return null;
            }
            try {
                $price = bcdiv(bcmul(MrpQty::dec($price), $this->uom->documentRatio($item, $b), 10), $this->uom->documentRatio($item, $a), 10);
            } catch (ValidationException) {
                return null;
            }
        }

        return ['sales_information_id' => $hit['si_id'], 'price' => UomConverter::roundDec($price, 2), 'discount_pct' => UomConverter::roundDec($hit['discount_pct'], 2), 'non_stock' => $hit['non_stock']];
    }
}
