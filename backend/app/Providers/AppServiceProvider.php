<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // PostgreSQL: `like` stays case-insensitive, as it was on MySQL (see CaseInsensitivePostgresGrammar)
        \Illuminate\Database\Connection::resolverFor('pgsql', fn ($pdo, $database, $prefix, $config) => new \App\Support\Database\PostgresConnection($pdo, $database, $prefix, $config));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // whereLoose / orWhereLoose: "O" finds "Ø", a normal space finds a no-break space.
        \App\Support\LooseSearch::register();
        // Audit Trail of the transaction documents (only watches signed-in users' changes, never the Accurate mirror)
        \App\Support\Documents\DocumentAudit::register();
        // API & Integration: events for webhooks and synchronizations (writes nothing while nobody listens)
        \App\Services\Integration\IntegrationEvents::register();
    }
}
