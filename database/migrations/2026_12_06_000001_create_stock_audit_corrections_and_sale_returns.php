<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales', function (Blueprint $table) {
            $table->boolean('verified_without_tally')->default(false);
        });

        Schema::create('stock_audit_corrections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_audit_line_id')->unique()->constrained();
            $table->foreignId('packet_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->timestamp('created_at');
        });

        Schema::create('sale_returns', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_id')->constrained();
            $table->foreignId('packet_id')->constrained();
            $table->foreignId('location_id')->constrained();
            $table->foreignId('user_id')->constrained();
            $table->decimal('amount', 12, 2);
            $table->decimal('settlement_amount', 12, 2);
            $table->string('settlement', 10);
            $table->string('reason');
            $table->timestamp('created_at');
        });

        Schema::create('sale_return_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sale_return_id')->constrained();
            $table->foreignId('item_id')->constrained();
            $table->decimal('amount', 12, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
        Schema::dropIfExists('stock_audit_corrections');
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('verified_without_tally'));
    }
};
