<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feeds', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('identifier')->unique();
            $table->string('token', 64)->unique();
            $table->string('format', 16)->default('xml');
            $table->boolean('is_active')->default(true);
            $table->json('settings')->nullable();
            $table->json('filters')->nullable();
            $table->json('mapping')->nullable();
            $table->unsignedInteger('interval_minutes')->nullable();
            $table->timestamp('next_run_at')->nullable()->index();
            $table->unsignedBigInteger('config_version')->default(1);
            $table->string('status', 24)->default('never_generated');
            $table->uuid('run_id')->nullable();
            $table->timestamp('run_expires_at')->nullable();
            $table->string('file_path')->nullable();
            $table->char('checksum', 64)->nullable();
            $table->unsignedBigInteger('item_count')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->timestamp('last_success_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('feeds');
    }
};
