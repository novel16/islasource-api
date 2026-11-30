<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->unique()->constrained('orders')->cascadeOnDelete();
            $table->string('status', 20)->default('Pending');
            $table->unsignedTinyInteger('service_rating');
            $table->unsignedTinyInteger('packing_rating');
            $table->text('comment');
            $table->string('photo_path', 255)->nullable();
            $table->string('masked_author', 120);
            $table->text('admin_reply')->nullable();
            $table->timestamp('replied_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'published_at']);
        });

        Schema::create('order_review_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_review_id')->constrained('order_reviews')->cascadeOnDelete();
            $table->foreignId('quotation_item_id')->nullable()->constrained('quotation_items')->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('product_name', 160);
            $table->unsignedTinyInteger('rating');
            $table->timestamps();

            $table->index(['product_id', 'order_review_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_review_items');
        Schema::dropIfExists('order_reviews');
    }
};
