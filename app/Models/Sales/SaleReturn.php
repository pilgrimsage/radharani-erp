<?php

namespace App\Models\Sales;

use App\Models\Stock\Item;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

class SaleReturn extends Model
{
    public $timestamps = false;

    protected $fillable = ['sale_id', 'packet_id', 'location_id', 'user_id', 'amount', 'settlement_amount', 'settlement', 'reason', 'created_at'];

    protected $casts = ['created_at' => 'datetime'];

    public const SETTLEMENTS = ['credit' => 'Customer credit', 'cash' => 'Cash refund', 'bank' => 'Bank refund'];

    public function items()
    {
        return $this->belongsToMany(Item::class, 'sale_return_items')->withTrashed()->withPivot('amount');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function scopeCashRefunds($query)
    {
        return $query->where('settlement', 'cash')->where('settlement_amount', '>', 0);
    }
}
