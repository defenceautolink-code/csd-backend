<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KmLog extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'km_logs';

    protected $fillable = [
        'user_id',
        'user_name',
        'date',
        'km',
        'rate_per_km',
        'amount',
        'payment_status',
        'km_payment_id',
        'remark',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'km' => 'float',
        'rate_per_km' => 'float',
        'amount' => 'float',
    ];

    /**
     * Relationship: KM log belongs to a Sales Executive user
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * Relationship: KM log belongs to a settlement payment record
     */
    public function payment()
    {
        return $this->belongsTo(KmPayment::class, 'km_payment_id');
    }
}
