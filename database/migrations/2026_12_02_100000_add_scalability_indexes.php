<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table): void {
            $table->index(['status', 'deleted_at', 'id'], 'products_status_deleted_id_idx');
            $table->index(['status', 'category'], 'products_status_category_idx');
        });

        Schema::table('quotations', function (Blueprint $table): void {
            $table->index(['status', 'valid_until'], 'quotations_status_valid_until_idx');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->index(['payment_status', 'paid_at'], 'orders_payment_paid_at_idx');
            $table->index(['payment_status', 'refunded_at'], 'orders_payment_refunded_at_idx');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_payment_paid_at_idx');
            $table->dropIndex('orders_payment_refunded_at_idx');
        });

        Schema::table('quotations', function (Blueprint $table): void {
            $table->dropIndex('quotations_status_valid_until_idx');
        });

        Schema::table('products', function (Blueprint $table): void {
            $table->dropIndex('products_status_deleted_id_idx');
            $table->dropIndex('products_status_category_idx');
        });
    }
};
