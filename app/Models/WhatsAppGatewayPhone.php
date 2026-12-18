<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class WhatsAppGatewayPhone extends Model
{
    use SoftDeletes;

    protected $table = 'whatsapp_gateway_phones';

    protected $fillable = [
        'tenant_id',
        'session_id',
        'phone',
        'lid',
        'label',
        'is_active',
        'is_active_context',
    ];

    protected $casts = [
        'tenant_id'         => 'integer',
        'session_id'        => 'integer',
        'is_active'         => 'boolean',
        'is_active_context' => 'boolean',
    ];

    public function tenant(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGatewayTenant::class, 'tenant_id');
    }

    public function session(): BelongsTo
    {
        return $this->belongsTo(WhatsAppGatewaySession::class, 'session_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }
}
