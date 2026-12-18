<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Koreksi RI: a receipt line's quantity changed or the line cancelled (quantity 0), never at once — asked by the
 * warehouse (ri.correct), applied only when somebody else approves it (ri.correct_approve). App\Services\RiCorrectionService.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'ri.correct' => ['Ajukan koreksi / pembatalan RI', ['super_admin', 'admin_gudang']],
        'ri.correct_approve' => ['Setujui koreksi / pembatalan RI (bukan ajuan sendiri)', ['super_admin', 'manager', 'direktur']],
    ];

    public function up(): void
    {
        Schema::create('ri_corrections', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ri_id')->constrained('ri')->cascadeOnDelete();
            $t->string('no_ri', 60)->nullable()->index();
            $t->decimal('old_qty', 18, 2);
            $t->decimal('new_qty', 18, 2);
            $t->decimal('old_stock_qty', 18, 2)->nullable();
            $t->decimal('new_stock_qty', 18, 2)->nullable();
            $t->text('serials_remove')->nullable();
            $t->text('serials_add')->nullable();
            $t->string('reason', 500);
            $t->string('status', 12)->default('PENDING')->index();
            $t->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('decided_at')->nullable();
            $t->string('decision_note', 500)->nullable();
            $t->timestamps();
        });

        $now = now();
        foreach (self::PERMISSIONS as $slug => [$name, $roles]) {
            $id = DB::table('permissions')->where('slug', $slug)->value('id')
                ?? DB::table('permissions')->insertGetId(['slug' => $slug, 'name' => $name, 'group' => 'ri', 'created_at' => $now, 'updated_at' => $now]);
            foreach (DB::table('roles')->whereIn('slug', $roles)->pluck('id') as $roleId) {
                if (! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $id])->exists()) {
                    DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $id]);
                }
            }
        }
    }

    public function down(): void
    {
        $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
        DB::table('permissions')->whereIn('id', $ids)->delete();
        Schema::dropIfExists('ri_corrections');
    }
};
