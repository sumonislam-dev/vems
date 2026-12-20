<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An Expo push token of the mobile app on one phone (POST /api/v1/devices).
 * Removed with the login that registered it, and when Expo reports the
 * phone is no longer registered (SendExpoPushNotifications).
 */
class DeviceToken extends Model
{
    public const PLATFORMS = ['android', 'ios'];

    protected $fillable = [
        'user_id',
        'personal_access_token_id',
        'token',
        'platform',
        'device_name',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** The token with its middle masked, for logs */
    public static function mask(string $token): string
    {
        return strlen($token) <= 12 ? '***' : substr($token, 0, 18).'…'.substr($token, -4);
    }
}
