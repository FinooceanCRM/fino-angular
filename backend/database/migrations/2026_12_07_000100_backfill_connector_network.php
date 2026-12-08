<?php

use App\Services\ConnectorLeadershipService;
use Illuminate\Database\Migrations\Migration;

/**
 * Fills network depth, size and designation for connectors that existed before
 * the leadership network. Deploys only run `migrate`, so the backfill lives
 * here rather than relying on `php artisan connectors:rebuild-network` being
 * run by hand. Only derived columns change; no promotions or notifications
 * are created, and running it again changes nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ConnectorLeadershipService::class)->rebuildAll();
    }

    public function down(): void
    {
        // Derived values only; they are dropped with their columns.
    }
};
