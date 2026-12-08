<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\QueryException;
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
        // MySQL/MariaDB cannot roll back DDL, so a run that stops half way
        // leaves some of this in place. Add only what is still missing.
        $columns = [
            'network_depth' => fn (Blueprint $table) => $table->unsignedInteger('network_depth')->default(0)->after('referred_by_connector_id'),
            'network_size' => fn (Blueprint $table) => $table->unsignedInteger('network_size')->default(0)->after('network_depth'),
            'designation_level' => fn (Blueprint $table) => $table->unsignedTinyInteger('designation_level')->default(1)->after('network_size'),
            'promoted_at' => fn (Blueprint $table) => $table->timestamp('promoted_at')->nullable()->after('designation_level'),
        ];

        foreach ($columns as $column => $add) {
            if (! Schema::hasColumn('connectors', $column)) {
                Schema::table('connectors', $add);
            }
        }

        if (! Schema::hasIndex('connectors', ['designation_level'])) {
            Schema::table('connectors', fn (Blueprint $table) => $table->index('designation_level'));
        }

        // A connector can never be its own parent. The Connector model enforces
        // this everywhere; the database CHECK is an extra guard where allowed.
        // SQLite cannot add one to an existing table, and newer MariaDB refuses
        // it on a column whose foreign key is ON DELETE SET NULL (error 1901).
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            try {
                DB::statement(
                    'ALTER TABLE connectors ADD CONSTRAINT connectors_no_self_referral CHECK (referred_by_connector_id IS NULL OR referred_by_connector_id <> user_id)'
                );
            } catch (QueryException $e) {
                logger()->warning('Self-referral CHECK not supported by this database server; relying on the model guard.', ['error' => $e->getMessage()]);
            }
        }
    }

    public function down(): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            try {
                DB::statement('ALTER TABLE connectors DROP CONSTRAINT connectors_no_self_referral');
            } catch (QueryException) {
                // Never created on this server.
            }
        }

        Schema::table('connectors', function (Blueprint $table): void {
            $table->dropIndex(['designation_level']);
            $table->dropColumn(['network_depth', 'network_size', 'designation_level', 'promoted_at']);
        });
    }
};
