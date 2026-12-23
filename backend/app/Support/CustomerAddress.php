<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * The address of a customer (or of one of its locations) by column. Documents keep reading `address`, the whole
 * address as one text: it is written here from the columns.
 */
class CustomerAddress
{
    public const COLUMNS = ['country', 'province', 'city', 'street', 'postal_code'];

    /** Until migration 2026_12_22_110000 has run an address is one text only. */
    public static function ready(): bool
    {
        return SchemaCache::hasColumn('customers', 'postal_code') && SchemaCache::hasColumn('customer_locations', 'postal_code');
    }

    /** The rules of the columns: the first four go together, the postal code is optional. */
    public static function rules(string $prefix = ''): array
    {
        $rules = [];
        foreach (['country' => 80, 'province' => 100, 'city' => 100, 'street' => 255] as $column => $max) {
            $others = array_map(fn ($c) => $prefix.$c, array_diff(['country', 'province', 'city', 'street'], [$column]));
            $rules[$prefix.$column] = ['nullable', 'required_with:'.implode(',', $others), 'string', "max:{$max}"];
        }

        return $rules + [$prefix.'postal_code' => ['nullable', 'string', 'max:20']];
    }

    /** What is saved: the columns, with `address` written from them once they are filled in. */
    public static function fill(array $data, string $key = 'address'): array
    {
        $sent = array_intersect_key($data, array_flip(self::COLUMNS));
        if (! self::ready()) {
            abort_if(array_filter($sent) !== [], 422, 'Alamat per kolom belum bisa disimpan: migrasi database belum dijalankan.');

            return array_diff_key($data, array_flip([...self::COLUMNS, 'contact_person', 'email', 'address_active', 'terms_conditions']));
        }
        if (filled($data['street'] ?? null)) {
            $area = trim(($data['province'] ?? '').' '.($data['postal_code'] ?? ''));
            $data['address'] = implode(', ', array_filter([trim($data['street']), trim($data['city'] ?? ''), $area, trim($data['country'] ?? '')]));
            if (mb_strlen($data['address']) > 255) {
                throw ValidationException::withMessages([$key => 'Alamat lengkap terlalu panjang (maksimal 255 karakter): singkat nama jalannya.']);
            }
        }

        return $data;
    }
}
