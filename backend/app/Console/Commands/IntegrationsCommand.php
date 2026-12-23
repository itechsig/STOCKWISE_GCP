<?php

namespace App\Console\Commands;

use App\Services\Integration\Integrations;
use App\Services\Integration\Worker;
use Illuminate\Console\Command;

class IntegrationsCommand extends Command
{
    protected $signature = 'stockwise:integrations {--seconds=50 : how long one start may work} {--loop : keep running (a server with a process manager)}';

    protected $description = 'API & Integration: send webhooks and run due synchronizations (start it every minute)';

    public function handle(Worker $worker): int
    {
        if (! Integrations::ready()) {
            $this->warn('Tabel API & Integration belum ada (migration belum dijalankan).');

            return self::SUCCESS;
        }
        do {
            $done = $worker->run(max(5, min(3000, (int) $this->option('seconds'))));
            $this->line($done === null ? 'Worker lain sedang berjalan.' : "event {$done['events']}, webhook {$done['deliveries']}, sinkronisasi {$done['syncs']}");
            if ($this->option('loop')) {
                sleep(5);
            }
        } while ($this->option('loop'));

        return self::SUCCESS;
    }
}
