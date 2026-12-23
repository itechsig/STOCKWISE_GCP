<?php

namespace App\Services\Accounting;

use App\Support\Accounting\AccountRoles;
use Illuminate\Support\Facades\DB;

/**
 * The inventory, usage expense and cost of sales accounts of an item: its category's, else the nearest parent
 * category's, else the default of the role (AccountRoles).
 */
final class CategoryAccounts
{
    public const FIELDS = [
        AccountRoles::INVENTORY => 'inventory_account_id',
        AccountRoles::EXPENSE => 'expense_account_id',
        AccountRoles::COGS => 'cogs_account_id',
    ];

    /** @var array<int, array{parent:?int, accounts:array<string, ?int>}>|null */
    private static ?array $tree = null;

    /** @var array<int, ?int> item id => category id */
    private static array $itemCategory = [];

    public static function forItem(?int $itemId, string $role): ?int
    {
        if ($itemId && isset(self::FIELDS[$role])) {
            $cat = self::$itemCategory[$itemId] ??= DB::table('items')->where('id', $itemId)->value('category_id');
            if ($found = self::forCategory($cat ? (int) $cat : null, $role)) {
                return $found;
            }
        }

        return AccountRoles::id($role);
    }

    public static function forCategory(?int $categoryId, string $role): ?int
    {
        $tree = self::tree();
        $seen = [];
        while ($categoryId && isset($tree[$categoryId]) && ! isset($seen[$categoryId])) {
            $seen[$categoryId] = true;
            if ($id = $tree[$categoryId]['accounts'][$role] ?? null) {
                return $id;
            }
            $categoryId = $tree[$categoryId]['parent'];
        }

        return null;
    }

    /** @return array<int, array{parent:?int, accounts:array<string, ?int>}> */
    private static function tree(): array
    {
        if (self::$tree !== null) {
            return self::$tree;
        }
        $own = DB::table('acc_category_accounts')->get()->keyBy('category_id');
        $tree = [];
        foreach (DB::table('categories')->get(['id', 'parent_id']) as $c) {
            $row = $own[$c->id] ?? null;
            $accounts = [];
            foreach (self::FIELDS as $role => $field) {
                $accounts[$role] = $row && $row->{$field} ? (int) $row->{$field} : null;
            }
            $tree[(int) $c->id] = ['parent' => $c->parent_id ? (int) $c->parent_id : null, 'accounts' => $accounts];
        }

        return self::$tree = $tree;
    }

    public static function forget(): void
    {
        self::$tree = null;
        self::$itemCategory = [];
    }
}
