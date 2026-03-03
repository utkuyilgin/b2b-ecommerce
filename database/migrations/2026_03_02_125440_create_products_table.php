<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('category_id');
            $table->unsignedBigInteger('supplier_id');
            $table->string('sku', 100)->unique();
            $table->string('name');
            $table->text('description')->nullable();
            $table->decimal('base_price', 15, 4);
            $table->char('currency', 3)->default('TRY');
            $table->string('unit', 20)->default('piece');
            $table->unsignedInteger('min_quantity')->default(1);
            $table->enum('status', ['active', 'inactive', 'discontinued'])->default('active');
            $table->timestamps();
            $table->softDeletes();

            $table->foreign('category_id')->references('id')->on('categories');
            $table->foreign('supplier_id')->references('id')->on('users');
            $table->index(['category_id', 'status']);
            $table->index('supplier_id');
        });

        Schema::create('product_price_groups', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id');
            $table->enum('price_group', ['standard', 'premium', 'vip']);
            $table->decimal('price', 15, 4);

            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->unique(['product_id', 'price_group']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_price_groups');
        Schema::dropIfExists('products');
    }
};
