<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class WhatsAppGatewayTenant extends Model
{
    use SoftDeletes;

    protected $table = 'whatsapp_gateway_tenants';

    protected $fillable = [
        'name',
        'code',
        'webhook_url',
        'webhook_secret',
        'is_active',
    ];

    protected $hidden = [
        'webhook_secret',
    ];

    protected $casts = [
        'webhook_secret' => 'encrypted',
        'is_active'      => 'boolean',
    ];

    public function phones(): HasMany
    {
        return $this->hasMany(WhatsAppGatewayPhone::class, 'tenant_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
