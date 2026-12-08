<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Connector leadership network. The parent link already exists as
 * `referred_by_connector_id` (self-referencing via users.id), so it is reused
 * rather than duplicated as `parent_connector_id`. This adds the denormalised,
 * atomically-maintained leadership state: `network_depth` (generations below),
 * `network_size` (total descendants), `designation_level` (1..6) and
 * `promoted_at`. Purely additive: existing connectors default to an
 * independent level-1 connector and are backfilled by
 * `php artisan connectors:rebuild-network`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connectors', function (Blueprint $table): void {
            $table->unsignedInteger('network_depth')->default(0)->after('referred_by_connector_id');
            $table->unsignedInteger('network_size')->default(0)->after('network_depth');
            $table->unsignedTinyInteger('designation_level')->default(1)->after('network_size');
            $table->timestamp('promoted_at')->nullable()->after('designation_level');

            $table->index('designation_level');
        });

        // A connector can never be its own parent. SQLite cannot add a CHECK
        // to an existing table, so it relies on the service/model guard.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement(
                'ALTER TABLE connectors ADD CONSTRAINT connectors_no_self_referral CHECK (referred_by_connector_id IS NULL OR referred_by_connector_id <> user_id)'
            );
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            DB::statement('ALTER TABLE connectors DROP CONSTRAINT connectors_no_self_referral');
        }

        Schema::table('connectors', function (Blueprint $table): void {
            $table->dropIndex(['designation_level']);
            $table->dropColumn(['network_depth', 'network_size', 'designation_level', 'promoted_at']);
        });
    }
};
