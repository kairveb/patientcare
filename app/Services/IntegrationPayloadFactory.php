<?php

namespace App\Services;

use App\Models\CareRequest;
use App\Models\DischargeSummary;
use App\Models\Encounter;
use App\Models\EncounterBill;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationExport;
use Illuminate\Validation\ValidationException;
use App\Models\Patient;
use App\Models\Prescription;
use App\Models\VRDSLocationReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class IntegrationPayloadFactory
{
    public function __construct(private readonly IntegrationReference $references)
    {
    }

    public function make(IntegrationOutbox $outbox, ?string $requestId = null, ?string $effectiveMode = null): array
    {
        $reference = $outbox->payload_reference;
        if (in_array($outbox->entity_type, ['vrds_dispatch_request', 'vrds_dispatch_cancel'], true)) {
            if ($outbox->partner->code !== 'vrds') {
                throw new \LogicException('VRDS transport payloads require the VRDS partner.');
            }
            $transport = \App\Models\TransportRequest::query()->findOrFail($outbox->entity_id);
            $fields = $reference['fields'] ?? ['request_ref'];
            $requestRef = app(IntegrationReferenceMapService::class)->for(
                $outbox->partner,
                'transport_request',
                (int) $transport->id
            );

            if ($outbox->entity_type === 'vrds_dispatch_cancel') {
                app(IntegrationDisclosureService::class)->recordNoPatient(
                    $outbox->partner,
                    $reference['purpose'] ?? 'patient transport dispatch',
                    $fields,
                    $requestId ?: (string) Str::uuid()
                );

                return ['request_ref' => $requestRef];
            }

            $pickupIsOutside = $transport->pickup_zone === 'OUTSIDE';
            $destinationIsOutside = $transport->destination_zone === 'OUTSIDE';
            if ($pickupIsOutside === $destinationIsOutside) {
                throw ValidationException::withMessages([
                    'location_refs' => ['VRDS dispatch requires exactly one OUTSIDE zone; internal transfers are not sent to Fleet.'],
                ]);
            }

            $externalReference = VRDSLocationReference::query()
                ->whereKey($transport->external_location_ref_id)
                ->where('type', 'external')
                ->where('active', true)
                ->first();
            if (! $externalReference) {
                throw ValidationException::withMessages([
                    'location_refs' => ['The selected external Fleet location is missing or inactive. Select an active catalog entry before dispatch.'],
                ]);
            }

            $pickupReference = $pickupIsOutside
                ? $externalReference
                : $this->internalReference($transport->pickup_zone);
            $destinationReference = $destinationIsOutside
                ? $externalReference
                : $this->internalReference($transport->destination_zone);
            foreach ([$pickupReference, $destinationReference] as $locationReference) {
                if (! $locationReference->active
                    || ! VRDSLocationReference::isValidFleetRef($locationReference->fleet_ref)) {
                    throw ValidationException::withMessages([
                        'location_refs' => ['A required Fleet location ref is inactive or invalid. Update the VRDS location catalog before dispatch.'],
                    ]);
                }
            }

            $effectiveMode ??= app(IntegrationModeResolver::class)->effectiveModeFor($outbox->partner);
            if ($effectiveMode === 'live'
                && config('integrations.vrds.block_unapproved_location_refs')
                && (! $pickupReference->approved || ! $destinationReference->approved)) {
                throw ValidationException::withMessages([
                    'location_refs' => ['Live VRDS dispatch is blocked because one or more location refs are not approved.'],
                ]);
            }

            app(IntegrationDisclosureService::class)->recordNoPatient(
                $outbox->partner,
                $reference['purpose'] ?? 'patient transport dispatch',
                $fields,
                $requestId ?: (string) Str::uuid()
            );

            return [
                'request_ref' => $requestRef,
                'priority' => $transport->priority,
                'pickup_zone' => $transport->pickup_zone,
                'destination_zone' => $transport->destination_zone,
                'location_refs' => [
                    'origin' => $pickupReference->fleet_ref,
                    'destination' => $destinationReference->fleet_ref,
                ],
                'needs' => $transport->needs ?? [],
                'passenger_count' => $transport->passenger_count,
            ];
        }
        if ($outbox->entity_type === 'sas_audit_event') {
            return [
                'event_type' => $reference['event_type'],
                'actor_ref' => $reference['actor_ref'] ?? null,
                'timestamp' => $reference['timestamp'],
                'outcome' => $reference['outcome'],
            ];
        }
        if ($outbox->entity_type === 'analytics_export') {
            $export = IntegrationExport::query()
                ->whereKey($outbox->entity_id)
                ->where('integration_partner_id', $outbox->integration_partner_id)
                ->firstOrFail();
            if ($export->status !== 'QUEUED' || ! is_array($export->payload_snapshot)) {
                throw ValidationException::withMessages(['export' => ['This export is expired or unavailable for delivery.']]);
            }
            $snapshot = $export->payload_snapshot;
            $content = app(ReportExportService::class)->render(
                $snapshot,
                $export->format,
                'HADS '.str_replace('_', ' ', $export->dataset),
                ['start' => $export->period_from->toDateString(), 'end' => $export->period_to->toDateString()]
            );

            return [
                'export_id' => $export->export_ref,
                'dataset' => $export->dataset,
                'from' => $export->period_from->toDateString(),
                'to' => $export->period_to->toDateString(),
                'format' => $export->format,
                'row_count' => $export->row_count,
                'content_encoding' => 'base64',
                'content' => base64_encode($content),
            ];
        }
        $entity = match ($outbox->entity_type) {
            'billing_statement' => EncounterBill::query()->with(['encounter', 'admission'])->findOrFail($outbox->entity_id),
            'billing_clearance' => \App\Models\BillingClearanceRequest::query()->with(['admission.bills'])->findOrFail($outbox->entity_id),
            'admission_loa' => \App\Models\Admission::query()->findOrFail($outbox->entity_id),
            'care_request_loa' => CareRequest::query()->findOrFail($outbox->entity_id),
            'care_request_lis', 'care_request_ris' => CareRequest::query()->findOrFail($outbox->entity_id),
            'prescription' => Prescription::query()->findOrFail($outbox->entity_id),
            'emrs_encounter' => Encounter::query()->findOrFail($outbox->entity_id),
            'emrs_discharge_summary' => DischargeSummary::query()
                ->with(['encounter', 'admission.encounter', 'admission.discharge', 'erVisit'])
                ->findOrFail($outbox->entity_id),
            default => throw new \LogicException('Unsupported integration outbox entity.'),
        };
        $patient = $this->patientFor($entity);
        $this->assertBdmsAdmissionBillingReady($outbox, $entity);
        $dischargeEncounter = $outbox->entity_type === 'emrs_discharge_summary'
            ? ($entity->encounter ?? $entity->admission?->encounter)
            : null;
        $fields = match ($outbox->entity_type) {
            'billing_statement', 'billing_clearance' => ['patient_ref', 'statement_ref', 'encounter_ref', 'admission_ref', 'total', 'currency'],
            'care_request_lis' => ['patient_ref', 'request_ref', 'tests', 'urgency'],
            'care_request_ris' => ['patient_ref', 'request_ref', 'modality', 'urgency'],
            'prescription' => ['patient_ref', 'prescription_ref', 'drug_code', 'quantity', 'instructions'],
            'emrs_encounter' => array_values(array_filter([
                'patient_ref', 'encounter_ref', 'encounter_type', 'started_at', 'ended_at',
                $entity->primary_diagnosis_code ? 'diagnosis_code' : null,
            ])),
            'emrs_discharge_summary' => ['patient_ref', 'encounter_ref', 'discharge_ref', 'discharged_at'],
            default => ['patient_ref', 'admission_ref', 'request_ref', 'coverage_code', 'requested_amount'],
        };
        $this->disclose($outbox, $patient, $reference['purpose'], $fields);

        if ($outbox->entity_type === 'care_request_lis') {
            return [
                'patient_ref' => $this->references->for('patient', (int) $patient->id),
                'request_ref' => $this->references->for('care_request', (int) $entity->id),
                'tests' => ['laboratory'],
                'urgency' => $entity->urgency,
            ];
        }
        if ($outbox->entity_type === 'care_request_ris') {
            return [
                'patient_ref' => $this->references->for('patient', (int) $patient->id),
                'request_ref' => $this->references->for('care_request', (int) $entity->id),
                'modality' => 'imaging',
                'urgency' => $entity->urgency,
            ];
        }
        if ($outbox->entity_type === 'prescription') {
            return [
                'patient_ref' => $this->references->for('patient', (int) $patient->id),
                'prescription_ref' => $this->references->for('prescription', (int) $entity->id),
                'items' => [[
                    'drug_code' => trim((string) $entity->medication_name),
                    'quantity' => (int) $entity->quantity,
                    'instructions' => trim((string) $entity->instructions),
                ]],
            ];
        }
        if ($outbox->entity_type === 'emrs_encounter') {
            $partner = $outbox->partner;
            $mapped = app(IntegrationReferenceMapService::class);
            return array_filter([
                'patient_ref' => $mapped->for($partner, 'patient', (int) $patient->id),
                'encounter_ref' => $mapped->for($partner, 'encounter', (int) $entity->id),
                'encounter_type' => $entity->type,
                'started_at' => $entity->started_at?->toIso8601String(),
                'ended_at' => $entity->ended_at?->toIso8601String(),
                'diagnosis_code' => $entity->primary_diagnosis_code ?: null,
            ], static fn ($value) => $value !== null);
        }
        if ($outbox->entity_type === 'emrs_discharge_summary') {
            $partner = $outbox->partner;
            $mapped = app(IntegrationReferenceMapService::class);
            if (! $dischargeEncounter) {
                throw ValidationException::withMessages([
                    'encounter_ref' => ['An EMRS discharge summary requires a linked admission or encounter.'],
                ]);
            }
            $dischargedAt = $entity->admission?->discharge?->discharged_at
                ?? $dischargeEncounter->ended_at
                ?? $entity->erVisit?->updated_at;
            if (! $dischargedAt) {
                throw ValidationException::withMessages([
                    'discharged_at' => ['An EMRS discharge summary requires a discharge timestamp.'],
                ]);
            }

            return [
                'patient_ref' => $mapped->for($partner, 'patient', (int) $patient->id),
                'encounter_ref' => $mapped->for($partner, 'encounter', (int) $dischargeEncounter->id),
                'discharge_ref' => $mapped->for($partner, 'discharge_summary', (int) $entity->id),
                'discharged_at' => $dischargedAt->toIso8601String(),
            ];
        }

        if ($outbox->partner->code === 'bdms') {
            $bill = $entity instanceof EncounterBill
                ? $entity
                : ($entity instanceof \App\Models\BillingClearanceRequest ? $entity->admission->bills->first() : null);
            $total = $bill?->total;
            if ($total === null) {
                throw ValidationException::withMessages([
                    'billing' => ['A generated billing statement with a complete total is required before BDMS delivery.'],
                ]);
            }

            return [
                'patient_ref' => $this->references->for('patient', (int) $patient->id),
                'statement_ref' => $this->references->for('statement', $bill?->id ?? $entity->id),
                'encounter_ref' => $bill?->encounter_id
                    ? $this->references->for('encounter', (int) $bill->encounter_id)
                    : null,
                'admission_ref' => $bill?->admission_id
                    ? $this->references->for('admission', (int) $bill->admission_id)
                    : ($entity instanceof \App\Models\BillingClearanceRequest
                        ? $this->references->for('admission', (int) $entity->admission_id)
                        : null),
                'total' => $total,
                'currency' => $bill?->currency ?? 'PHP',
            ];
        }

        return [
            'patient_ref' => $this->references->for('patient', (int) $patient->id),
            'admission_ref' => $entity instanceof \App\Models\Admission
                ? $this->references->for('admission', (int) $entity->id)
                : null,
            'request_ref' => $entity instanceof CareRequest
                ? $this->references->for('care_request', (int) $entity->id)
                : null,
            'coverage_code' => $entity->coverage_code,
            'requested_amount' => (string) $entity->loa_requested_amount,
        ];
    }

    private function internalReference(string $zone): VRDSLocationReference
    {
        $reference = VRDSLocationReference::query()
            ->where('type', 'internal')
            ->where('local_zone', $zone)
            ->where('active', true)
            ->first();
        if (! $reference) {
            throw ValidationException::withMessages([
                'location_refs' => ["No active Fleet location ref is configured for the internal {$zone} zone."],
            ]);
        }

        return $reference;
    }

    private function patientFor(Model $entity): Patient
    {
        if ($entity instanceof EncounterBill) {
            return $entity->patient;
        }

        if ($entity instanceof \App\Models\BillingClearanceRequest) {
            return $entity->admission->patient;
        }
        if ($entity instanceof DischargeSummary) {
            return $entity->encounter?->patient
                ?? $entity->admission?->patient
                ?? $entity->erVisit->patient;
        }

        return $entity->patient;
    }

    private function disclose(IntegrationOutbox $outbox, Patient $patient, string $purpose, array $fields): void
    {
        app(IntegrationDisclosureService::class)->record(
            $outbox->partner,
            $patient,
            $purpose,
            $fields,
            (string) ($outbox->payload_reference['request_id'] ?? $outbox->idempotency_key)
        );
    }

    private function assertBdmsAdmissionBillingReady(IntegrationOutbox $outbox, Model $entity): void
    {
        if ($outbox->partner->code !== 'bdms') {
            return;
        }

        $admission = match (true) {
            $entity instanceof EncounterBill => $entity->admission,
            $entity instanceof \App\Models\BillingClearanceRequest => $entity->admission,
            default => null,
        };

        if ($admission) {
            $billing = app(BillingAggregationService::class);
            $billing->assertAdmissionBillable($admission);

            if ($entity instanceof EncounterBill) {
                $billing->assertAdmissionStatementCurrent($admission, $entity);
            }
        }

        if ($entity instanceof \App\Models\BillingClearanceRequest) {
            $bill = $admission?->bills->first();
            if (! $bill || $bill->total === null) {
                throw ValidationException::withMessages([
                    'billing' => ['A generated billing statement with a complete total is required before BDMS delivery.'],
                ]);
            }
            app(BillingAggregationService::class)->assertAdmissionStatementCurrent($admission, $bill);
        }
    }
}
