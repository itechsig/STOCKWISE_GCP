<?php

namespace App\Models;

use App\Support\LooseSearch;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One more name an item goes by: the technical one, a vendor's, or the warehouse's own. */
class ItemAlias extends Model
{
    public const VENDOR = 'VENDOR';

    public const SALES = 'SALES';

    /** SALES: as Sales or the customer calls it, given on a Sales Quotation / Sales Order line (2026-12-21) */
    public const KINDS = ['TEKNIS' => 'Technical', 'VENDOR' => 'Vendor', 'GUDANG' => 'Warehouse', 'SALES' => 'Sales'];

    protected $fillable = [
        'item_id', 'kind', 'vendor_id', 'alias_description', 'alias_normalized', 'source',
        'confidence', 'match_status', 'created_by',
    ];

    protected function casts(): array
    {
        return ['confidence' => 'float'];
    }

    protected static function booted(): void
    {
        static::saving(function (ItemAlias $alias) {
            $alias->alias_normalized = Item::normalize($alias->alias_description);
        });
    }

    public function item(): BelongsTo
    {
        return $this->belongsTo(Item::class);
    }

    public function vendor(): BelongsTo
    {
        return $this->belongsTo(Vendor::class);
    }

    /**
     * The alias names given on the lines of a Sales Quotation / Sales Order (optional): checked before the document is
     * saved (a name another item already goes by is refused), kept in the item's master as a Sales name once it is.
     *
     * @param  array<int|string, array>  $lines  the lines as sent: item_id, alias
     * @return \Closure(?int $userId, string $source): void  adds them (inside the document's transaction)
     */
    public static function fromLines(array $lines): \Closure
    {
        $names = [];
        foreach (array_values($lines) as $i => $l) {
            $name = trim(preg_replace('/\s+/u', ' ', (string) ($l['alias'] ?? '')));
            if ($name === '' || empty($l['item_id']) || ! self::kindsReady()) {
                continue;
            }
            $norm = Item::normalize($name);
            $item = Item::find((int) $l['item_id']);
            if (! $item || $norm === Item::normalize((string) $item->description)) {
                continue; // the master's own name
            }
            $other = self::where('alias_normalized', $norm)->where('item_id', '!=', $item->id)->with('item:id,code')->first();
            if ($other) {
                throw \Illuminate\Validation\ValidationException::withMessages(["lines.{$i}.alias" => "Nama alias \"{$name}\" sudah dipakai {$other->item?->code}."]);
            }
            $names[$item->id.'|'.$norm] = [$item->id, $name];
        }

        return function (?int $userId, string $source) use ($names) {
            foreach ($names as [$itemId, $name]) {
                if (! self::where('item_id', $itemId)->where('alias_normalized', Item::normalize($name))->exists()) {
                    self::create(['item_id' => $itemId, 'kind' => self::SALES, 'alias_description' => mb_substr($name, 0, 400), 'source' => mb_substr($source, 0, 60),
                        'match_status' => 'MANUAL', 'created_by' => $userId]);
                }
            }
        };
    }

    /** Until the migration has run a name has no kind. */
    public static function kindsReady(): bool
    {
        return SchemaCache::hasColumn('item_aliases', 'kind');
    }

    public function toRow(): array
    {
        return ['id' => $this->id, 'kind' => $this->kind ?? 'GUDANG', 'name' => $this->alias_description, 'vendor_id' => $this->vendor_id,
            'vendor' => $this->relationLoaded('vendor') ? $this->vendor?->name : null];
    }

    /** @return \Illuminate\Database\Query\Builder the ids of the items a word of a search names (for whereIn) */
    public static function itemIds(string $word): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('item_aliases')->whereLoose('alias_description', LooseSearch::term($word))->select('item_id');
    }

    /** @return \Illuminate\Database\Query\Builder their codes (for the documents kept by item code) */
    public static function itemCodes(string $word): \Illuminate\Database\Query\Builder
    {
        return \Illuminate\Support\Facades\DB::table('items')->whereIn('id', self::itemIds($word))->select('code');
    }
}
