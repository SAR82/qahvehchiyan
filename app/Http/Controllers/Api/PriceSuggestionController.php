<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PriceSuggestion;
use App\Models\Product;
use App\Services\PriceSuggestionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PriceSuggestionController extends Controller
{
    /** پیشنهادهای در انتظار */
    public function index()
    {
        return PriceSuggestion::where('status', 'pending')
            ->with('product:id,name')
            ->latest()
            ->get();
    }

    public function apply(Request $request, PriceSuggestion $priceSuggestion)
    {
        $this->authorizeSameCafe($request, $priceSuggestion);

        DB::transaction(function () use ($priceSuggestion, $request) {
            $s = PriceSuggestion::whereKey($priceSuggestion->id)->lockForUpdate()->firstOrFail();

            if ($s->status !== 'pending') {
                abort(422, 'این پیشنهاد دیگر در انتظار نیست.');
            }

            Product::findOrFail($s->product_id)->update(['price' => $s->suggested_price]);

            $s->update([
                'status' => 'applied',
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
            ]);
        });

        return response()->json($priceSuggestion->fresh()->load('product:id,name'));
    }

    public function reject(Request $request, PriceSuggestion $priceSuggestion)
    {
        $this->authorizeSameCafe($request, $priceSuggestion);

        $updated = PriceSuggestion::whereKey($priceSuggestion->id)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'resolved_by' => $request->user()->id,
                'resolved_at' => now(),
            ]);

        if ($updated !== 1) {
            return response()->json(['message' => 'این پیشنهاد دیگر در انتظار نیست.'], 422);
        }

        return response()->json($priceSuggestion->fresh()->load('product:id,name'));
    }

    public function showSettings(Request $request)
    {
        $cafe = $request->user()->cafe;

        return response()->json([
            'method' => $cafe->pricing_method,
            'value' => $cafe->pricing_value,
        ]);
    }

    /** فقط مالک (مجوز pricing.write)؛ بعد از ذخیره، پیشنهاد همه‌ی محصولات از نو ساخته می‌شود. */
    public function updateSettings(Request $request, PriceSuggestionService $service)
    {
        $data = $request->validate([
            'method' => ['required', Rule::in(['margin', 'markup'])],
            'value' => ['required', 'numeric'],
        ]);

        [$min, $max] = $data['method'] === 'margin' ? [0, 99.9] : [1, 100];

        if ($data['value'] < $min || $data['value'] > $max) {
            return response()->json([
                'message' => 'مقدار خارج از بازه‌ی مجاز است.',
                'errors' => ['value' => [
                    $data['method'] === 'margin'
                        ? 'حاشیه‌ی سود باید بین ۰ و ۹۹٫۹ باشد.'
                        : 'ضریب باید بین ۱ و ۱۰۰ باشد.',
                ]],
            ], 422);
        }

        $cafe = $request->user()->cafe;
        $cafe->update([
            'pricing_method' => $data['method'],
            'pricing_value' => $data['value'],
        ]);

        return response()->json([
            'settings' => ['method' => $cafe->pricing_method, 'value' => $cafe->pricing_value],
            'suggestions' => $service->forCafe($cafe),
        ]);
    }

    protected function authorizeSameCafe(Request $request, PriceSuggestion $suggestion): void
    {
        if ($suggestion->cafe_id !== $request->user()->cafe_id) {
            abort(404);
        }
    }
}
