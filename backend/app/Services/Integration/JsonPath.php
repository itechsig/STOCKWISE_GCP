<?php

namespace App\Services\Integration;

/**
 * Finds a value in decoded JSON: `data.items[0].code`, `$.data.items`, and `lines[*].sku` for a list of all.
 * A field whose name has a dot is written in quotes: `data["a.b"]`.
 */
final class JsonPath
{
    public static function get(mixed $data, ?string $path): mixed
    {
        return self::walk($data, self::parts((string) $path));
    }

    public static function valid(string $path): bool
    {
        return preg_match('/^\$?(\.?[^.\[\]"\']+|\[(\d+|\*|"[^"]*"|\'[^\']*\')\])*$/', $path) === 1;
    }

    /** Puts a value at a dotted path of a new document: `customer.name`. */
    public static function set(array &$data, string $path, mixed $value): void
    {
        $at = &$data;
        foreach (self::parts($path) as $p) {
            if (! is_array($at)) {
                $at = [];
            }
            $at = &$at[ctype_digit($p) ? (int) $p : $p];
        }
        $at = $value;
    }

    /** @return list<string> every path of a sample record, for the mapping screen */
    public static function paths(mixed $data, string $prefix = '', int $depth = 0): array
    {
        if (! is_array($data) || $depth > 5) {
            return $prefix === '' ? [] : [$prefix];
        }
        $out = [];
        $list = array_is_list($data) && $data !== [];
        foreach ($list ? ['*' => $data[0]] : $data as $k => $v) {
            $name = $list ? "{$prefix}[*]" : (preg_match('/[.\[\]]/', (string) $k) ? "{$prefix}[\"{$k}\"]" : ($prefix === '' ? (string) $k : "{$prefix}.{$k}"));
            array_push($out, ...self::paths($v, $name, $depth + 1));
        }

        return $out === [] && $prefix !== '' ? [$prefix] : array_slice($out, 0, 300);
    }

    /** @return list<string> */
    private static function parts(string $path): array
    {
        preg_match_all('/\[(\d+|\*)\]|\["([^"]*)"\]|\[\'([^\']*)\'\]|([^.\[\]]+)/', preg_replace('/^\$\.?/', '', trim($path)) ?? '', $m, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);

        return array_map(fn ($x) => (string) ($x[1] ?? $x[2] ?? $x[3] ?? $x[4]), $m);
    }

    private static function walk(mixed $data, array $parts): mixed
    {
        foreach ($parts as $i => $p) {
            if ($p === '*') {
                return is_array($data) ? array_map(fn ($v) => self::walk($v, array_slice($parts, $i + 1)), array_values($data)) : null;
            }
            if (! is_array($data) || ! array_key_exists($p, $data)) {
                return null;
            }
            $data = $data[$p];
        }

        return $data;
    }
}
