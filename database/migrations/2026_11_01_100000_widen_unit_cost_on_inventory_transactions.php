<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * قیمت هر واحد خرید باید دقیق‌تر از دو رقم اعشار ذخیره شود؛
     * وگرنه برای کالاهای ارزان و پرمقدار (مثلاً تومان بر گرم) بهای رسپی و قیمت پیشنهادی کج می‌شود.
     */
    public function up(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->decimal('unit_cost', 16, 6)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('inventory_transactions', function (Blueprint $table) {
            $table->decimal('unit_cost', 12, 2)->nullable()->change();
        });
    }
};
