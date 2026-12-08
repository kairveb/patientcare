<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class VRDSLocationReference extends Model
{
    protected $table = 'vrds_location_references';

    protected $guarded = [];

    protected $casts = [
        'active' => 'boolean',
        'approved' => 'boolean',
    ];

    public static function isValidFleetRef(?string $fleetRef): bool
    {
        return is_string($fleetRef)
            && preg_match('/\A[A-Za-z0-9][A-Za-z0-9_-]{0,63}\z/', $fleetRef) === 1;
    }
}
