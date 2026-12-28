<?php

namespace App\Services\Integration;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Integration\Integration;
use App\Models\Integration\IntegrationRecordLink;
use App\Models\Item;
use App\Models\Unit;
use App\Models\Vendor;
use App\Models\Warehouse;
use App\Services\DeliveryTracking;
use App\Services\Inventory\StockLedgerService;
use App\Services\Uom\CategoryUomRules;
use App\Support\CustomerAddress;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Brings a mapped record of another system into a master of STOCKWISE. Only masters: stock and documents change
 * through their own workflow. A record is found again by its link, then by its code (or name), so it is never
 * made twice; an item keeps its code and its unit, as documents and stock are counted by them.
 */
class EntityWriter
{
    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const SKIPPED = 'skipped';

    public const CONFLICT = 'conflicts';

    /** entity => [label, target field => [type, required, what]] */
    public const ENTITIES = [
        'items' => ['Items', [
            'external_id' => ['string', false, 'Id in the other system (default: the code)'], 'code' => ['string', true, 'Item code'], 'name' => ['string', true, 'Item name'],
            'unit' => ['string', false, 'Unit code of the UOM master'], 'category' => ['string', false, 'Category name or path'], 'kind' => ['string', false, 'BARANG, JASA or LIQUID'],
            'is_active' => ['boolean', false, 'Active']]],
        'customers' => ['Customers', [
            'external_id' => ['string', false, 'Id in the other system (default: the code or name)'], 'code' => ['string', false, 'Customer code'], 'name' => ['string', true, 'Customer name'],
            'tax_no' => ['string', false, 'NPWP'], 'address' => ['string', false, 'Address'], 'phone' => ['string', false, 'Phone'], 'email' => ['string', false, 'Email'], 'is_active' => ['boolean', false, 'Active']]],
        'vendors' => ['Vendors', [
            'external_id' => ['string', false, 'Id in the other system (default: the code or name)'], 'code' => ['string', false, 'Vendor code'], 'name' => ['string', true, 'Vendor name'],
            'address' => ['string', false, 'Address'], 'phone' => ['string', false, 'Phone'], 'email' => ['string', false, 'Email'], 'is_active' => ['boolean', false, 'Active']]],
        // not a master: where the DMS says a delivery is, shown on its Sales Order (DeliveryTracking)
        'deliveries' => ['Deliveries of sales orders (DMS)', [
            'order_number' => ['string', true, 'Number of the STOCKWISE sales order; other deliveries are passed over'], 'status' => ['string', true, 'Status in the DMS; the usual words are understood, others need Translate codes'],
            'delivery_number' => ['string', false, 'Number of the delivery in the DMS'], 'status_label' => ['string', false, 'Status as shown on the order (default: the status as the DMS writes it)'],
            'happened_at' => ['datetime', false, 'When the status changed (default: when it was read)'], 'driver' => ['string', false, 'Driver'], 'vehicle' => ['string', false, 'Vehicle or plate number'],
            'delivery_order' => ['string', false, 'STOCKWISE delivery order it carries'], 'received_by' => ['string', false, 'Who received the goods'], 'note' => ['string', false, 'Remarks, or why it failed']]],
    ];

    /**
     * @param  string  $rule  who wins when STOCKWISE's record was changed since the last synchronization
     * @return string CREATED / UPDATED / SKIPPED / CONFLICT
     *
     * @throws ValidationException when the record cannot be taken
     */
    public function write(Integration $integration, string $entity, array $record, string $rule = 'EXTERNAL_WINS', bool $force = false): string
    {
        if ($entity === 'deliveries') {
            return app(DeliveryTracking::class)->pulled($integration, $record) ? self::UPDATED : self::SKIPPED;
        }
        $external = trim((string) ($record['external_id'] ?? $record['code'] ?? $record['name'] ?? ''));
        if ($external === '') {
            throw ValidationException::withMessages(['external_id' => 'The record has no id, code or name.']);
        }
        $external = mb_strlen($external) > 190 ? hash('sha256', $external) : $external;
        unset($record['external_id']);
        ksort($record);
        $hash = hash('sha256', (string) json_encode($record));

        // two syncs (or a webhook) with the same record at once: one after the other
        return Cache::lock("integration:write:{$entity}:".md5(mb_strtolower((string) ($record['code'] ?? $record['name'] ?? $external))), 30)->block(10, fn () => DB::transaction(function () use ($integration, $entity, $record, $rule, $force, $external, $hash) {
            $link = IntegrationRecordLink::firstOrNew(['integration_id' => $integration->id, 'direction' => 'IN', 'entity' => $entity, 'external_id' => $external]);
            $model = $link->local_id ? $this->query($entity)->find($link->local_id) : null;
            if ($link->exists && $model && $link->content_hash === $hash && ! $force) {
                return self::SKIPPED;
            }
            $known = $model !== null;
            $model ??= $this->match($entity, $record);
            if ($model && ! $force) {
                // a record met for the first time was entered here by hand: it counts as changed here
                $changedHere = ! $known || ($link->synced_at && $model->updated_at && $model->updated_at->gt($link->synced_at->copy()->addSeconds(2)));
                $differs = $this->fill($entity, $model, $record)->isDirty();
                $model->refresh();
                if ($differs && $changedHere && $rule === 'MANUAL') {
                    return self::CONFLICT;
                }
                if (! $differs || ($changedHere && $rule === 'STOCKWISE_WINS')) {
                    $this->remember($link, $model, $hash);

                    return self::SKIPPED;
                }
            }
            $new = $model === null;
            $model = $this->fill($entity, $model ?? $this->blank($entity), $record);
            $model->save();
            if ($new && $model instanceof Item && $model->product_kind !== 'JASA' && ($wh = Warehouse::query()->orderBy('id')->value('id'))) {
                // as in the product master: a new item starts with a known stock of 0
                app(StockLedgerService::class)->openingBalance($model->id, $wh, 0, $integration->service_user_id);
            }
            $this->remember($link, $model, $hash);

            return $new ? self::CREATED : self::UPDATED;
        }));
    }

    /** STOCKWISE's record stays as it is until the other system sends something new. */
    public function keepOurs(Integration $integration, string $entity, array $record): void
    {
        $this->write($integration, $entity, $record, 'STOCKWISE_WINS');
    }

    private function remember(IntegrationRecordLink $link, Model $model, string $hash): void
    {
        $link->fill(['local_id' => (string) $model->getKey(), 'content_hash' => $hash, 'synced_at' => now()])->save();
    }

    private function query(string $entity)
    {
        return match ($entity) {
            'items' => Item::query(), 'customers' => Customer::query(), 'vendors' => Vendor::query(),
        };
    }

    private function blank(string $entity): Model
    {
        return match ($entity) {
            'items' => new Item(['source' => 'MANUAL', 'is_active' => true]), 'customers' => new Customer(['is_active' => true]), 'vendors' => new Vendor(['is_active' => true]),
        };
    }

    private function match(string $entity, array $r): ?Model
    {
        if ($entity === 'items' && filled($r['code'] ?? null) && Item::onlyTrashed()->where('code', $r['code'])->exists()) {
            throw ValidationException::withMessages(['code' => "Item {$r['code']} was deleted in STOCKWISE."]);
        }
        if (filled($r['code'] ?? null) && ($m = $this->query($entity)->where('code', $r['code'])->first())) {
            return $m;
        }
        if ($entity === 'items' || ! filled($r['name'] ?? null)) {
            return null;
        }
        $same = $this->query($entity)->whereRaw('LOWER(name) = ?', [mb_strtolower(trim((string) $r['name']))])->limit(2)->get();
        if ($same->count() > 1) {
            throw ValidationException::withMessages(['name' => "\"{$r['name']}\" is in STOCKWISE more than once; give them a code first."]);
        }

        return $same->first();
    }

    private function fill(string $entity, Model $m, array $r): Model
    {
        $rules = ['name' => [$m->exists ? 'sometimes' : 'required', 'required', 'string', 'max:'.($entity === 'items' ? 400 : 200)], 'code' => [$entity === 'items' && ! $m->exists ? 'required' : 'nullable', 'string', 'max:'.($entity === 'items' ? 40 : 30)], 'is_active' => ['nullable', 'boolean']];
        if ($entity === 'items') {
            $rules += ['unit' => ['nullable', 'string', 'max:20'], 'category' => ['nullable', 'string', 'max:600'], 'kind' => ['nullable', Rule::in(['BARANG', 'JASA', 'LIQUID'])]];
        } else {
            $rules += ['address' => ['nullable', 'string', 'max:255'], 'phone' => ['nullable', 'string', 'max:40'], 'email' => ['nullable', 'email', 'max:120'], 'tax_no' => ['nullable', 'string', 'max:40']];
        }
        $v = Validator::make($r, $rules)->validate();
        if (array_key_exists('is_active', $v) && $v['is_active'] === null) {
            unset($v['is_active']);
        }
        if ($entity !== 'items') {
            if (! filled($v['code'] ?? null)) {
                unset($v['code']);
            }
            if ($entity === 'vendors') {
                unset($v['tax_no']);
            }

            $m->fill($v);
            if ($entity === 'customers' && $m->exists && $m->isDirty('address') && CustomerAddress::ready()) {
                // the text is all that came: the columns of the old address would write it back
                $m->fill(array_fill_keys(CustomerAddress::COLUMNS, null));
            }

            return $m;
        }
        /** @var Item $m */
        if ($m->exists && isset($v['code']) && $v['code'] !== $m->code) {
            throw ValidationException::withMessages(['code' => "The code of {$m->code} cannot become {$v['code']}: documents refer to it."]);
        }
        $values = array_intersect_key($v, ['code' => 1, 'is_active' => 1]);
        if (isset($v['name'])) {
            $values['description'] = $v['name'];
        }
        if (isset($v['kind'])) {
            $values['product_kind'] = $v['kind'];
        }
        if (filled($v['category'] ?? null)) {
            $found = Category::where('path', $v['category'])->orWhere('name', $v['category'])->orderByRaw('CASE WHEN path = ? THEN 0 ELSE 1 END', [$v['category']])->limit(2)->get();
            if ($found->isEmpty() || ($found->count() > 1 && $found[0]->path !== $v['category'])) {
                throw ValidationException::withMessages(['category' => $found->isEmpty() ? "Category \"{$v['category']}\" is not in STOCKWISE." : "Category \"{$v['category']}\" exists more than once; send its path."]);
            }
            $values['category_id'] = $found[0]->id;
        }
        if (filled($v['unit'] ?? null) && ($values['product_kind'] ?? $m->product_kind) !== 'JASA') {
            $unit = Unit::whereRaw('LOWER(code) = ?', [mb_strtolower($v['unit'])])->first();
            if (! $unit) {
                throw ValidationException::withMessages(['unit' => "Unit \"{$v['unit']}\" is not in the UOM master."]);
            }
            if ($m->exists && $m->unit_id && (int) $m->unit_id !== (int) $unit->id) {
                throw ValidationException::withMessages(['unit' => "The unit of {$m->code} cannot change to {$unit->code}: its stock is counted in it."]);
            }
            if ((int) $m->unit_id !== (int) $unit->id && ! app(CategoryUomRules::class)->allows($values['category_id'] ?? $m->category_id, $m->accurate_category_induk, (int) $unit->id)) {
                throw ValidationException::withMessages(['unit' => "Unit {$unit->code} is not allowed for this category (UOM master)."]);
            }
            $values['unit_id'] = $unit->id;
        }

        return $m->fill($values);
    }
}
