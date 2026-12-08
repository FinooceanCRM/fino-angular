<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One row per (connector, level reached). See the connector_promotions migration. */
class ConnectorPromotion extends Model
{
    protected $fillable = [
        'connector_id',
        'previous_level',
        'new_level',
        'triggered_by_connector_id',
        'promoted_at',
    ];

    protected function casts(): array
    {
        return [
            'previous_level' => 'integer',
            'new_level' => 'integer',
            'promoted_at' => 'datetime',
        ];
    }

    public function connector(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connector_id');
    }

    public function triggeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'triggered_by_connector_id');
    }
}
