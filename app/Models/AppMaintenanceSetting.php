<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class AppMaintenanceSetting extends Model
{
    use HasFactory;

    protected $table = 'app_maintenance_settings';

    protected $fillable = [
        'is_maintenance',
        'updated_by',
    ];

    protected $casts = [
        'is_maintenance' => 'boolean',
    ];

    /**
     * Return active maintenance switch status (defaults to false if unconfigured).
     */
    public static function currentStatus(): bool
    {
        try {
            if (!Schema::hasTable('app_maintenance_settings')) {
                return false;
            }

            $setting = static::query()->latest('id')->first();
            return $setting ? (bool) $setting->is_maintenance : false;
        } catch (\Throwable $e) {
            return false;
        }
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
