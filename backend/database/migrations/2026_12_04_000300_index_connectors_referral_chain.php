<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Composite index for "children of X filtered by status" and monthly growth queries. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('connectors', function (Blueprint $table): void {
            $table->index(['referred_by_connector_id', 'status'], 'connectors_parent_status_index');
            $table->index(['referred_by_connector_id', 'joined_at'], 'connectors_parent_joined_index');
        });
    }

    public function down(): void
    {
        // MySQL/MariaDB let the referral foreign key rely on a composite index,
        // so make sure it has its own before dropping them.
        if (! Schema::hasIndex('connectors', 'connectors_referred_by_index')) {
            Schema::table('connectors', fn (Blueprint $table) => $table->index('referred_by_connector_id', 'connectors_referred_by_index'));
        }

        Schema::table('connectors', function (Blueprint $table): void {
            $table->dropIndex('connectors_parent_status_index');
            $table->dropIndex('connectors_parent_joined_index');
        });
    }
};
