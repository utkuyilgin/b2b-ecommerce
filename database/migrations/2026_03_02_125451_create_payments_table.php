<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->enum('gateway', ['iyzico', 'stripe', 'wire_transfer', 'mock']);
            $table->decimal('amount', 15, 4);
            $table->char('currency', 3)->default('TRY');
            $table->enum('status', ['pending','processing','succeeded','failed','refunded'])->default('pending');
            $table->string('gateway_ref', 255)->nullable();
            $table->text('failure_reason')->nullable();
            $table->string('correlation_id', 36)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->foreign('order_id')->references('id')->on('orders');
            $table->index(['order_id', 'status']);
            $table->index('correlation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};
