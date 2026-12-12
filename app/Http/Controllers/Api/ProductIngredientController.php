<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\ProductIngredient;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;


class ProductIngredientController extends Controller
{
    public function index(Request $request, Product $product)
    {
        $rows = $product->ingredients()->with('ingredient')->get();

        // بها فقط برای مالک و مدیر (صندوق‌دار این پاسخ را هم می‌گیرد ولی قیمت خرید نباید ببیند)
        if (! in_array($request->user()->role, ['owner', 'manager'], true)) {
            return $rows;
        }

        // قیمت واحد آخرین خریدِ دارای قیمت هر ماده (بزرگ‌ترین id، بدون محدودیت تاریخ)
        $latestIds = DB::table('inventory_transactions')
            ->selectRaw('MAX(id)')
            ->whereIn('item_id', $rows->pluck('ingredient_id'))
            ->where('type', 'purchase')
            ->where('quantity', '>', 0)
            ->where('unit_cost', '>', 0)
            ->groupBy('item_id');

        $costs = DB::table('inventory_transactions')
            ->whereIn('id', $latestIds)
            ->pluck('unit_cost', 'item_id');

        return $rows->map(function ($row) use ($costs) {
            $unit = $costs[$row->ingredient_id] ?? null;

            // null یعنی برای این ماده هنوز خریدی با قیمت ثبت نشده
            $row->setAttribute('unit_cost', $unit !== null ? (float) $unit : null);
            $row->setAttribute('line_cost', $unit !== null
                ? round((float) $row->quantity_required * (float) $unit, 2)
                : null);

            return $row;
        });
    }

    public function store(Request $request, Product $product)
    {
        $data = $request->validate([
            'ingredient_id' => ['required', Rule::exists('inventory_items', 'id')],
            'quantity_required' => ['required', 'numeric', 'min:0.001'],
            'show_in_menu' => ['sometimes', 'boolean'],   // ← خط جدید
        ]);

        
        $item = InventoryItem::findOrFail($data['ingredient_id']);

        $values = ['quantity_required' => $data['quantity_required']];
        if (array_key_exists('show_in_menu', $data)) {
            $values['show_in_menu'] = $data['show_in_menu'];
        }

        $ingredient = ProductIngredient::updateOrCreate(
            ['product_id' => $product->id, 'ingredient_id' => $item->id],
            $values
        );

        return response()->json($ingredient->load('ingredient'), 201);
    }

    public function destroy(Product $product, ProductIngredient $productIngredient)
    {
        if ($productIngredient->product_id !== $product->id) {
            abort(404);
        }

        $productIngredient->delete();

        return response()->json(null, 204);
    }
}