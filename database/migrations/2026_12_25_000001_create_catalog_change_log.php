<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('feeds', function (Blueprint $table): void {
            $table->string('format', 32)->default('xml')->change();
        });

        Schema::create('catalog_change_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->string('sku')->nullable();
            $table->unsignedTinyInteger('event_type');
            $table->json('changes');
            $table->json('changed_fields');
            $table->dateTime('created_at', 6);
            $table->index(['created_at', 'id']);
            $table->index(['product_id', 'id']);
        });

        Schema::create('catalog_change_log_state', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->dateTime('history_started_at', 6);
            $table->unsignedBigInteger('last_event_id')->nullable();
        });

        DB::table('catalog_change_log_state')->insert([
            'id' => 1,
            'history_started_at' => now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('catalog_change_log_state');
        Schema::dropIfExists('catalog_change_events');
    }
};
