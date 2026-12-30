<?php

namespace App\Services\Integration;

/**
 * What one integration may see and do, made from its stored rights:
 *   items.read, read:customers       one kind of data (read:… where an older right opens several kinds)
 *   requests.create, …               what it may write
 *   price:purchase_orders            the prices in one kind of data
 *   only:sales_orders.prepared       not every record: only those of ApiCatalog::LIMITS
 *   hide:customers.phone             one field it does not get; hide:sales_orders.items.unit is one of the lines
 * The older, wider rights (partners.read, prices.read, …) keep opening all they stood for.
 */
final class Access
{
    /** @var array<string, true>|null null = everything */
    private ?array $rights;

    /** @param  iterable<string>|null  $rights  as stored; null = everything (the documentation for ourselves) */
    public function __construct(?iterable $rights)
    {
        $this->rights = $rights === null ? null : array_fill_keys(self::expand($rights), true);
    }

    public function can(string $right): bool
    {
        return $this->rights === null || isset($this->rights[$right]) || (isset(self::wide()[$right]) && ! array_diff(self::wide()[$right], array_keys($this->rights)));
    }

    /** Does it get only a part of the records (ApiCatalog::LIMITS)? */
    public function limited(string $entity): bool
    {
        return isset(ApiCatalog::LIMITS[$entity], $this->rights[ApiCatalog::LIMITS[$entity][0]]);
    }

    /** @return list<string> the fields it does not get; items.price is one of every line */
    public function without(string $entity): array
    {
        if ($this->rights === null) {
            return [];
        }
        $prices = $this->can("price:{$entity}");
        $out = $left = [];
        foreach (self::fields($entity) as $f) {
            $list = strstr($f['path'], '.', true);
            if (isset($this->rights["hide:{$entity}.{$f['path']}"]) || ($f['price'] && ! $prices)) {
                $out[] = $f['path'];
                $list && $left[$list] ??= false;
            } elseif ($list) {
                $left[$list] = true;
            }
        }

        // nothing left but the line numbers: no lines at all
        return [...$out, ...array_keys(array_filter($left, fn ($some) => ! $some))];
    }

    /** One record, or the payload of an event, without what it may not see. */
    public function trim(string $entity, array $record): array
    {
        foreach ($this->without($entity) as $path) {
            [$name, $field] = explode('.', $path, 2) + [1 => null];
            if ($field === null) {
                unset($record[$name]);
            } elseif (is_array($record[$name] ?? null)) {
                foreach ($record[$name] as $i => $line) {
                    unset($record[$name][$i][$field]);
                }
            }
        }

        return $record;
    }

    /** @return list<string> the wide rights written out */
    public static function expand(iterable $rights): array
    {
        $out = [];
        foreach ($rights as $r) {
            foreach (self::wide()[$r] ?? [$r] as $x) {
                $out[$x] = true;
            }
        }

        return array_keys($out);
    }

    /** @return array<string, list<string>> a wide right => the narrow ones it stands for */
    private static function wide(): array
    {
        static $wide = null;
        if ($wide === null) {
            foreach (array_keys(DataReader::ENTITIES) as $e) {
                $all[DataReader::right($e)][] = "read:{$e}";
            }
            $wide = array_filter($all, fn ($x) => count($x) > 1) + ['prices.read' => array_map(fn ($e) => "price:{$e}", array_keys(DataReader::MONEY))];
        }

        return $wide;
    }

    /** The right that opens one kind of data. */
    public static function reading(string $entity): string
    {
        $right = DataReader::right($entity);

        return isset(self::wide()[$right]) ? "read:{$entity}" : $right;
    }

    /** @return list<array{path: string, type: string, price: bool}> the fields that can be left out; the one that names a record always goes along */
    public static function fields(string $entity): array
    {
        [, $key, $fields] = DataReader::ENTITIES[$entity];
        [$head, $line] = DataReader::MONEY[$entity] ?? [[], []];
        $out = [];
        foreach ($fields as $name => $type) {
            if (is_array($type)) {
                foreach ($type as $n => $t) {
                    $n === 'line' || $out[] = ['path' => "{$name}.{$n}", 'type' => is_array($t) ? 'json' : $t, 'price' => $name === 'items' && in_array($n, $line, true)];
                }
            } elseif ($name !== $key) {
                $out[] = ['path' => $name, 'type' => $type, 'price' => in_array($name, $head, true)];
            }
        }

        return $out;
    }

    /** @return array<string, true> every right that can be stored */
    public static function known(): array
    {
        static $known = null;
        if ($known === null) {
            $known = array_fill_keys([...array_keys(ApiCatalog::SCOPES), ...array_merge(...array_values(self::wide())), ...array_column(ApiCatalog::LIMITS, 0)], true);
            foreach (array_keys(DataReader::ENTITIES) as $e) {
                foreach (self::fields($e) as $f) {
                    $known["hide:{$e}.{$f['path']}"] = true;
                }
            }
        }

        return $known;
    }

    /** What the screen offers: per module its kinds of data with their fields, and what may be written. */
    public static function choices(): array
    {
        return collect(ApiCatalog::GROUPS)->map(fn ($rights, $label) => [
            'label' => $label,
            'data' => collect($rights)->flatMap(fn ($r) => array_keys(array_filter(DataReader::ENTITIES, fn ($e) => DataReader::right($e) === $r, ARRAY_FILTER_USE_KEY)))
                ->map(fn ($e) => ['key' => $e, 'label' => DataReader::ENTITIES[$e][0], 'scope' => self::reading($e), 'names' => DataReader::ENTITIES[$e][1], 'fields' => self::fields($e),
                    'limit' => isset(ApiCatalog::LIMITS[$e]) ? ['scope' => ApiCatalog::LIMITS[$e][0], 'label' => ApiCatalog::LIMITS[$e][1]] : null])->values(),
            'actions' => collect($rights)->reject(fn ($r) => str_ends_with($r, '.read'))->map(fn ($r) => ['scope' => $r, 'label' => ApiCatalog::SCOPES[$r]])->values(),
        ])->values()->all();
    }
}
