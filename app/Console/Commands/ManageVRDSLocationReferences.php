<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Models\VRDSLocationReference;
use App\Services\AuditLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ManageVRDSLocationReferences extends Command
{
    protected $signature = 'integrations:vrds-location-refs {action : list, add, deactivate, or approve} {reference? : Fleet ref for deactivate or approve} {--type=} {--local-zone=} {--facility-code=} {--fleet-ref=} {--label=} {--actor-id=}';

    protected $description = 'List and manage VRDS location references';

    public function handle(AuditLogService $audit): int
    {
        $action = strtolower((string) $this->argument('action'));
        if ($action === 'list') {
            $this->table(
                ['ID', 'Type', 'Local zone', 'Facility code', 'Fleet ref', 'Label', 'Active', 'Approved'],
                VRDSLocationReference::query()->orderBy('type')->orderBy('label')->get()->map(
                    fn (VRDSLocationReference $reference): array => [
                        $reference->id,
                        $reference->type,
                        $reference->local_zone ?? '-',
                        $reference->facility_code ?? '-',
                        $reference->fleet_ref,
                        $reference->label,
                        $reference->active ? 'yes' : 'no',
                        $reference->approved ? 'yes' : 'no',
                    ]
                )->all()
            );

            return self::SUCCESS;
        }

        if (! in_array($action, ['add', 'deactivate', 'approve'], true)) {
            $this->error('Action must be list, add, deactivate, or approve.');

            return self::FAILURE;
        }

        $actor = $this->operator();
        if (! $actor) {
            return self::FAILURE;
        }

        if ($action === 'add') {
            return $this->addReference($actor, $audit);
        }

        $fleetRef = (string) $this->argument('reference');
        if (! VRDSLocationReference::isValidFleetRef($fleetRef)) {
            $this->error('A valid case-sensitive Fleet ref is required.');

            return self::FAILURE;
        }

        $referenceExists = VRDSLocationReference::query()->where('fleet_ref', $fleetRef)->exists();
        if (! $referenceExists) {
            $this->error('The requested VRDS location ref does not exist.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($action, $fleetRef, $actor, $audit): void {
            $reference = VRDSLocationReference::query()->where('fleet_ref', $fleetRef)->lockForUpdate()->firstOrFail();
            $attribute = $action === 'approve' ? 'approved' : 'active';
            $reference->update([$attribute => $action === 'approve']);
            $audit->log(
                $action === 'approve' ? 'VRDS_LOCATION_REF_APPROVED' : 'VRDS_LOCATION_REF_DEACTIVATED',
                'vrds_location_reference',
                (int) $reference->id,
                'SUCCESS',
                ['fleet_ref' => $reference->fleet_ref],
                (int) $actor->id
            );
        });

        $this->info("VRDS location ref {$fleetRef} updated.");

        return self::SUCCESS;
    }

    private function addReference(User $actor, AuditLogService $audit): int
    {
        $type = strtolower((string) $this->option('type'));
        $localZone = (string) $this->option('local-zone');
        $facilityCode = (string) $this->option('facility-code');
        $fleetRef = (string) $this->option('fleet-ref');
        $label = trim((string) $this->option('label'));

        if (! in_array($type, ['internal', 'external'], true)) {
            $this->error('--type must be internal or external.');

            return self::FAILURE;
        }
        if (! VRDSLocationReference::isValidFleetRef($fleetRef)) {
            $this->error('--fleet-ref must match ^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$.');

            return self::FAILURE;
        }
        if ($label === '' || mb_strlen($label) > 191) {
            $this->error('--label is required and must be at most 191 characters.');

            return self::FAILURE;
        }
        if ($type === 'internal'
            && (! in_array($localZone, ['ER', 'WARD', 'MAIN_ENTRANCE'], true) || $facilityCode !== '')) {
            $this->error('Internal refs require --local-zone=ER|WARD|MAIN_ENTRANCE and no --facility-code.');

            return self::FAILURE;
        }
        if ($type === 'external' && ($facilityCode === '' || $localZone !== '')) {
            $this->error('External refs require --facility-code and must not set --local-zone.');

            return self::FAILURE;
        }
        if (VRDSLocationReference::query()->where('fleet_ref', $fleetRef)->exists()) {
            $this->error('That case-sensitive Fleet ref already exists.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($type, $localZone, $facilityCode, $fleetRef, $label, $actor, $audit): void {
            $reference = VRDSLocationReference::query()->create([
                'type' => $type,
                'local_zone' => $type === 'internal' ? $localZone : null,
                'facility_code' => $type === 'external' ? $facilityCode : null,
                'fleet_ref' => $fleetRef,
                'label' => $label,
                'active' => true,
                'approved' => false,
            ]);
            $audit->log(
                'VRDS_LOCATION_REF_ADDED',
                'vrds_location_reference',
                (int) $reference->id,
                'SUCCESS',
                ['fleet_ref' => $reference->fleet_ref, 'type' => $reference->type],
                (int) $actor->id
            );
        });

        $this->info("VRDS location ref {$fleetRef} added as active and unapproved.");

        return self::SUCCESS;
    }

    private function operator(): ?User
    {
        $actorId = filter_var($this->option('actor-id'), FILTER_VALIDATE_INT);
        $actor = $actorId !== false && $actorId > 0 ? User::query()->find($actorId) : null;

        if (! $actor || ! $actor->is_active || ! $actor->hasRole('super-admin')) {
            $this->error('A valid active super-admin --actor-id is required.');

            return null;
        }

        return $actor;
    }
}
