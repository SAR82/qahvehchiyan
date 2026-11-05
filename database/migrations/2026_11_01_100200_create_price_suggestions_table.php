<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('price_suggestions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('cafe_id')->constrained('cafes')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();

            // چه چیزی پیشنهاد را ساخت: ثبت خرید انبار یا تغییر تنظیمات قیمت‌گذاری
            $table->enum('source', ['purchase', 'settings']);
            $table->foreignId('inventory_transaction_id')->nullable()
                  ->constrained('inventory_transactions')->nullOnDelete();

            $table->decimal('current_price', 12, 2);
            $table->decimal('suggested_price', 12, 2);
            $table->decimal('cost', 16, 4);                 // بهای مواد رسپی در لحظه‌ی محاسبه
            $table->enum('method', ['margin', 'markup']);
            $table->decimal('method_value', 8, 3);

            $table->enum('status', ['pending', 'applied', 'rejected', 'superseded'])->default('pending');
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['cafe_id', 'status']);
            $table->index(['product_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('price_suggestions');
    }
};
