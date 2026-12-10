<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class KmPayment extends Model
{
    use HasFactory, SoftDeletes;

    protected $table = 'km_payments';

    protected $fillable = [
        'user_id',
        'user_name',
        'from_date',
        'to_date',
        'total_km',
        'total_amount',
        'payment_type',
        'payment_date',
        'reference_no',
        'remark',
        'paid_by',
    ];

    protected $casts = [
        'from_date' => 'date:Y-m-d',
        'to_date' => 'date:Y-m-d',
        'payment_date' => 'date:Y-m-d',
        'total_km' => 'float',
        'total_amount' => 'float',
    ];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function payer()
    {
        return $this->belongsTo(User::class, 'paid_by');
    }

    public function logs()
    {
        return $this->hasMany(KmLog::class, 'km_payment_id');
    }
}
