<?php

namespace App\Http\Requests\Item;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateItemRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** a service has no unit: it is never counted in stock (goods turned into a service keep theirs while stock is recorded) */
    protected function prepareForValidation(): void
    {
        $item = $this->route('item');
        if ($this->input('product_kind', $item->product_kind) === 'JASA' && ! \Illuminate\Support\Facades\DB::table('inventory')->where('item_id', $item->id)->where('actual_qty', '!=', 0)->exists()) {
            $this->merge(['unit_id' => null]);
        }
    }

    public function rules(): array
    {
        $id = $this->route('item')->id;

        return [
            'code' => ['sometimes', 'string', 'max:40', Rule::unique('items', 'code')->ignore($id)],
            'description' => ['sometimes', 'string', 'max:400'],
            'category_id' => ['sometimes', 'nullable', 'integer', Rule::exists('categories', 'id')],
            'unit_id' => ['sometimes', 'nullable', 'integer', Rule::exists('units', 'id'), // UOM: one its category allows (Master UOM › Parent Category; none set: the fixed list ItemOptions::UOM).
                // An existing item is only checked when its unit or category changes.
                \App\Services\Uom\CategoryUomRules::itemUnitRule($this, $this->route('item'))],
            'item_type' => ['sometimes', Rule::in(['CONSUMABLE', 'SERIALIZED', 'ASSET_PART', 'TYRE', 'MANUFACTURED'])],
            'product_kind' => ['sometimes', Rule::in(['BARANG', 'JASA', 'LIQUID'])],
            'needs_blueprint' => ['sometimes', 'boolean'],
            'lead_time_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:3650'],
            'default_warehouse_id' => ['sometimes', 'nullable', 'integer', Rule::exists('warehouses', 'id')],
            'default_location_id' => ['sometimes', 'nullable', 'integer', Rule::exists('warehouse_locations', 'id')],
            'blueprint_img_path' => ['sometimes', 'nullable', 'string', 'max:255'],
            'blueprint_3d_ref' => ['sometimes', 'nullable', 'string', 'max:60'],
            'is_active' => ['sometimes', 'boolean'],
        ] + \App\Support\ItemOptions::rules($this->route('item'));
    }
}
