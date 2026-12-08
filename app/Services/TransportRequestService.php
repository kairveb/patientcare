<?php

namespace App\Services;

use App\Models\Admission;
use App\Models\ErVisit;
use App\Models\IntegrationLog;
use App\Models\IntegrationEvent;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationPartner;
use App\Models\TransportRequest;
use App\Models\TransportRequestHistory;
use App\Models\User;
use App\Models\VRDSLocationReference;
use App\Notifications\TransportStatusNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

class TransportRequestService
{
    private const TRANSITIONS = [
        'REQUESTED' => ['ACCEPTED', 'CANCELLED'],
        'ACCEPTED' => ['DISPATCHED', 'CANCELLED'],
        'DISPATCHED' => ['ARRIVED', 'CANCELLED'],
        'ARRIVED' => ['COMPLETED', 'CANCELLED'],
        'COMPLETED' => [],
        'CANCELLED' => [],
        'FAILED' => [],
    ];

    private const CANCELLATION_PENDING = 'PENDING';

    private const CANCELLATION_CONFIRMED = 'CONFIRMED';

    private const CANCELLATION_BLOCKED_REVIEW = 'BLOCKED_REVIEW';

    public function create(array $data, User $actor): TransportRequest
    {
        $outsideCount = (int) ($data['pickup_zone'] === 'OUTSIDE')
            + (int) ($data['destination_zone'] === 'OUTSIDE');
        if ($outsideCount > 1) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'destination_zone' => ['A transport request cannot have OUTSIDE as both pickup and destination.'],
            ]);
        }
        if ($outsideCount === 1) {
            $externalReference = VRDSLocationReference::query()
                ->whereKey($data['external_location_ref_id'] ?? null)
                ->where('type', 'external')
                ->where('active', true)
                ->first();
            if (! $externalReference) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'external_location_ref_id' => ['Select an active external destination or pickup from the catalog.'],
                ]);
            }
        } elseif (! empty($data['external_location_ref_id'])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'external_location_ref_id' => ['An external location can only be selected when one zone is OUTSIDE.'],
            ]);
        }

        $source = $data['source_type'] === 'er_visit'
            ? ErVisit::query()->findOrFail($data['source_id'])
            : Admission::query()->findOrFail($data['source_id']);
        $priority = $data['source_type'] === 'er_visit'
            ? $this->erPriority($source)
            : $data['priority'];
        $allowedNeeds = ['stretcher_required', 'oxygen_support', 'wheelchair'];
        $needs = array_intersect_key($data['needs'] ?? [], array_flip($allowedNeeds));
        $needs = array_map(static fn ($value): bool => (bool) $value, $needs);

        $transport = DB::transaction(function () use ($data, $actor, $priority, $needs): TransportRequest {
            $transport = TransportRequest::create([
                'source_type' => $data['source_type'],
                'source_id' => $data['source_id'],
                'priority' => $priority,
                'pickup_zone' => $data['pickup_zone'],
                'destination_zone' => $data['destination_zone'],
                'external_location_ref_id' => $data['external_location_ref_id'] ?? null,
                'needs' => $needs,
                'passenger_count' => $data['passenger_count'] ?? 1,
                'status' => 'REQUESTED',
                'requested_by' => $actor->id,
                'status_updated_at' => now(),
            ]);
            $this->history($transport, null, 'REQUESTED', $actor->id, 'USER');

            return $transport;
        });

        if ($outsideCount === 1) {
            $this->enqueue($transport, 'vrds_dispatch_request', [
                'purpose' => 'patient transport dispatch',
                'fields' => [
                    'request_ref',
                    'priority',
                    'pickup_zone',
                    'destination_zone',
                    'location_refs.origin',
                    'location_refs.destination',
                    'needs',
                    'passenger_count',
                ],
            ]);
        }

        return $transport->fresh();
    }

    public function cancel(TransportRequest $transport, User $actor, ?string $reason = null): TransportRequest
    {
        DB::transaction(function () use ($transport, $actor, $reason): void {
            $dispatch = IntegrationOutbox::query()
                ->where('entity_type', 'vrds_dispatch_request')
                ->where('entity_id', $transport->id)
                ->whereHas('partner', fn ($query) => $query->where('code', 'vrds'))
                ->lockForUpdate()
                ->first();
            $locked = TransportRequest::query()->lockForUpdate()->findOrFail($transport->id);

            if ($locked->status === 'COMPLETED') {
                throw new ConflictHttpException('Completed transport requests cannot be cancelled.');
            }
            if ($locked->cancellation_status === self::CANCELLATION_CONFIRMED) {
                throw new ConflictHttpException('The transport request is already cancelled.');
            }
            if ($locked->cancellation_status === self::CANCELLATION_BLOCKED_REVIEW) {
                throw new ConflictHttpException('The transport cancellation requires review.');
            }
            if ($locked->status === 'CANCELLED') {
                return;
            }
            if ($locked->cancellation_status === self::CANCELLATION_PENDING) {
                return;
            }

            $dispatchMayHaveReachedPartner = $locked->external_id !== null
                || ($dispatch && (
                    in_array($dispatch->status, ['SENDING', 'SENT'], true)
                    || $dispatch->attempts > 0
                ));

            if (! $dispatchMayHaveReachedPartner) {
                $from = $locked->status;
                $locked->update([
                    'status' => 'CANCELLED',
                    'cancelled_reason' => $reason,
                    'status_updated_at' => now(),
                ]);
                $this->history($locked, $from, 'CANCELLED', $actor->id, 'USER', [
                    'cancellation_state' => 'LOCAL',
                ]);

                if ($dispatch && in_array($dispatch->status, ['PENDING', 'FAILED'], true)) {
                    $dispatch->update([
                        'status' => 'DEAD',
                        'last_error' => 'Cancelled before partner dispatch.',
                        'next_retry_at' => null,
                    ]);
                }

                return;
            }

            if (! $locked->external_id && $dispatch && in_array($dispatch->status, ['DEAD', 'SENT'], true)) {
                $this->updateCancellationState(
                    $locked,
                    self::CANCELLATION_BLOCKED_REVIEW,
                    $reason,
                    $actor->id,
                    'USER'
                );

                return;
            }

            $this->updateCancellationState(
                $locked,
                self::CANCELLATION_PENDING,
                $reason,
                $actor->id,
                'USER'
            );
        });

        $transport->refresh();
        $this->queuePartnerCancellation($transport);

        return $transport;
    }

    public function queuePartnerCancellation(TransportRequest $transport): void
    {
        if ($transport->cancellation_status !== self::CANCELLATION_PENDING || ! $transport->external_id) {
            return;
        }

        $this->enqueue($transport, 'vrds_dispatch_cancel', [
            'purpose' => 'patient transport dispatch',
            'fields' => ['request_ref'],
            'external_id' => $transport->external_id,
        ]);
    }

    public function applyCancellationResponse(int $transportId, int $httpStatus, array $body): string
    {
        return DB::transaction(function () use ($transportId, $httpStatus, $body): string {
            $transport = TransportRequest::query()->lockForUpdate()->findOrFail($transportId);

            if ($transport->cancellation_status === self::CANCELLATION_CONFIRMED) {
                return self::CANCELLATION_CONFIRMED;
            }

            $responseStatus = is_string($body['status'] ?? null)
                ? strtoupper(trim($body['status']))
                : '';
            if ($httpStatus === 200 && $responseStatus === 'CANCELLED' && $transport->status !== 'COMPLETED') {
                $from = $transport->status;
                $transport->update([
                    'status' => 'CANCELLED',
                    'cancellation_status' => self::CANCELLATION_CONFIRMED,
                    'cancellation_status_updated_at' => now(),
                    'status_updated_at' => now(),
                ]);
                if ($from !== 'CANCELLED') {
                    $this->history($transport, $from, 'CANCELLED', null, 'PARTNER', [
                        'cancellation_status' => self::CANCELLATION_CONFIRMED,
                    ]);
                }

                return self::CANCELLATION_CONFIRMED;
            }

            if ($httpStatus === 202
                && $responseStatus === 'CANCELLATION_PENDING'
                && $transport->status !== 'COMPLETED'
                && $transport->status !== 'CANCELLED') {
                $this->updateCancellationState(
                    $transport,
                    self::CANCELLATION_PENDING,
                    $transport->cancelled_reason,
                    null,
                    'PARTNER'
                );

                return self::CANCELLATION_PENDING;
            }

            $this->updateCancellationState(
                $transport,
                self::CANCELLATION_BLOCKED_REVIEW,
                $transport->cancelled_reason,
                null,
                'PARTNER'
            );

            return self::CANCELLATION_BLOCKED_REVIEW;
        });
    }

    public function markCancellationForReview(int $transportId, string $entityType): void
    {
        if (! in_array($entityType, ['vrds_dispatch_cancel', 'vrds_dispatch_request'], true)) {
            return;
        }

        DB::transaction(function () use ($transportId, $entityType): void {
            $transport = TransportRequest::query()->lockForUpdate()->findOrFail($transportId);
            if ($transport->cancellation_status !== self::CANCELLATION_PENDING) {
                return;
            }
            if ($entityType === 'vrds_dispatch_request' && $transport->external_id) {
                return;
            }

            $this->updateCancellationState(
                $transport,
                self::CANCELLATION_BLOCKED_REVIEW,
                $transport->cancelled_reason,
                null,
                'SYSTEM'
            );
        });
    }

    public function applyPartnerStatus(IntegrationPartner $partner, array $data, string $requestId): array
    {
        if ($partner->code !== 'vrds') {
            return $this->error(403, 'partner_forbidden', 'This webhook is not authorized for this partner.');
        }
        $status = strtoupper($data['status']);
        if (! in_array($status, ['REQUESTED', 'ACCEPTED', 'DISPATCHED', 'ARRIVED', 'COMPLETED', 'CANCELLED'], true)) {
            return $this->error(422, 'invalid_status', 'Transport status is not supported.');
        }

        $transport = TransportRequest::query()
            ->where('external_id', $data['external_id'])
            ->lockForUpdate()
            ->first();
        if (! $transport) {
            return $this->error(404, 'external_id_not_found', 'The external transport reference was not found.');
        }

        $current = $transport->status;
        if ($current === $status) {
            $details = ['status_updated_at' => now()];
            if ($status === 'CANCELLED' && $transport->cancellation_status !== self::CANCELLATION_CONFIRMED) {
                $details['cancellation_status'] = self::CANCELLATION_CONFIRMED;
                $details['cancellation_status_updated_at'] = now();
            }
            if (array_key_exists('vehicle_ref', $data)) {
                $details['vehicle_ref'] = $data['vehicle_ref'];
            }
            if (array_key_exists('eta_at', $data)) {
                $details['eta_at'] = $data['eta_at'];
            }
            if (count($details) > 1) {
                $transport->update($details);
            }

            return ['status' => 200, 'body' => ['success' => true, 'data' => ['status' => $status]]];
        }
        if (! in_array($status, self::TRANSITIONS[$current] ?? [], true)) {
            IntegrationLog::create([
                'integration' => 'vrds',
                'event' => 'DISPATCH_STATUS_REJECTED',
                'status' => 'FAILURE',
                'metadata' => ['external_id' => $data['external_id'], 'from_status' => $current, 'to_status' => $status],
                'request_id' => $requestId,
                'integration_partner_id' => $partner->id,
                'status_code' => 409,
            ]);

            return $this->error(409, 'invalid_status_transition', 'The transport status transition is not allowed.');
        }
        if ($current === 'ARRIVED' && $status === 'CANCELLED'
            && $transport->cancellation_status !== self::CANCELLATION_PENDING) {
            IntegrationLog::create([
                'integration' => 'vrds',
                'event' => 'DISPATCH_STATUS_REJECTED',
                'status' => 'FAILURE',
                'metadata' => ['external_id' => $data['external_id'], 'from_status' => $current, 'to_status' => $status],
                'request_id' => $requestId,
                'integration_partner_id' => $partner->id,
                'status_code' => 409,
            ]);

            return $this->error(409, 'invalid_status_transition', 'The transport status transition is not allowed.');
        }

        $attributes = ['status' => $status, 'status_updated_at' => now()];
        if ($status === 'CANCELLED') {
            $attributes['cancellation_status'] = self::CANCELLATION_CONFIRMED;
            $attributes['cancellation_status_updated_at'] = now();
        }
        if (array_key_exists('vehicle_ref', $data)) {
            $attributes['vehicle_ref'] = $data['vehicle_ref'];
        }
        if (array_key_exists('eta_at', $data)) {
            $attributes['eta_at'] = $data['eta_at'];
        }
        $transport->update($attributes);
        $this->history($transport, $current, $status, null, 'PARTNER');
        if (in_array($status, ['DISPATCHED', 'ARRIVED'], true)) {
            $this->notifyStatus($transport, $status);
        }

        return ['status' => 200, 'body' => ['success' => true, 'data' => ['status' => $status]]];
    }

    public function applyMockStatus(TransportRequest $transport, array $callback): void
    {
        $partner = IntegrationPartner::query()->where('code', 'vrds')->firstOrFail();
        $eventId = (string) $callback['event_id'];
        DB::transaction(function () use ($partner, $callback, $eventId): void {
            $existing = IntegrationEvent::query()
                ->where('integration_partner_id', $partner->id)
                ->where('event_id', $eventId)
                ->lockForUpdate()
                ->first();
            if ($existing) {
                return;
            }

            $result = $this->applyPartnerStatus($partner, $callback, $eventId);
            IntegrationEvent::create([
                'integration_partner_id' => $partner->id,
                'event_id' => $eventId,
                'response_status' => $result['status'],
                'response_body' => $result['body'],
                'processed_at' => now(),
            ]);
        });
    }

    public function recordOutboundAccepted(TransportRequest $transport, string $status): void
    {
        if (! in_array($status, ['REQUESTED', 'ACCEPTED'], true) || $transport->status === $status) {
            return;
        }
        $from = $transport->status;
        if (! in_array($status, self::TRANSITIONS[$from] ?? [], true)) {
            return;
        }
        $transport->update(['status' => $status, 'status_updated_at' => now()]);
        $this->history($transport, $from, $status, null, 'PARTNER');
    }

    private function enqueue(TransportRequest $transport, string $entityType, array $reference): void
    {
        try {
            $partner = IntegrationPartner::query()->where('code', 'vrds')->where('active', true)->firstOrFail();
            if ($entityType === 'vrds_dispatch_request') {
                app(IntegrationReferenceMapService::class)->for($partner, 'transport_request', (int) $transport->id);
            }
            app(IntegrationOutboxService::class)->enqueue($partner->code, $entityType, (int) $transport->id, $reference);
        } catch (\Throwable $exception) {
            Log::warning('VRDS transport delivery could not be queued; local transport request was retained.', [
                'transport_request_id' => $transport->id,
                'error' => Str::limit($exception->getMessage(), 250),
            ]);
        }
    }

    private function erPriority(ErVisit $visit): string
    {
        $assessment = $visit->triageAssessments()->latest('triaged_at')->first();
        $severity = strtolower(trim((string) $assessment?->severity_category));
        $level = strtoupper(trim((string) ($assessment?->final_level ?: $assessment?->priority)));
        if (in_array($level, ['LEVEL_1', 'LEVEL 1', 'EMERGENCY'], true)
            || $visit->queue?->priority === 'Level 1') {
            return 'EMERGENCY';
        }
        if (in_array($level, ['LEVEL_2', 'LEVEL 2', 'URGENT'], true)
            || $visit->queue?->priority === 'Level 2') {
            return 'URGENT';
        }
        if (str_starts_with($severity, 'severe')) {
            return 'EMERGENCY';
        }
        if ($severity === 'urgent') {
            return 'URGENT';
        }

        return 'ROUTINE';
    }

    private function updateCancellationState(
        TransportRequest $transport,
        string $state,
        ?string $reason,
        ?int $actorId,
        string $source
    ): void {
        $transport->update([
            'cancellation_status' => $state,
            'cancelled_reason' => $reason,
            'cancellation_requested_at' => $transport->cancellation_requested_at ?? now(),
            'cancellation_status_updated_at' => now(),
        ]);
        $this->history($transport, $transport->status, $transport->status, $actorId, $source, [
            'cancellation_status' => $state,
        ]);
    }

    private function history(
        TransportRequest $transport,
        ?string $from,
        string $to,
        ?int $actorId,
        string $source,
        ?array $metadata = null
    ): void
    {
        TransportRequestHistory::create([
            'transport_request_id' => $transport->id,
            'from_status' => $from,
            'to_status' => $to,
            'changed_by' => $actorId,
            'change_source' => $source,
            'metadata' => $metadata,
            'changed_at' => now(),
        ]);
    }

    private function notifyStatus(TransportRequest $transport, string $status): void
    {
        $module = $transport->source_type === 'er_visit' ? 'EERTS' : 'IBMS';
        if ($transport->requester) {
            $transport->requester->notify(new TransportStatusNotification($status, $transport->priority === 'EMERGENCY', $module));
        }
        if ($transport->priority === 'EMERGENCY') {
            $nurses = User::query()->where('is_active', true)
                ->whereHas('roles', fn ($query) => $query->where('name', 'nurse'))
                ->get();
            Notification::send($nurses, new TransportStatusNotification($status, true, $module));
        }
    }

    private function error(int $status, string $code, string $message): array
    {
        return [
            'status' => $status,
            'body' => [
                'success' => false,
                'code' => $code,
                'message' => $message,
            ],
        ];
    }
}
