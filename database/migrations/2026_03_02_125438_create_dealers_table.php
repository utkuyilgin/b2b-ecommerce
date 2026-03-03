<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dealers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('tax_number', 20)->unique();
            $table->decimal('credit_limit', 15, 2)->default(0);
            $table->decimal('used_credit', 15, 2)->default(0);
            $table->enum('price_group', ['standard', 'premium', 'vip'])->default('standard');
            $table->enum('status', ['active', 'suspended', 'pending'])->default('pending');
            $table->timestamps();

            $table->index('status');
            $table->index('price_group');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dealers');
    }
};
