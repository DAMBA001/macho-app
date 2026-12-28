<?php

namespace App\Models;

use App\Models\Concerns\BelongsToAccount;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ChainNode extends Model
{
    use BelongsToAccount;

    protected $fillable = [
        'account_id',
        'site_id',
        'chain_id',
        'access_point_id',
        'position',
        'parent_node_id',
    ];

    // ── RELATIONSHIPS ──────────────────────────────────────────

    public function chain(): BelongsTo
    {
        return $this->belongsTo(Chain::class);
    }

    public function accessPoint(): BelongsTo
    {
        return $this->belongsTo(AccessPoint::class);
    }

    // The parent node (the AP directly upstream from this one)
    public function parentNode(): BelongsTo
    {
        return $this->belongsTo(ChainNode::class, 'parent_node_id');
    }
}
