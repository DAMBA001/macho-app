<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Webhook extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'name',
        'url',
        'secret',
        'events',
        'is_active',
    ];

    protected $hidden = [
        'secret',
    ];

    protected $attributes = [
        'is_active' => true,
    ];

    protected function casts(): array
    {
        return [
            'events' => 'array',
            'secret' => 'encrypted',
            'is_active' => 'boolean',
        ];
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class, 'webhook_id');
    }

    public function listensTo(string $event): bool
    {
        return in_array($event, (array) $this->events, true);
    }

    public function host(): string
    {
        return (string) parse_url((string) $this->url, PHP_URL_HOST);
    }
}
