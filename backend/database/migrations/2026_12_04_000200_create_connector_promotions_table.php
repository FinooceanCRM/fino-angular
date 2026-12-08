<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Promotion history. The unique (connector_id, new_level) key is what makes
 * promotions idempotent: a connector can reach a level only once, so a
 * concurrent or repeated recalculation can never record (or notify) twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('connector_promotions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('connector_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedTinyInteger('previous_level');
            $table->unsignedTinyInteger('new_level');
            $table->foreignId('triggered_by_connector_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('promoted_at');
            $table->timestamps();

            $table->unique(['connector_id', 'new_level']);
            $table->index('promoted_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connector_promotions');
    }
};
