<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use App\Support\Money;
use Database\Factories\ExpenseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Expense extends Model
{
    /** @use HasFactory<ExpenseFactory> */
    use BelongsToAccount, HasFactory;

    protected $fillable = [
        'account_id',
        'site_id',
        'recorded_by',
        'category',
        'description',
        'amount_minor',
        'currency',
        'method',
        'reference',
        'incurred_at',
        'receipt_path',
        'receipt_name',
        'receipt_mime',
        'receipt_size',
    ];

    protected $hidden = [
        'receipt_path',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'incurred_at' => 'immutable_datetime',
            'receipt_size' => 'integer',
        ];
    }

    public function site(): BelongsTo
    {
        return $this->belongsTo(Site::class, 'site_id');
    }

    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    public function amount(): Money
    {
        return new Money($this->amount_minor, $this->currency);
    }

    public function hasReceipt(): bool
    {
        return filled($this->receipt_path);
    }

    public function receiptIsImage(): bool
    {
        return $this->hasReceipt() && str_starts_with((string) $this->receipt_mime, 'image/');
    }
}
