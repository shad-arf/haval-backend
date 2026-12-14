<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('product_overrides', function (Blueprint $table) {
            $table->decimal('dealer_profit_percentage', 7, 2)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('product_overrides', function (Blueprint $table) {
            $table->dropColumn('dealer_profit_percentage');
        });
    }
};
