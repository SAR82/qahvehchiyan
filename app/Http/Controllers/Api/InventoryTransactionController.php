<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\InventoryTransaction;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use App\Services\FinancialLedgerService;
use App\Services\LowStockNotifier;
use App\Services\PriceSuggestionService;

class InventoryTransactionController extends Controller
{
    public function index(Request $request)
    {
        $cafeId = $request->user()->cafe_id;

        $query = InventoryTransaction::query()
            ->join('inventory_items', 'inventory_items.id', '=', 'inventory_transactions.item_id')
            ->where('inventory_items.cafe_id', $cafeId)
            ->with('item')
            ->select('inventory_transactions.*');

        if ($request->has('item_id')) {
            $query->where('inventory_transactions.item_id', $request->integer('item_id'));
        }

        return $query->latest('inventory_transactions.created_at')->get();
    }

public function store(Request $request)
    {
        $data = $request->validate([
            'item_id' => ['required', Rule::exists('inventory_items', 'id')->where('cafe_id', $request->user()->cafe_id)],
            'type' => ['required', Rule::in([
                'purchase', 'return', 'adjustment', 'sale_deduction', 'waste', 'damage', 'manual_out',
            ])],
            // تنظیم موجودی = موجودی نهایی (صفر مجاز، منفی نه)؛ بقیه‌ی انواع فقط مقدار مثبت
            'quantity' => ['required', 'numeric', $request->input('type') === 'adjustment' ? 'min:0' : 'gt:0'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'supplier' => ['nullable', 'string', 'max:255'],
            'reference_number' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string'],
        ]);

        $transaction = DB::transaction(function () use ($data, $request) {
            // خواندن و قفل موجودی داخل تراکنش، تا پرداخت یا تراکنش هم‌زمان روی همین کالا
            // موجودی را زیر دست ما عوض نکند (lost update)
            $item = InventoryItem::whereKey($data['item_id'])->lockForUpdate()->firstOrFail();

            if ($data['type'] === 'adjustment') {
                // برای تنظیم دستی، مقدار وارد شده = موجودی نهایی مطلوب است
                $quantity = $data['quantity'] - $item->current_stock;
            } else {
                $decreasingTypes = ['sale_deduction', 'waste', 'damage', 'manual_out'];
                $quantity = in_array($data['type'], $decreasingTypes, true)
                    ? -$data['quantity']
                    : $data['quantity'];
            }

            $newStock = $item->current_stock + $quantity;

            $transaction = InventoryTransaction::create([
                'item_id' => $item->id,
                'type' => $data['type'],
                'quantity' => $quantity,
                'unit_cost' => $data['unit_cost'] ?? null,
                'supplier' => $data['supplier'] ?? null,
                'reference_number' => $data['reference_number'] ?? null,
                'note' => $data['note'] ?? null,
                'created_by' => $request->user()->id,
                'is_flagged' => $newStock < 0,
            ]);

            $item->current_stock = $newStock;
            $item->save();

            $transaction->setRelation('item', $item);
            app(FinancialLedgerService::class)->recordInventoryPurchase($transaction);

            return $transaction;
        });

        $item = $transaction->item;

        // قیمت پیشنهادی (اگر اعمال کرده‌ای؛ وگرنه این بلوک و متغیرهایش را حذف کن)
        $suggestions = [];
        if ($data['type'] === 'purchase' && ! empty($data['unit_cost'])) {
            try {
                $suggestions = app(\App\Services\PriceSuggestionService::class)
                    ->forPurchase($request->user()->cafe, $item->id, $transaction->id);
            } catch (\Throwable $e) {
                report($e);
            }
        }
        $canSeePrices = in_array($request->user()->role, ['owner', 'manager'], true);

        // پیامک هشدار بعد از ارسال پاسخ اجرا می‌شود
        $itemId = $item->id;
        dispatch(function () use ($itemId) {
            $fresh = \App\Models\InventoryItem::withoutGlobalScopes()->find($itemId);
            if ($fresh) {
                app(\App\Services\LowStockNotifier::class)->checkAndNotify($fresh);
            }
        })->afterResponse();

        return response()->json(array_merge(
            $transaction->load('item')->toArray(),
            ['price_suggestions' => $canSeePrices ? $suggestions : []]
        ), 201);
    }
}