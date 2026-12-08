<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class TransportRequest extends Model
{
    protected $guarded = [];

    protected $casts = [
        'needs' => 'array',
        'eta_at' => 'datetime',
        'status_updated_at' => 'datetime',
        'cancellation_requested_at' => 'datetime',
        'cancellation_status_updated_at' => 'datetime',
    ];

    public function histories(): HasMany
    {
        return $this->hasMany(TransportRequestHistory::class)->latest();
    }

    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function dispatchOutbox(): HasOne
    {
        return $this->hasOne(IntegrationOutbox::class, 'entity_id')
            ->where('entity_type', 'vrds_dispatch_request')
            ->latestOfMany();
    }

    public function externalLocationReference(): BelongsTo
    {
        return $this->belongsTo(VRDSLocationReference::class, 'external_location_ref_id');
    }
}
