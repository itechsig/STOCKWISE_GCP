<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The accounts of an item category: inventory, usage expense, cost of sales (empty: the parent's, then the defaults). */
class AccCategoryAccount extends Model
{
    protected $table = 'acc_category_accounts';

    protected $fillable = ['category_id', 'inventory_account_id', 'expense_account_id', 'cogs_account_id'];
}
