<?php

namespace App\Models;

use App\Models\Concerns\BelongsToCafe;
use Illuminate\Database\Eloquent\Model;

class PriceSuggestion extends Model
{
    use BelongsToCafe;

    protected $fillable = [
        'cafe_id', 'product_id', 'source', 'inventory_transaction_id',
        'current_price', 'suggested_price', 'cost', 'method', 'method_value',
        'status', 'resolved_by', 'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'current_price' => 'decimal:2',
            'suggested_price' => 'decimal:2',
            'cost' => 'decimal:4',
            'method_value' => 'decimal:3',
            'resolved_at' => 'datetime',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
