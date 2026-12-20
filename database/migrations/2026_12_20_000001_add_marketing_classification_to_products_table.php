<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->string('partnership_level', 2)->nullable();
            $table->string('margin_level', 2)->nullable();
            $table->string('liquidity_level', 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->dropColumn(['partnership_level', 'margin_level', 'liquidity_level']);
        });
    }
};
