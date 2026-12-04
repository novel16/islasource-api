<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_payments', function (Blueprint $table): void {
            $table->string('reference_number', 80)->nullable()->index()->after('amount_centavos');
            $table->string('proof_path', 255)->nullable()->after('checkout_url');
            $table->string('proof_mime', 80)->nullable()->after('proof_path');
            $table->string('proof_original_name', 160)->nullable()->after('proof_mime');
            $table->timestamp('submitted_at')->nullable()->after('proof_original_name');
            $table->foreignId('reviewed_by')->nullable()->after('submitted_at')->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable()->after('reviewed_by');
            $table->string('rejection_reason', 500)->nullable()->after('failure_reason');
        });
    }

    public function down(): void
    {
        Schema::table('order_payments', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reviewed_by');
            $table->dropColumn([
                'reference_number',
                'proof_path',
                'proof_mime',
                'proof_original_name',
                'submitted_at',
                'reviewed_at',
                'rejection_reason',
            ]);
        });
    }
};
