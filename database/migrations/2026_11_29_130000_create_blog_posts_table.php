<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blog_posts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('author_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title', 180);
            $table->string('slug', 190)->unique();
            $table->string('category', 40)->default('Fresh Catch');
            $table->string('status', 20)->default('Draft');
            $table->string('excerpt', 320)->nullable();
            $table->longText('body');
            $table->string('cover_image', 255)->default('/images/squid.jpg');
            $table->string('cover_image_alt', 255)->nullable();
            $table->json('gallery_images')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'published_at']);
            $table->index('category');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blog_posts');
    }
};
