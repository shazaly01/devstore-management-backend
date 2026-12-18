<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WhatsAppGatewaySession extends Model
{
    use SoftDeletes;

    protected $table = 'whatsapp_gateway_sessions';

    public const DRIVER_WPPCONNECT = 'wppconnect';
    public const DRIVER_BAILEYS = 'baileys';

    protected $fillable = [
        'name',
        'driver',
        'base_url',
        'auth_token',
        'webhook_token',
        'is_active',
        'last_status',
        'last_checked_at',
    ];

    protected $hidden = [
        'auth_token',
        'webhook_token',
    ];

    protected $casts = [
        'auth_token'      => 'encrypted',
        'webhook_token'   => 'encrypted',
        'is_active'       => 'boolean',
        'last_checked_at' => 'datetime',
    ];

    public function phones(): HasMany
    {
        return $this->hasMany(WhatsAppGatewayPhone::class, 'session_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
