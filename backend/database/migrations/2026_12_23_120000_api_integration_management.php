<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * API & Integration Management (docs/api-integration-plan.md): only new tables and four permissions, given to
 * the Super Admin. No existing table changes.
 */
return new class extends Migration
{
    private const PERMISSIONS = [
        'integration.view' => 'API & Integration: lihat dashboard, integrasi & dokumentasi API',
        'integration.manage' => 'API & Integration: kelola integrasi, endpoint, mapping, webhook & sinkronisasi',
        'integration.credentials' => 'API & Integration: buat, rotasi & cabut API key, isi kredensial',
        'integration.logs' => 'API & Integration: lihat & export log API',
    ];

    private const TABLES = [
        'api_usage_daily', 'api_logs', 'integration_sync_errors', 'integration_sync_runs', 'integration_syncs',
        'webhook_receipts', 'webhook_deliveries', 'webhook_subscriptions', 'integration_events', 'integration_record_links',
        'integration_field_mappings', 'integration_mappings', 'integration_endpoints', 'api_idempotency_keys',
        'api_endpoint_settings', 'api_keys', 'integration_ip_rules', 'integration_scopes', 'integration_credentials', 'integrations',
    ];

    public function up(): void
    {
        Schema::create('integrations', function (Blueprint $t) {
            $t->id();
            $t->uuid()->unique();
            $t->string('name', 120);
            $t->string('system_name', 120)->nullable();
            $t->string('description', 500)->nullable();
            $t->string('connector', 40)->default('rest');
            $t->string('base_url', 500)->nullable();
            $t->string('status', 10)->default('DRAFT')->index(); // DRAFT / ACTIVE / INACTIVE
            $t->json('settings')->nullable(); // timeout, verify_ssl, rate_limit
            $t->foreignId('service_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('last_test_status', 10)->nullable(); // OK / FAILED
            $t->string('last_test_message', 500)->nullable();
            $t->timestamp('last_test_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('integration_credentials', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('auth_type', 20); // NONE / API_KEY / BEARER / BASIC / OAUTH2 / CUSTOM
            $t->text('secret')->nullable(); // encrypted; emptied when replaced
            $t->json('hint')->nullable(); // field => last characters
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });
        Schema::create('integration_scopes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('scope', 60);
            $t->unique(['integration_id', 'scope']);
        });
        Schema::create('integration_ip_rules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('cidr', 60);
            $t->string('action', 5)->default('ALLOW'); // ALLOW / DENY
            $t->string('note', 120)->nullable();
            $t->unique(['integration_id', 'cidr']);
        });
        Schema::create('api_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('name', 80);
            $t->string('prefix', 20)->unique();
            $t->string('key_hash', 64);
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->string('last_used_ip', 45)->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->foreignId('replaced_by_id')->nullable()->constrained('api_keys')->nullOnDelete();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('api_endpoint_settings', function (Blueprint $t) {
            $t->id();
            $t->string('endpoint', 60)->unique();
            $t->boolean('is_enabled')->default(true);
            $t->unsignedInteger('rate_limit')->nullable();
            $t->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });
        Schema::create('api_idempotency_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('idempotency_key', 120);
            $t->string('request_hash', 64);
            $t->unsignedSmallInteger('response_status')->nullable();
            $t->longText('response_body')->nullable();
            $t->timestamp('created_at');
            $t->timestamp('expires_at')->index();
            $t->unique(['integration_id', 'idempotency_key']);
        });
        Schema::create('integration_endpoints', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('method', 6)->default('GET');
            $t->string('path', 500);
            $t->json('headers')->nullable();
            $t->json('query')->nullable();
            $t->json('body')->nullable();
            $t->json('options')->nullable(); // timeout, retries, records_path, required_fields, pagination, since_param
            $t->timestamps();
            $t->unique(['integration_id', 'name']);
        });
        Schema::create('integration_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('direction', 3); // IN / OUT
            $t->string('entity', 40);
            $t->boolean('is_active')->default(true);
            $t->timestamps();
        });
        Schema::create('integration_field_mappings', function (Blueprint $t) {
            $t->id();
            $t->foreignId('mapping_id')->constrained('integration_mappings')->cascadeOnDelete();
            $t->string('source_path', 200)->nullable(); // empty = the static value
            $t->string('target_field', 120);
            $t->string('data_type', 12)->default('string');
            $t->json('transforms')->nullable(); // [{fn, …}] from the fixed list of MappingEngine
            $t->text('static_value')->nullable();
            $t->text('default_value')->nullable();
            $t->boolean('is_required')->default(false);
            $t->json('condition')->nullable(); // {path, op, value}
            $t->unsignedSmallInteger('sort')->default(0);
            $t->unique(['mapping_id', 'target_field']);
        });
        Schema::create('integration_record_links', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('direction', 3);
            $t->string('entity', 40);
            $t->string('external_id', 190);
            $t->string('local_id', 190)->nullable();
            $t->string('content_hash', 64)->nullable();
            $t->timestamp('synced_at')->nullable();
            $t->timestamps();
            $t->unique(['integration_id', 'direction', 'entity', 'external_id'], 'integration_record_links_unique');
        });
        Schema::create('integration_events', function (Blueprint $t) {
            $t->id();
            $t->uuid()->unique();
            $t->string('type', 60);
            $t->string('subject', 120)->nullable();
            $t->json('payload');
            $t->timestamp('occurred_at');
            $t->timestamp('dispatched_at')->nullable()->index();
            $t->index(['type', 'occurred_at']);
        });
        Schema::create('webhook_subscriptions', function (Blueprint $t) {
            $t->id();
            $t->uuid()->unique();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('direction', 3); // OUT (STOCKWISE sends) / IN (STOCKWISE receives)
            $t->string('name', 120);
            $t->json('events')->nullable(); // OUT: event types
            $t->string('url', 500)->nullable();
            $t->text('secret'); // encrypted
            $t->json('options')->nullable(); // IN: scheme, signature_header, event_id_path, required_fields, records_path
            $t->foreignId('mapping_id')->nullable()->constrained('integration_mappings')->nullOnDelete();
            $t->boolean('is_active')->default(false);
            $t->timestamps();
        });
        Schema::create('webhook_deliveries', function (Blueprint $t) {
            $t->id();
            $t->foreignId('subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            $t->foreignId('event_id')->constrained('integration_events')->cascadeOnDelete();
            $t->string('status', 10)->default('PENDING'); // PENDING / SENDING / DELIVERED / FAILED
            $t->unsignedSmallInteger('attempts')->default(0);
            $t->timestamp('next_attempt_at')->nullable();
            $t->unsignedSmallInteger('response_status')->nullable();
            $t->string('error', 500)->nullable();
            $t->timestamp('delivered_at')->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'event_id']);
            $t->index(['status', 'next_attempt_at']);
        });
        Schema::create('webhook_receipts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('subscription_id')->constrained('webhook_subscriptions')->cascadeOnDelete();
            $t->string('external_event_id', 190);
            $t->json('payload'); // secrets redacted
            $t->string('status', 10); // RECEIVED / PROCESSED / FAILED
            $t->string('error', 500)->nullable();
            $t->timestamps();
            $t->unique(['subscription_id', 'external_event_id']);
        });
        Schema::create('integration_syncs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('integration_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->foreignId('endpoint_id')->constrained('integration_endpoints')->cascadeOnDelete();
            $t->foreignId('mapping_id')->constrained('integration_mappings')->cascadeOnDelete();
            $t->string('mode', 12)->default('INCREMENTAL'); // FULL / INCREMENTAL
            $t->unsignedInteger('every_minutes')->nullable(); // empty = not on a schedule
            $t->json('events')->nullable(); // OUT: also runs after these events
            $t->unsignedSmallInteger('batch_size')->default(100);
            $t->unsignedSmallInteger('retry_minutes')->default(5);
            $t->string('conflict_rule', 16)->default('EXTERNAL_WINS'); // EXTERNAL_WINS / STOCKWISE_WINS / MANUAL
            $t->boolean('is_active')->default(false);
            $t->timestamp('cursor_at')->nullable(); // incremental: changes up to here are done
            $t->timestamp('last_run_at')->nullable();
            $t->timestamp('next_run_at')->nullable()->index();
            $t->timestamps();
        });
        Schema::create('integration_sync_runs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('sync_id')->constrained('integration_syncs')->cascadeOnDelete();
            $t->string('trigger', 10); // MANUAL / SCHEDULE / EVENT
            $t->string('mode', 12);
            $t->string('status', 10); // RUNNING / SUCCESS / PARTIAL / FAILED
            $t->unsignedInteger('page')->default(1);
            $t->string('cursor', 500)->nullable();
            $t->unsignedInteger('created')->default(0);
            $t->unsignedInteger('updated')->default(0);
            $t->unsignedInteger('skipped')->default(0);
            $t->unsignedInteger('conflicts')->default(0);
            $t->unsignedInteger('failed')->default(0);
            $t->string('message', 500)->nullable();
            $t->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('started_at');
            $t->timestamp('finished_at')->nullable();
            $t->timestamps();
            $t->index(['sync_id', 'started_at']);
        });
        Schema::create('integration_sync_errors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('run_id')->constrained('integration_sync_runs')->cascadeOnDelete();
            $t->string('kind', 10)->default('ERROR'); // ERROR / CONFLICT
            $t->string('external_id', 190)->nullable();
            $t->string('message', 500);
            $t->json('payload')->nullable(); // secrets redacted
            $t->timestamp('created_at');
        });
        Schema::create('api_logs', function (Blueprint $t) {
            $t->id();
            $t->uuid('request_id')->index();
            $t->foreignId('integration_id')->nullable()->constrained()->nullOnDelete();
            $t->string('direction', 3); // IN / OUT
            $t->string('kind', 10)->default('API'); // API / WEBHOOK / SYNC / TEST / TOKEN
            $t->string('method', 6);
            $t->string('endpoint', 60)->nullable();
            $t->string('path', 500);
            $t->unsignedSmallInteger('status')->nullable();
            $t->boolean('ok')->default(false);
            $t->unsignedInteger('duration_ms')->default(0);
            $t->string('ip', 45)->nullable();
            $t->unsignedInteger('request_size')->default(0);
            $t->unsignedInteger('response_size')->default(0);
            $t->unsignedSmallInteger('retry_count')->default(0);
            $t->string('error', 500)->nullable();
            $t->text('request_body')->nullable(); // secrets redacted, cut
            $t->text('response_body')->nullable();
            $t->foreignId('endpoint_id')->nullable()->constrained('integration_endpoints')->nullOnDelete();
            $t->foreignId('delivery_id')->nullable()->constrained('webhook_deliveries')->nullOnDelete();
            $t->timestamp('created_at')->index();
            $t->index(['integration_id', 'created_at']);
            $t->index(['ok', 'created_at']);
        });
        Schema::create('api_usage_daily', function (Blueprint $t) {
            $t->id();
            $t->date('date');
            $t->unsignedBigInteger('integration_id')->default(0); // 0 = unknown caller
            $t->string('direction', 3);
            $t->string('endpoint', 60);
            $t->unsignedInteger('requests')->default(0);
            $t->unsignedInteger('failed')->default(0);
            $t->unsignedBigInteger('duration_ms')->default(0);
            $t->unique(['date', 'integration_id', 'direction', 'endpoint'], 'api_usage_daily_unique');
        });
        $this->grant();
    }

    private function grant(): void
    {
        if (! Schema::hasTable('permissions')) {
            return;
        }
        $role = DB::table('roles')->where('slug', 'super_admin')->value('id');
        foreach (self::PERMISSIONS as $slug => $name) {
            $id = DB::table('permissions')->where('slug', $slug)->value('id')
                ?? DB::table('permissions')->insertGetId(['slug' => $slug, 'name' => $name, 'group' => 'integration', 'created_at' => now(), 'updated_at' => now()]);
            if ($role && ! DB::table('permission_role')->where(['role_id' => $role, 'permission_id' => $id])->exists()) {
                DB::table('permission_role')->insert(['role_id' => $role, 'permission_id' => $id]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('permissions')) {
            $ids = DB::table('permissions')->whereIn('slug', array_keys(self::PERMISSIONS))->pluck('id');
            DB::table('permission_role')->whereIn('permission_id', $ids)->delete();
            DB::table('permissions')->whereIn('id', $ids)->delete();
        }
    }
};
