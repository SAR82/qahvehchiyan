<?php

namespace App\Services;

use App\Models\Cafe;
use App\Models\PriceSuggestion;
use App\Models\Product;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;

/**
 * قیمت پیشنهادی محصولات بر اساس بهای مواد رسپی.
 *
 * بهای هر ماده = قیمت واحدِ «آخرین» تراکنش خریدِ دارای قیمت (بدون هیچ محدودیت تاریخی).
 * روش قیمت‌گذاری یکی است و برای کل کافه تعریف می‌شود:
 *   margin: قیمت = بها ÷ (۱ − درصد/۱۰۰)
 *   markup: قیمت = بها × ضریب
 * قیمت به نزدیک‌ترین ROUND_STEP گرد می‌شود و فقط اگر دست‌کم THRESHOLD_PERCENT درصد
 * با قیمت فعلی فرق داشته باشد (افزایش یا کاهش) پیشنهاد ساخته می‌شود.
 */
class PriceSuggestionService
{
    public const ROUND_STEP = 5000;
    public const THRESHOLD_PERCENT = 5.0;

    /** بعد از ثبت یک خرید: فقط محصولاتی که آن کالا در رسپی‌شان هست. */
    public function forPurchase(Cafe $cafe, int $inventoryItemId, ?int $transactionId = null): EloquentCollection
    {
        $productIds = DB::table('product_ingredients')
            ->join('products', 'products.id', '=', 'product_ingredients.product_id')
            ->where('products.cafe_id', $cafe->id)
            ->where('product_ingredients.ingredient_id', $inventoryItemId)
            ->pluck('product_ingredients.product_id')
            ->unique()
            ->all();

        return $this->generate($cafe, $productIds, 'purchase', $transactionId);
    }

    /** بعد از تغییر روش یا مقدار قیمت‌گذاری: همه‌ی محصولات کافه. */
    public function forCafe(Cafe $cafe): EloquentCollection
    {
        return DB::transaction(function () use ($cafe) {
            // پیشنهادهای قبلی بر پایه‌ی روش قدیمی‌اند و دیگر معتبر نیستند
            PriceSuggestion::withoutGlobalScopes()
                ->where('cafe_id', $cafe->id)
                ->where('status', 'pending')
                ->update(['status' => 'superseded']);

            $productIds = Product::withoutGlobalScopes()
                ->where('cafe_id', $cafe->id)
                ->pluck('id')
                ->all();

            return $this->generate($cafe, $productIds, 'settings', null);
        });
    }

    public static function price(float $cost, string $method, float $value): float
    {
        return $method === 'margin'
            ? $cost / (1 - $value / 100)
            : $cost * $value;
    }

    public static function roundPrice(float $price): float
    {
        // کمتر از یک گام نمی‌شود (قیمت صفر بی‌معناست)
        return max((float) self::ROUND_STEP, round($price / self::ROUND_STEP) * self::ROUND_STEP);
    }

    protected function generate(Cafe $cafe, array $productIds, string $source, ?int $transactionId): EloquentCollection
    {
        $created = new EloquentCollection();

        if (! $cafe->pricing_method || $cafe->pricing_value === null || empty($productIds)) {
            return $created;
        }

        $method = $cafe->pricing_method;
        $value = (float) $cafe->pricing_value;

        $products = Product::withoutGlobalScopes()
            ->where('cafe_id', $cafe->id)
            ->where('is_active', true)
            ->whereIn('id', $productIds)
            ->get();

        if ($products->isEmpty()) {
            return $created;
        }

        $recipes = DB::table('product_ingredients')
            ->whereIn('product_id', $products->pluck('id'))
            ->get()
            ->groupBy('product_id');

        $costs = $this->latestPurchaseCosts($recipes->flatten(1)->pluck('ingredient_id')->unique()->all());

        DB::transaction(function () use ($products, $recipes, $costs, $cafe, $method, $value, $source, $transactionId, $created) {
            foreach ($products as $product) {
                $recipe = $recipes->get($product->id);
                $cost = $this->recipeCost($recipe, $costs);

                // بدون رسپی یا وقتی خرید یکی از مواد هنوز ثبت نشده، بهای محصول معلوم نیست
                if ($cost === null) {
                    continue;
                }

                // پیشنهاد در انتظار قبلیِ همین محصول با محاسبه‌ی تازه جایگزین می‌شود
                PriceSuggestion::withoutGlobalScopes()
                    ->where('product_id', $product->id)
                    ->where('status', 'pending')
                    ->update(['status' => 'superseded']);

                $current = (float) $product->price;
                $suggested = self::roundPrice(self::price($cost, $method, $value));

                if (! $this->isSignificant($current, $suggested)) {
                    continue;
                }

                $created->push(PriceSuggestion::create([
                    'cafe_id' => $cafe->id,
                    'product_id' => $product->id,
                    'source' => $source,
                    'inventory_transaction_id' => $transactionId,
                    'current_price' => $current,
                    'suggested_price' => $suggested,
                    'cost' => round($cost, 4),
                    'method' => $method,
                    'method_value' => $value,
                    'status' => 'pending',
                ]));
            }
        });

        return $created->load('product:id,name');
    }

    protected function isSignificant(float $current, float $suggested): bool
    {
        if ($suggested === $current) {
            return false;
        }

        if ($current <= 0) {
            return true;
        }

        return abs($suggested - $current) / $current * 100 >= self::THRESHOLD_PERCENT;
    }

    /** بهای مواد یک واحد محصول؛ اگر رسپی یا قیمت خرید یکی از مواد نباشد null. */
    protected function recipeCost($recipe, array $costs): ?float
    {
        if (! $recipe || $recipe->isEmpty()) {
            return null;
        }

        $sum = 0.0;
        foreach ($recipe as $row) {
            if (! isset($costs[$row->ingredient_id])) {
                return null;
            }
            $sum += (float) $row->quantity_required * (float) $costs[$row->ingredient_id];
        }

        return $sum;
    }

    /**
     * قیمت واحد آخرین خرید هر کالا؛ [item_id => unit_cost].
     * «آخرین» یعنی بزرگ‌ترین id، بدون توجه به تاریخ.
     */
    protected function latestPurchaseCosts(array $itemIds): array
    {
        if (empty($itemIds)) {
            return [];
        }

        $latestIds = DB::table('inventory_transactions')
            ->selectRaw('MAX(id)')
            ->whereIn('item_id', $itemIds)
            ->where('type', 'purchase')
            ->where('quantity', '>', 0)
            ->where('unit_cost', '>', 0)
            ->groupBy('item_id');

        return DB::table('inventory_transactions')
            ->whereIn('id', $latestIds)
            ->pluck('unit_cost', 'item_id')
            ->all();
    }
}
