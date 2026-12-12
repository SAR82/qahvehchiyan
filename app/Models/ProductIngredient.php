<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductIngredient extends Model
{
    protected $fillable = ['product_id', 'ingredient_id', 'quantity_required', 'show_in_menu'];

    protected function casts(): array
    {
        return [
            'quantity_required' => 'decimal:3',
            'show_in_menu' => 'boolean',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function ingredient()
    {
        return $this->belongsTo(InventoryItem::class, 'ingredient_id');
    }
}