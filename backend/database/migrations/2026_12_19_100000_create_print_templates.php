<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Desain Cetakan (print designs, like Accurate's): a design per document type, made by the Super Admin, who decides
 * which roles print with it. Permission print_template.manage (Super Admin has every permission).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('print_templates')) {
            Schema::create('print_templates', function (Blueprint $t) {
                $t->id();
                $t->string('name', 120);
                $t->string('doc_type', 20)->index();
                $t->json('layout');
                $t->boolean('is_default')->default(false);
                $t->boolean('is_active')->default(true);
                $t->json('roles')->nullable(); // role slugs that may print with it; null = everyone who sees the document
                $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('permissions')) {
            $id = DB::table('permissions')->where('slug', 'print_template.manage')->value('id')
                ?? DB::table('permissions')->insertGetId(['slug' => 'print_template.manage', 'name' => 'Kelola desain cetakan', 'group' => 'system', 'created_at' => now(), 'updated_at' => now()]);
            foreach (DB::table('roles')->where('slug', 'super_admin')->pluck('id') as $roleId) {
                if (! DB::table('permission_role')->where(['role_id' => $roleId, 'permission_id' => $id])->exists()) {
                    DB::table('permission_role')->insert(['role_id' => $roleId, 'permission_id' => $id]);
                }
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('print_templates');
        if (Schema::hasTable('permissions')) {
            $id = DB::table('permissions')->where('slug', 'print_template.manage')->value('id');
            if ($id) {
                DB::table('permission_role')->where('permission_id', $id)->delete();
                DB::table('permissions')->where('id', $id)->delete();
            }
        }
    }
};
