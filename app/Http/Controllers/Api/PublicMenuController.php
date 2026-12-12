<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cafe;
use Illuminate\Http\Request;

class PublicMenuController extends Controller
{
    public function show(Cafe $cafe)
    {
        if ($cafe->status !== 'approved') {
            return response()->json([
                'message' => 'این کافه در دسترس نیست.',
            ], 404);
        }

        $products = $cafe->products()
            ->where('is_active', true)
            ->where('show_in_menu', true)
            ->with([
                'category',
                // فقط مواد تیک‌خورده؛ بدون مقدار و قیمت
                'ingredients' => fn ($q) => $q->where('show_in_menu', true)
                    ->with(['ingredient' => fn ($i) => $i->withoutGlobalScopes()]),
            ])
            ->get()
            ->each(function ($product) {
                $product->setAttribute(
                    'menu_ingredients',
                    $product->ingredients->map(fn ($r) => $r->ingredient?->name)->filter()->values()
                );
                $product->unsetRelation('ingredients'); // مقدار مصرف در پاسخ عمومی نیاید
            })
            ->groupBy(fn ($product) => $product->category?->name ?? 'سایر');

        return response()->json([
            'cafe' => [
                'id' => $cafe->id,
                'name' => $cafe->name,
            ],
            'menu' => $products,
        ]);
    }
}