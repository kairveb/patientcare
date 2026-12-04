<?php

namespace App\Services;

use App\Models\IntegrationPartner;

class IntegrationModeResolver
{
    public function effectiveModeFor(IntegrationPartner $partner): string
    {
        if (config('integrations.mode', 'mock') === 'mock') {
            return 'mock';
        }

        return in_array($partner->mode, ['mock', 'live'], true)
            ? $partner->mode
            : 'mock';
    }
}
