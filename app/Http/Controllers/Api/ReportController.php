<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Models\InventoryTransaction;

class ReportController extends Controller
{
    /**
     * ۱. گزارش فروش در بازه‌ی تاریخی
     */
    public function sales(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());

        $orders = Order::where('status', 'paid')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->get();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'total_orders' => $orders->count(),
            'total_revenue' => $orders->sum('total_amount'),
            'average_order_value' => $orders->count() > 0
                ? round($orders->avg('total_amount'), 2)
                : 0,
        ]);
    }

    /**
     * ۲. پرفروش‌ترین محصولات
     */ 
    public function topProducts(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $limit = $request->query('limit', 10);
        $cafeId = $request->user()->cafe_id;

        $items = OrderItem::query()
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->where('orders.cafe_id', $cafeId)
            ->where('orders.status', 'paid')
            ->whereDate('orders.created_at', '>=', $from)
            ->whereDate('orders.created_at', '<=', $to)
            ->select(
                'products.id',
                'products.name',
                DB::raw('SUM(order_items.quantity) as total_quantity'),
                DB::raw('SUM(order_items.quantity * order_items.unit_price) as total_revenue')
            )
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('total_quantity')
            ->limit($limit)
            ->get();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'products' => $items,
        ]);
    }

    /**
 * سود ناخالص فروش (تخمینی): فروش خالص هر محصول منهای بهای مواد رسپی
 * بهای هر ماده = میانگین موزون خریدهای آن تا پایان بازه
 */
    public function grossProfit(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $cafeId = $request->user()->cafe_id;

// ۱) قیمت آخرین خرید هر ماده تا پایان بازه (متغیر برای سازگاری با بقیه‌ی کد همان $avgCost مانده)
    $avgCost = InventoryTransaction::query()
        ->join('inventory_items', 'inventory_items.id', '=', 'inventory_transactions.item_id')
        ->where('inventory_items.cafe_id', $cafeId)
        ->where('inventory_transactions.type', 'purchase')
        ->whereNotNull('inventory_transactions.unit_cost')
        ->where('inventory_transactions.quantity', '>', 0)
        ->whereDate('inventory_transactions.created_at', '<=', $to)
        ->orderBy('inventory_transactions.created_at')
        ->orderBy('inventory_transactions.id')
        ->get(['inventory_transactions.item_id', 'inventory_transactions.unit_cost'])
        ->groupBy('item_id')
        ->map(fn ($rows) => (float) $rows->last()->unit_cost);

        // ۲) رسپی محصولات این کافه
        $recipes = DB::table('product_ingredients')
            ->join('products', 'products.id', '=', 'product_ingredients.product_id')
            ->where('products.cafe_id', $cafeId)
            ->select('product_ingredients.product_id', 'product_ingredients.ingredient_id', 'product_ingredients.quantity_required')
            ->get()
            ->groupBy('product_id');

        // ۳) سفارش‌های پرداخت‌شده‌ی بازه (همان شرط گزارش فروش)
        $orders = Order::query()
            ->where('cafe_id', $cafeId)
            ->where('status', 'paid')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->with('items.product')
            ->get();

        $unitCostCache = []; // product_id => ['cost' => float|null, 'reason' => string|null]
        $stats = [];
        $mismatched = 0;

        foreach ($orders as $order) {
            $discount = (float) $order->discount_percentage;
            $taxRate = (float) $order->tax_percentage;
            $discountedSum = 0.0;
            $taxableSum = 0.0;

            foreach ($order->items as $item) {
                $product = $item->product;
                if (! $product) {
                    continue;
                }

                $gross = (float) $item->quantity * (float) $item->unit_price;
                $net = $product->is_discountable ? $gross * (1 - $discount / 100) : $gross;

                $discountedSum += $net;
                if (! $product->is_tax_exempt) {
                    $taxableSum += $net;
                }

                if (! array_key_exists($product->id, $unitCostCache)) {
                    $unitCostCache[$product->id] = $this->recipeUnitCost($recipes->get($product->id), $avgCost);
                }

                $stats[$product->id] ??= ['id' => $product->id, 'name' => $product->name, 'quantity' => 0, 'revenue' => 0.0];
                $stats[$product->id]['quantity'] += (int) $item->quantity;
                $stats[$product->id]['revenue'] += $net;
            }

            // بررسی هم‌خوانی فرض تخفیف/مالیات با مبلغ واقعی ثبت‌شده
            $expected = $discountedSum + $taxableSum * $taxRate / 100;
            if (abs($expected - (float) $order->total_amount) > 1) {
                $mismatched++;
            }
        }

        $products = [];
        $unknown = [];
        $totRevenue = 0.0;
        $totCost = 0.0;

        foreach ($stats as $id => $row) {
            $uc = $unitCostCache[$id];

            if ($uc['cost'] === null) {
                $unknown[] = [
                    'id' => $row['id'], 'name' => $row['name'], 'quantity' => $row['quantity'],
                    'revenue' => round($row['revenue'], 2), 'reason' => $uc['reason'],
                ];
                continue;
            }

            $cost = $uc['cost'] * $row['quantity'];
            $profit = $row['revenue'] - $cost;
            $totRevenue += $row['revenue'];
            $totCost += $cost;

            $products[] = [
                'id' => $row['id'], 'name' => $row['name'], 'quantity' => $row['quantity'],
                'revenue' => round($row['revenue'], 2), 'unit_cost' => round($uc['cost'], 2),
                'cost' => round($cost, 2), 'profit' => round($profit, 2),
                'margin_percent' => $row['revenue'] > 0 ? round($profit / $row['revenue'] * 100, 1) : 0,
            ];
        }

        usort($products, fn ($a, $b) => $b['profit'] <=> $a['profit']);

        return response()->json([
            'from' => $from,
            'to' => $to,
            'totals' => [
                'revenue' => round($totRevenue, 2),
                'cost' => round($totCost, 2),
                'profit' => round($totRevenue - $totCost, 2),
                'margin_percent' => $totRevenue > 0 ? round(($totRevenue - $totCost) / $totRevenue * 100, 1) : 0,
            ],
            'products' => $products,
            'unknown_products' => $unknown,
            'check' => ['orders' => $orders->count(), 'mismatched_orders' => $mismatched],
        ]);
    }

    /** بهای مواد یک واحد محصول؛ اگر رسپی یا قیمت خرید یکی از مواد نباشد null */
    private function recipeUnitCost($ingredients, $avgCost): array
    {
        if (! $ingredients || $ingredients->isEmpty()) {
            return ['cost' => null, 'reason' => 'no_recipe'];
        }

        $sum = 0.0;
        foreach ($ingredients as $ing) {
            if (! isset($avgCost[$ing->ingredient_id])) {
                return ['cost' => null, 'reason' => 'no_purchase'];
            }
            $sum += (float) $ing->quantity_required * (float) $avgCost[$ing->ingredient_id];
        }

        return ['cost' => $sum, 'reason' => null];
    }

    /**
     * ۳. فروش به تفکیک روش پرداخت
     */
    public function paymentMethods(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $cafeId = $request->user()->cafe_id;

        $result = Payment::query()
            ->join('orders', 'orders.id', '=', 'payments.order_id')
            ->where('orders.cafe_id', $cafeId)
            ->where('payments.status', 'success')
            ->whereDate('payments.created_at', '>=', $from)
            ->whereDate('payments.created_at', '<=', $to)
            ->select('payments.method', DB::raw('COUNT(*) as count'), DB::raw('SUM(payments.amount) as total'))
            ->groupBy('payments.method')
            ->get();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'by_method' => $result,
        ]);
    }

    /**
     * ۴. گزارش لغو سفارش‌ها
     */
    public function cancellations(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());

        $cancelledBefore = Order::where('status', 'cancelled_before_payment')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->count();

        $cancelledAfter = Order::where('status', 'cancelled_after_payment')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->count();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'cancelled_before_payment' => $cancelledBefore,
            'cancelled_after_payment' => $cancelledAfter,
            'total_cancelled' => $cancelledBefore + $cancelledAfter,
        ]);
    }

    /**
     * ۵. وضعیت انبار (کالاهای کم‌موجودی)
     */
    public function lowStock(Request $request)
    {
        $items = InventoryItem::whereColumn('current_stock', '<=', 'low_stock_threshold')
            ->orderBy('current_stock')
            ->get();

        return response()->json([
            'items' => $items,
        ]);
    }


    /**
 * ۶. لیست سفارش‌ها با فیلتر میز/بازه‌ی تاریخی
 */
    public function orders(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());

        $query = Order::whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->with('items.product', 'creator:id,name,phone', 'orderType', 'table');

        if ($request->filled('table_id')) {
            $query->where('table_id', $request->query('table_id'));
        }

        $orders = $query->latest()->get();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'total_orders' => $orders->count(),
            'total_revenue' => $orders->where('status', 'paid')->sum('total_amount'),
            'orders' => $orders,
        ]);
    }


        /**
     * ۷. گزارش پرداخت‌ها به تفکیک روش
     */
    public function paymentsByMethod(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());
        $cafeId = $request->user()->cafe_id;

        $payments = Payment::where('status', 'success')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to)
            ->whereHas('order', fn ($q) => $q->where('cafe_id', $cafeId))
            ->get();

        $methodLabels = [
            'cash' => 'نقدی',
            'manual_card_reader' => 'کارت‌خوان',
            'online_gateway' => 'درگاه آنلاین',
        ];

        $byMethod = $payments->groupBy('method')->map(function ($group, $method) use ($methodLabels) {
            return [
                'method' => $method,
                'label' => $methodLabels[$method] ?? $method,
                'total' => $group->sum('amount'),
                'count' => $group->count(),
            ];
        })->values();

        return response()->json([
            'from' => $from,
            'to' => $to,
            'total' => $payments->sum('amount'),
            'by_method' => $byMethod,
        ]);
    }

    /**
     * ساعت‌های شلوغ و روزهای هفته؛ تعداد سفارش‌های پرداخت‌شده در بازه.
     * weekday: ۰ = شنبه ... ۶ = جمعه
     */
    public function busyHours(Request $request)
    {
        $from = $request->query('from', now()->startOfMonth()->toDateString());
        $to = $request->query('to', now()->toDateString());

        $base = Order::where('status', 'paid')
            ->whereDate('created_at', '>=', $from)
            ->whereDate('created_at', '<=', $to);

        $hours = (clone $base)
            ->selectRaw('HOUR(created_at) as hour, COUNT(*) as orders')
            ->groupBy('hour')
            ->pluck('orders', 'hour');

        // DAYOFWEEK در MySQL: ۱ = یکشنبه ... ۷ = شنبه
        $days = (clone $base)
            ->selectRaw('DAYOFWEEK(created_at) as dow, COUNT(*) as orders')
            ->groupBy('dow')
            ->pluck('orders', 'dow');

        $weekdays = [];
        foreach ([7, 1, 2, 3, 4, 5, 6] as $i => $dow) {
            $weekdays[] = ['weekday' => $i, 'orders' => (int) ($days[$dow] ?? 0)];
        }

        $hourRows = [];
        for ($h = 0; $h < 24; $h++) {
            $hourRows[] = ['hour' => $h, 'orders' => (int) ($hours[$h] ?? 0)];
        }

        return response()->json([
            'from' => $from,
            'to' => $to,
            'hours' => $hourRows,
            'weekdays' => $weekdays,
        ]);
    }
}