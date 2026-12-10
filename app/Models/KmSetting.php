<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class KmSetting extends Model
{
    use HasFactory;

    protected $table = 'km_settings';

    protected $fillable = [
        'per_km_rate',
        'updated_by',
    ];

    protected $casts = [
        'per_km_rate' => 'float',
    ];

    /**
     * Get the currently configured per-KM reimbursement rate.
     */
    public static function currentRate(): float
    {
        $setting = static::query()->latest('id')->first();
        return $setting ? round((float) $setting->per_km_rate, 2) : 0.0;
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
