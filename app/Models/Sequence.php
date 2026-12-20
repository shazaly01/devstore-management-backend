<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class Sequence extends Model
{
    use SoftDeletes;

    public const MODEL_SALES_INVOICE    = 'sales_invoice';
    public const MODEL_SALES_RETURN     = 'sales_return';
    public const MODEL_PURCHASE_INVOICE = 'purchase_invoice';
    public const MODEL_PURCHASE_RETURN  = 'purchase_return';
    public const MODEL_VOUCHER_PAYMENT  = 'voucher_payment';
    public const MODEL_VOUCHER_RECEIPT  = 'voucher_receipt';
    public const MODEL_JOURNAL_ENTRY    = 'journal_entry';
    public const MODEL_STOCK_TRANSFER   = 'stock_transfer';

    public const RESET_YEARLY  = 'yearly';
    public const RESET_MONTHLY = 'monthly';
    public const RESET_NEVER   = 'never';

    protected $table = 'sequences';

    protected $fillable = [
        'model',
        'cost_center_id',
        'fiscal_year_id',
        'period_year',
        'period_month',
        'scope_key',
        'format',
        'reset_frequency',
        'next_value',
    ];

    protected $casts = [
        'cost_center_id' => 'integer',
        'fiscal_year_id' => 'integer',
        'period_year'    => 'integer',
        'period_month'   => 'integer',
        'next_value'     => 'integer',
    ];

    public function costCenter(): BelongsTo
    {
        return $this->belongsTo(CostCenter::class, 'cost_center_id');
    }

    public function fiscalYear(): BelongsTo
    {
        return $this->belongsTo(FiscalYear::class, 'fiscal_year_id');
    }
}
