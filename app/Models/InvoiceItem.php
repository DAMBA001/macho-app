<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'invoice_id',
        'description',
        'quantity',
        'unit_price_minor',
        'total_minor',
    ];

    protected function casts(): array
    {
        return [
            'quantity' => 'integer',
            'unit_price_minor' => 'integer',
            'total_minor' => 'integer',
        ];
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'invoice_id');
    }

    public function unitPrice(string $currency): Money
    {
        return new Money($this->unit_price_minor, $currency);
    }

    public function total(string $currency): Money
    {
        return new Money($this->total_minor, $currency);
    }
}
