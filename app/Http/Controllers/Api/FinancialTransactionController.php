<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\FinancialCategory;
use App\Models\FinancialTransaction;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;




class FinancialTransactionController extends Controller
{

    private const DEFAULT_EXPENSE_CATEGORIES = [
        'اجاره',
        'حقوق و دستمزد',
        'بیمه و مالیات کارکنان',
        'قبض',
        'تعمیر و نگهداری تجهیزات',
        'تبلیغات و بازاریابی',
        'مالیات و عوارض',
    ];

    public function index(Request $request)
    {
        $query = FinancialTransaction::where('cafe_id', $request->user()->cafe_id)
            ->with('category');

        if ($request->filled('from')) $query->whereDate('occurred_at', '>=', $request->date('from'));
        if ($request->filled('to')) $query->whereDate('occurred_at', '<=', $request->date('to'));
        if ($request->filled('type')) $query->where('type', $request->string('type'));

        // فیلتر دسته با نام (نام دسته در هر کافه یکتا است)
        if ($request->filled('category')) {
            $name = $request->string('category')->toString();
            $query->whereHas('category', fn ($q) => $q->where('name', $name));
        }

        // id برای ترتیب پایدار تراکنش‌های هم‌تاریخ بین صفحه‌ها
        return $query->orderByDesc('occurred_at')->orderByDesc('id')->paginate(30);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['income', 'expense'])],
            'category_name' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'description' => ['nullable', 'string', 'max:500'],
            'occurred_at' => ['nullable', 'date'],
        ]);

        $data['category_name'] = trim(preg_replace('/\s+/u', ' ', str_replace(['ي', 'ك'], ['ی', 'ک'], $data['category_name'])));
 
        if ($data['category_name'] === '') {
            return response()->json([
                'message' => 'نام دسته‌بندی الزامی است.',
                'errors' => ['category_name' => ['نام دسته‌بندی الزامی است.']],
            ], 422);
        }

        $cafeId = $request->user()->cafe_id;

        $category = FinancialCategory::firstOrCreate(
            ['cafe_id' => $cafeId, 'type' => $data['type'], 'name' => $data['category_name']],
            ['is_system' => false]
        );

        $tx = FinancialTransaction::create([
            'cafe_id' => $cafeId,
            'category_id' => $category->id,
            'type' => $data['type'],
            'amount' => $data['amount'],
            'description' => $data['description'] ?? null,
            'source_type' => 'manual',
            'occurred_at' => $data['occurred_at'] ?? now()->toDateString(),
            'created_by' => $request->user()->id,
        ]);

        return response()->json($tx->load('category'), 201);
    }

        public function categories(Request $request)
    {
        $type = $request->validate([
            'type' => ['required', Rule::in(['income', 'expense'])],
        ])['type'];
 
        $defaults = $type === 'expense' ? self::DEFAULT_EXPENSE_CATEGORIES : [];
 
        // دسته‌های سیستمی (خرید انبار، فروش، بازگشت وجه…) خودکارند و قابل انتخاب نیستند
        $custom = FinancialCategory::where('cafe_id', $request->user()->cafe_id)
            ->where('type', $type)
            ->where('is_system', false)
            ->orderBy('name')
            ->pluck('name')
            ->all();
 
        return response()->json([
            'defaults' => $defaults,
            'custom' => array_values(array_diff($custom, $defaults)),
        ]);
    }
 

    public function destroy(Request $request, FinancialTransaction $financialTransaction)
    {
        if ($financialTransaction->cafe_id !== $request->user()->cafe_id) {
            abort(404);
        }
        if ($financialTransaction->source_type !== 'manual') {
            return response()->json(['message' => 'این تراکنش به‌صورت خودکار ثبت شده و قابل حذف نیست.'], 422);
        }

        $financialTransaction->delete();
        return response()->json(null, 204);
    }

    public function details(Request $request, FinancialTransaction $financialTransaction)
        {
            if ($financialTransaction->cafe_id !== $request->user()->cafe_id) {
                abort(404);
            }

            $financialTransaction->load('category');

            $payload = [
                'id' => $financialTransaction->id,
                'type' => $financialTransaction->type,
                'amount' => $financialTransaction->amount,
                'category' => $financialTransaction->category->name,
                'source_type' => $financialTransaction->source_type,
                'description' => $financialTransaction->description,
                'occurred_at' => $financialTransaction->occurred_at,
                'created_at' => $financialTransaction->created_at,
            ];

            switch ($financialTransaction->source_type) {
                case 'payment':
                    $payment = \App\Models\Payment::with('order.items.product')->find($financialTransaction->source_id);
                    if ($payment && $payment->order) {
                        $payload['order'] = [
                            'id' => $payment->order->id,
                            'channel' => $payment->order->channel,
                            'method' => $payment->method,
                            'items' => $payment->order->items->map(fn ($item) => [
                                'product_name' => $item->product->name ?? '(محصول حذف‌شده)',
                                'quantity' => $item->quantity,
                                'unit_price' => $item->unit_price,
                            ]),
                        ];
                    }
                    break;

                case 'inventory_transaction':
                    $tx = \App\Models\InventoryTransaction::with('item')->find($financialTransaction->source_id);
                    if ($tx) {
                        $payload['inventory'] = [
                            'item_name' => $tx->item->name ?? '(کالای حذف‌شده)',
                            'quantity' => $tx->quantity,
                            'unit_cost' => $tx->unit_cost,
                            'supplier' => $tx->supplier,
                            'reference_number' => $tx->reference_number,
                        ];
                    }
                    break;

                case 'manual':
                    // چیزی بیشتر از description و occurred_at که از قبل توی payload هست نیاز نیست
                    break;

                // subscription_transaction و contribution سطح پلتفرمن (cafe_id=null)
                // و اصلاً به این endpoint (که فقط برای کافه‌هاست) نمی‌رسن.
            }

            return response()->json($payload);
        }


    /**
     * سری روزانه‌ی درآمد و هزینه برای نمودارها. گروه‌بندی هفته/ماه شمسی در فرانت انجام می‌شود.
     * inventory = هزینه‌ی خرید انبار (ثبت خودکار از فاکتور انبار).
     */
    public function series(Request $request)
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        if (\Illuminate\Support\Carbon::parse($data['from'])->diffInDays($data['to']) > 800) {
            return response()->json(['message' => 'بازه‌ی نمودار حداکثر ۸۰۰ روز است.'], 422);
        }

        $rows = FinancialTransaction::where('cafe_id', $request->user()->cafe_id)
            ->whereBetween('occurred_at', [$data['from'], $data['to']])
            ->selectRaw("DATE(occurred_at) as d,
                SUM(CASE WHEN type = 'income' THEN amount ELSE 0 END) as income,
                SUM(CASE WHEN type = 'expense' THEN amount ELSE 0 END) as expense,
                SUM(CASE WHEN type = 'expense' AND source_type = 'inventory_transaction' THEN amount ELSE 0 END) as inventory")
            ->groupBy('d')
            ->orderBy('d')
            ->get()
            ->map(fn ($r) => [
                'd' => (string) $r->d,
                'income' => (float) $r->income,
                'expense' => (float) $r->expense,
                'inventory' => (float) $r->inventory,
            ]);

        return response()->json(['from' => $data['from'], 'to' => $data['to'], 'rows' => $rows]);
    }

    /** همه‌ی دسته‌های این کافه (حتی سیستمی) برای فیلتر فهرست تراکنش‌ها */
    public function allCategories(Request $request)
    {
        return FinancialCategory::where('cafe_id', $request->user()->cafe_id)
            ->orderBy('type')
            ->orderBy('name')
            ->get(['name', 'type']);
    }


    public function summary(Request $request)
    {
        $data = $request->validate([
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);
    
        $cafeId = $request->user()->cafe_id;
        $base = FinancialTransaction::where('financial_transactions.cafe_id', $cafeId)
            ->whereBetween('financial_transactions.occurred_at', [$data['from'], $data['to']]);
    
        $totalIncome = (clone $base)->where('type', 'income')->sum('amount');
        $totalExpense = (clone $base)->where('type', 'expense')->sum('amount');
    
        $byCategory = (clone $base)
            ->join('financial_categories', 'financial_categories.id', '=', 'financial_transactions.category_id')
            ->selectRaw('financial_categories.name, financial_transactions.type, SUM(financial_transactions.amount) as total')
            ->groupBy('financial_categories.name', 'financial_transactions.type')
            ->get();
    
        return response()->json([
            'from' => $data['from'],
            'to' => $data['to'],
            'total_income' => (float) $totalIncome,
            'total_expense' => (float) $totalExpense,
            'net_profit' => (float) $totalIncome - (float) $totalExpense,
            'by_category' => $byCategory,
        ]);
    }
}