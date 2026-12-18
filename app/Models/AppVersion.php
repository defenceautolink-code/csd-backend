<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class AppVersion extends Model
{
    use HasFactory;

    public const DEFAULT_VERSION = '1.0';
    public const DEFAULT_FORCE_UPDATE = false;
    public const DEFAULT_STORE_URL = 'https://play.google.com/store/apps/details?id=com.flipcode.defenceautolink';
    public const DEFAULT_MESSAGE = 'New update available. Please update the app to continue.';

    protected $fillable = [
        'latest_version',
        'force_update',
        'store_url',
        'message',
        'created_by',
    ];

    protected $casts = [
        'force_update' => 'boolean',
    ];

    public function creator()
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
