<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->string('dispatch_mode', 40)->nullable()->after('dispatched_at');
            $table->string('dispatch_reference', 120)->nullable()->after('dispatch_mode');
            $table->string('dispatch_contact', 100)->nullable()->after('dispatch_reference');
            $table->string('dispatch_eta', 200)->nullable()->after('dispatch_contact');
            $table->string('dispatch_photo', 255)->nullable()->after('dispatch_eta');
            $table->timestamp('refunded_at')->nullable()->after('cancelled_at');
            $table->string('refund_reason', 500)->nullable()->after('refunded_at');
        });

        Schema::table('order_messages', function (Blueprint $table): void {
            $table->string('attachment_path', 255)->nullable()->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('order_messages', function (Blueprint $table): void {
            $table->dropColumn('attachment_path');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn([
                'dispatch_mode',
                'dispatch_reference',
                'dispatch_contact',
                'dispatch_eta',
                'dispatch_photo',
                'refunded_at',
                'refund_reason',
            ]);
        });
    }
};
