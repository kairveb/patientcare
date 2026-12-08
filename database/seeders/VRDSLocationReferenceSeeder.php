<?php

namespace Database\Seeders;

use App\Models\VRDSLocationReference;
use Illuminate\Database\Seeder;

class VRDSLocationReferenceSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            ['type' => 'internal', 'local_zone' => 'ER', 'facility_code' => null, 'fleet_ref' => 'DJNRMHS-ER-PICKUP', 'label' => 'Emergency Department'],
            ['type' => 'internal', 'local_zone' => 'WARD', 'facility_code' => null, 'fleet_ref' => 'DJNRMHS-WARD-PICKUP', 'label' => 'Inpatient Ward'],
            ['type' => 'internal', 'local_zone' => 'MAIN_ENTRANCE', 'facility_code' => null, 'fleet_ref' => 'DJNRMHS-MAIN-ENTRANCE', 'label' => 'Main Entrance'],
            ['type' => 'external', 'local_zone' => null, 'facility_code' => '002', 'fleet_ref' => 'EXT-HOSP-002', 'label' => 'North Caloocan Doctors Hospital'],
            ['type' => 'external', 'local_zone' => null, 'facility_code' => '016', 'fleet_ref' => 'EXT-HOSP-016', 'label' => 'East Avenue Medical Center'],
            ['type' => 'external', 'local_zone' => null, 'facility_code' => '017', 'fleet_ref' => 'EXT-HOSP-017', 'label' => 'Philippine Heart Center'],
            ['type' => 'external', 'local_zone' => null, 'facility_code' => '025', 'fleet_ref' => 'EXT-HOSP-025', 'label' => 'Philippine General Hospital'],
        ] as $reference) {
            VRDSLocationReference::query()->firstOrCreate(
                ['fleet_ref' => $reference['fleet_ref']],
                $reference + ['active' => true, 'approved' => false]
            );
        }
    }
}
