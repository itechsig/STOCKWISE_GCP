<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The API's employees now carry their education and phone numbers. Who could already read the employees was given access
 * without them: that stays so until the administrator ticks these fields.
 */
return new class extends Migration
{
    private const FIELDS = ['hide:employees.education', 'hide:employees.phone', 'hide:employees.office_phone'];

    public function up(): void
    {
        if (! Schema::hasTable('integration_scopes')) {
            return;
        }
        $ids = DB::table('integration_scopes')->whereIn('scope', ['organization.read', 'read:employees'])->distinct()->pluck('integration_id');
        foreach ($ids as $id) {
            foreach (self::FIELDS as $scope) {
                if (! DB::table('integration_scopes')->where(['integration_id' => $id, 'scope' => $scope])->exists()) {
                    DB::table('integration_scopes')->insert(['integration_id' => $id, 'scope' => $scope]);
                }
            }
        }
    }

    /** nothing is given away on the way back */
    public function down(): void {}
};
