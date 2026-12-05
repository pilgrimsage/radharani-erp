<?php

namespace App\Models\Stock;

use Illuminate\Database\Eloquent\Model;

class StockAuditCorrection extends Model
{
    public $timestamps = false;

    protected $fillable = ['packet_id', 'user_id', 'created_at'];
}
