<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cafes', function (Blueprint $table) {
            // روش قیمت‌گذاری یکسان برای همه‌ی محصولات کافه؛ مالک انتخاب می‌کند
            // margin: مقدار = درصد حاشیه‌ی سود، markup: مقدار = ضریب روی بها
            $table->enum('pricing_method', ['margin', 'markup'])->nullable()->after('tax_rate');
            $table->decimal('pricing_value', 8, 3)->nullable()->after('pricing_method');
        });
    }

    public function down(): void
    {
        Schema::table('cafes', function (Blueprint $table) {
            $table->dropColumn(['pricing_method', 'pricing_value']);
        });
    }
};
