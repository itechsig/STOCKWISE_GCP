<?php

namespace App\Services\Integration;

use App\Models\Integration\ApiLog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Writes the API log and the daily usage. Never breaks the request it describes. */
class ApiLogger
{
    /** @param  array<string, mixed>  $row */
    public static function write(array $row): ?ApiLog
    {
        try {
            // a failed insert inside a transaction must not take the caller's work with it
            return DB::transaction(function () use ($row) {
                $log = ApiLog::create([
                    'request_id' => $row['request_id'] ?? (string) Str::uuid(),
                    'created_at' => now(),
                    'error' => isset($row['error']) ? mb_substr(Redactor::text((string) $row['error']), 0, 500) : null,
                    'path' => Redactor::url((string) ($row['path'] ?? '')),
                    'request_body' => Redactor::body($row['request_body'] ?? null),
                    'response_body' => Redactor::body($row['response_body'] ?? null),
                ] + $row);
                $usage = ['date' => now('Asia/Jakarta')->toDateString(), 'integration_id' => (int) ($row['integration_id'] ?? 0),
                    'direction' => $row['direction'], 'endpoint' => mb_substr((string) ($row['endpoint'] ?? '-') ?: '-', 0, 60)];
                DB::table('api_usage_daily')->insertOrIgnore($usage);
                DB::table('api_usage_daily')->where($usage)->incrementEach([
                    'requests' => 1, 'failed' => empty($row['ok']) ? 1 : 0, 'duration_ms' => (int) ($row['duration_ms'] ?? 0),
                ]);

                return $log;
            });
        } catch (\Throwable $e) {
            Log::warning('api log not written: '.Redactor::text($e->getMessage()));

            return null;
        }
    }
}
