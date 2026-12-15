<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class WishSetting extends Model
{
    use HasFactory;

    protected $table = 'wish_settings';

    protected $fillable = [
        'birthday_enabled',
        'anniversary_enabled',
        'updated_by',
    ];

    protected $casts = [
        'birthday_enabled' => 'boolean',
        'anniversary_enabled' => 'boolean',
    ];

    /**
     * Return active automated WhatsApp wish switches (defaults to enabled if unconfigured).
     */
    public static function currentSettings(): array
    {
        try {
            if (!Schema::hasTable('wish_settings')) {
                return [
                    'birthday_enabled' => true,
                    'anniversary_enabled' => true,
                    'updated_at' => null,
                ];
            }

            $setting = static::query()->latest('id')->first();
            if (!$setting) {
                return [
                    'birthday_enabled' => true,
                    'anniversary_enabled' => true,
                    'updated_at' => null,
                ];
            }

            return [
                'birthday_enabled' => (bool) $setting->birthday_enabled,
                'anniversary_enabled' => (bool) $setting->anniversary_enabled,
                'updated_at' => $setting->updated_at,
            ];
        } catch (\Throwable $e) {
            return [
                'birthday_enabled' => true,
                'anniversary_enabled' => true,
                'updated_at' => null,
            ];
        }
    }

    public function updater()
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
