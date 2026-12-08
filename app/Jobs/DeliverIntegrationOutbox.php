<?php

namespace App\Jobs;

use App\Models\IntegrationLog;
use App\Exceptions\PartnerRequestException;
use App\Models\IntegrationOutbox;
use App\Services\IntegrationPayloadFactory;
use App\Services\IntegrationReference;
use App\Services\MockPartnerClient;
use App\Services\HttpPartnerClient;
use App\Services\IntegrationModeResolver;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Throwable;

class DeliverIntegrationOutbox implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public readonly int $outboxId)
    {
    }

    public function handle(IntegrationPayloadFactory $payloads): void
    {
        $outbox = $this->claimOutbox();
        if (! $outbox) {
            return;
        }

        $requestId = (string) Str::uuid();
        try {
            if ($outbox->entity_type === 'emrs_discharge_summary'
                && ! $this->prepareEmrsDischargeDelivery($outbox)) {
                return;
            }

            $effectiveMode = app(IntegrationModeResolver::class)->effectiveModeFor($outbox->partner);
            $payload = $payloads->make($outbox, $requestId, $effectiveMode);
            $client = $effectiveMode === 'mock'
                ? app(MockPartnerClient::class)
                : app(HttpPartnerClient::class);
            $path = match ($outbox->entity_type) {
                'billing_statement', 'billing_clearance' => '/billing-statements',
                'admission_loa', 'care_request_loa' => '/loa-requests',
                'care_request_lis' => '/lab-orders',
                'care_request_ris' => '/imaging-orders',
                'prescription' => '/prescriptions',
                'emrs_encounter' => '/encounters',
                'emrs_discharge_summary' => '/discharge-summaries',
                'analytics_export' => '/exports',
                'sas_audit_event' => '/audit-events',
                'vrds_dispatch_request' => '/dispatch-requests',
                'vrds_dispatch_cancel' => '/dispatch-requests/'.rawurlencode((string) $outbox->payload_reference['external_id']).'/cancel',
                default => throw new \LogicException('Unsupported integration outbox entity.'),
            };
            $result = $client->send($outbox->partner, $path, $payload, $outbox->idempotency_key, $requestId);

            $cancellationOutcome = null;
            if ($outbox->entity_type === 'vrds_dispatch_cancel') {
                $cancellationOutcome = app(\App\Services\TransportRequestService::class)
                    ->applyCancellationResponse((int) $outbox->entity_id, $result['status'], $result['body']);
            } else {
                $this->storePartnerResponse($outbox, $result['body']);
            }

            $outbox->update(['status' => 'SENT', 'next_retry_at' => null, 'last_error' => null]);
            if ($outbox->entity_type === 'vrds_dispatch_request'
                && $effectiveMode === 'mock'
                && is_array($result['body']['mock_callbacks'] ?? null)) {
                $transport = \App\Models\TransportRequest::query()->find($outbox->entity_id);
                foreach ($result['body']['mock_callbacks'] as $callback) {
                    if ($transport) {
                        app(\App\Services\TransportRequestService::class)->applyMockStatus($transport, $callback);
                        $transport->refresh();
                    }
                }
            }
            IntegrationLog::create([
                'integration' => $outbox->partner->code,
                'event' => $path,
                'status' => match ($cancellationOutcome) {
                    'PENDING' => 'PENDING',
                    'BLOCKED_REVIEW' => 'REVIEW',
                    default => 'SUCCESS',
                },
                'metadata' => array_filter([
                    'request_id' => $requestId,
                    'outbox_id' => $outbox->id,
                    'cancellation_outcome' => $cancellationOutcome,
                ], static fn ($value) => $value !== null),
                'request_id' => $requestId,
                'integration_partner_id' => $outbox->integration_partner_id,
                'status_code' => $result['status'],
            ]);
        } catch (Throwable $exception) {
            Log::warning('Integration partner delivery failed; retry handling will continue asynchronously.', [
                'partner' => $outbox->partner->code,
                'outbox_id' => $outbox->id,
                'attempt' => $outbox->attempts + 1,
            ]);
            $attempts = $outbox->attempts + 1;
            $maxAttempts = max(1, (int) config('integrations.max_attempts', 8));
            $dead = $exception instanceof \Illuminate\Validation\ValidationException || $attempts >= $maxAttempts;
            $delay = min(3600, 30 * (2 ** min($attempts - 1, 7)));
            $outbox->update([
                'status' => $dead ? 'DEAD' : 'FAILED',
                'attempts' => $attempts,
                'next_retry_at' => $dead ? null : now()->addSeconds($delay),
                'last_error' => Str::limit(
                    $exception instanceof \Illuminate\Validation\ValidationException
                        ? collect($exception->errors())->flatten()->first()
                        : $exception->getMessage(),
                    1000
                ),
            ]);
            if ($outbox->entity_type === 'analytics_export' && $dead) {
                \App\Models\IntegrationExport::query()
                    ->whereKey($outbox->entity_id)
                    ->where('status', 'QUEUED')
                    ->update(['status' => 'FAILED']);
            }
            IntegrationLog::create([
                'integration' => $outbox->partner->code,
                'event' => 'OUTBOUND_DELIVERY',
                'status' => $dead ? 'DEAD' : 'FAILED',
                'metadata' => ['request_id' => $requestId, 'outbox_id' => $outbox->id],
                'request_id' => $requestId,
                'integration_partner_id' => $outbox->integration_partner_id,
                'status_code' => $exception instanceof PartnerRequestException ? $exception->statusCode : null,
            ]);
            if ($dead && in_array($outbox->entity_type, ['vrds_dispatch_cancel', 'vrds_dispatch_request'], true)) {
                app(\App\Services\TransportRequestService::class)
                    ->markCancellationForReview((int) $outbox->entity_id, $outbox->entity_type);
            }
            if (! $dead) {
                self::dispatch($outbox->id)->delay(now()->addSeconds($delay));
            }
        }
    }

    private function claimOutbox(): ?IntegrationOutbox
    {
        return DB::transaction(function (): ?IntegrationOutbox {
            $outbox = IntegrationOutbox::query()
                ->with('partner')
                ->lockForUpdate()
                ->findOrFail($this->outboxId);

            if (in_array($outbox->status, ['SENT', 'DEAD'], true)) {
                return null;
            }

            $isVrdsCancellationFlow = $outbox->partner->code === 'vrds'
                && in_array($outbox->entity_type, ['vrds_dispatch_request', 'vrds_dispatch_cancel'], true);
            if (! $isVrdsCancellationFlow) {
                return $outbox;
            }

            $staleSending = $outbox->status === 'SENDING'
                && $outbox->updated_at
                && $outbox->updated_at->lte(now()->subMinutes(2));
            if ($outbox->status === 'SENDING' && ! $staleSending) {
                return null;
            }
            if ($outbox->status === 'FAILED' && $outbox->next_retry_at?->isFuture()) {
                return null;
            }
            if (! in_array($outbox->status, ['PENDING', 'FAILED', 'SENDING'], true)) {
                return null;
            }

            if ($outbox->entity_type === 'vrds_dispatch_request') {
                $transport = \App\Models\TransportRequest::query()
                    ->lockForUpdate()
                    ->findOrFail($outbox->entity_id);
                if ($transport->status === 'CANCELLED'
                    && ! $transport->external_id
                    && $transport->cancellation_status !== 'PENDING') {
                    $outbox->update([
                        'status' => 'DEAD',
                        'last_error' => 'Cancelled before partner dispatch.',
                        'next_retry_at' => null,
                    ]);

                    return null;
                }
            }

            if ($outbox->entity_type === 'vrds_dispatch_cancel') {
                $transport = \App\Models\TransportRequest::query()
                    ->lockForUpdate()
                    ->findOrFail($outbox->entity_id);
                if (in_array($transport->cancellation_status, ['CONFIRMED', 'BLOCKED_REVIEW'], true)) {
                    $outbox->update([
                        'status' => 'DEAD',
                        'last_error' => 'Cancellation is already resolved or requires review.',
                        'next_retry_at' => null,
                    ]);

                    return null;
                }
            }

            $outbox->update(['status' => 'SENDING', 'next_retry_at' => null]);

            return $outbox->fresh('partner');
        });
    }

    private function storePartnerResponse(IntegrationOutbox $outbox, array $body): void
    {
        $externalId = $body['external_id'] ?? null;
        $status = strtoupper((string) ($body['status'] ?? 'RECEIVED'));
        if (in_array($outbox->entity_type, [
            'analytics_export',
            'sas_audit_event',
            'emrs_encounter',
            'emrs_discharge_summary',
        ], true)) {
            return;
        }
        if ($outbox->entity_type === 'care_request_lis' || $outbox->entity_type === 'care_request_ris') {
            if ($externalId) {
                \App\Models\CareRequest::query()->whereKey($outbox->entity_id)->update([
                    'external_id' => $externalId,
                    'external_partner_code' => $outbox->partner->code,
                    'partner_status' => in_array($status, ['ACCEPTED', 'IN_PROGRESS', 'RESULTED', 'CANCELLED', 'REJECTED'], true)
                        ? $status
                        : 'REQUESTED',
                    'partner_status_updated_at' => now(),
                    'accession_reference' => $body['accession_reference'] ?? $externalId,
                ]);
            }

            return;
        }
        if ($outbox->entity_type === 'prescription') {
            if ($externalId) {
                \App\Models\Prescription::query()->whereKey($outbox->entity_id)->update([
                    'external_id' => $externalId,
                    'partner_status' => in_array($status, ['ACCEPTED', 'REJECTED'], true) ? $status : 'SENT',
                    'partner_status_updated_at' => now(),
                ]);
            }

            return;
        }
        if ($outbox->entity_type === 'vrds_dispatch_request') {
            if (! is_string($externalId) || trim($externalId) === '') {
                throw new \UnexpectedValueException('VRDS dispatch response did not include an external request ID.');
            }
            $transport = \App\Models\TransportRequest::query()->find($outbox->entity_id);
            if ($transport) {
                if (! $transport->external_id) {
                    $transport->update(['external_id' => $externalId]);
                }
                app(\App\Services\TransportRequestService::class)->recordOutboundAccepted(
                    $transport,
                    in_array($status, ['REQUESTED', 'ACCEPTED'], true) ? $status : 'ACCEPTED'
                );
                $transport->refresh();
                app(\App\Services\TransportRequestService::class)->queuePartnerCancellation($transport);
            }

            return;
        }
        if ($outbox->entity_type === 'vrds_dispatch_cancel') {
            return;
        }
        if (! $externalId) {
            return;
        }

        match ($outbox->entity_type) {
            'billing_statement' => \App\Models\EncounterBill::query()->whereKey($outbox->entity_id)->update([
                'integration_external_id' => $externalId,
                'integration_status' => in_array($status, ['REQUESTED', 'RECEIVED'], true) ? $status : 'RECEIVED',
            ]),
            'billing_clearance' => \App\Models\BillingClearanceRequest::query()->whereKey($outbox->entity_id)->update([
                'integration_external_id' => $externalId,
                'integration_status' => in_array($status, ['REQUESTED', 'RECEIVED'], true) ? $status : 'RECEIVED',
            ]),
            'admission_loa' => \App\Models\Admission::query()->whereKey($outbox->entity_id)->update([
                'integration_external_id' => $externalId,
                'integration_status' => 'RECEIVED',
                'loa_status' => 'PENDING',
            ]),
            'care_request_loa' => \App\Models\CareRequest::query()->whereKey($outbox->entity_id)->update([
                'integration_external_id' => $externalId,
                'integration_status' => 'RECEIVED',
                'loa_status' => 'PENDING',
            ]),
        };
    }

    private function prepareEmrsDischargeDelivery(IntegrationOutbox $outbox): bool
    {
        $summary = \App\Models\DischargeSummary::query()
            ->with(['encounter', 'admission.encounter'])
            ->findOrFail($outbox->entity_id);
        $encounter = $summary->encounter ?? $summary->admission?->encounter;
        if (! $encounter) {
            $this->markEmrsDischargeDead(
                $outbox,
                'EMRS discharge summary was not sent because it has no linked encounter (direct ER discharges are unsupported).'
            );

            return false;
        }

        $encounterOutboxes = IntegrationOutbox::query()
            ->where('integration_partner_id', $outbox->integration_partner_id)
            ->where('entity_type', 'emrs_encounter')
            ->where('entity_id', $encounter->id)
            ->get();

        if ($encounterOutboxes->contains('status', 'SENT')) {
            return true;
        }

        if ($encounterOutboxes->isNotEmpty()
            && $encounterOutboxes->every(static fn (IntegrationOutbox $encounterOutbox): bool => $encounterOutbox->status === 'DEAD')) {
            $this->markEmrsDischargeDead(
                $outbox,
                'EMRS discharge summary was not sent because its encounter delivery is DEAD.'
            );

            return false;
        }

        if ($encounter->status === \App\Models\Encounter::STATUS_COMPLETED) {
            app(\App\Services\RoundTwoIntegrationService::class)->enqueueCompletedEncounter($encounter);
        }

        $retryAt = now()->addSeconds(30);
        $reason = $encounter->status === \App\Models\Encounter::STATUS_COMPLETED
            ? 'Waiting for the EMRS encounter delivery to be SENT before sending the discharge summary.'
            : 'Waiting for the encounter to be completed and delivered to EMRS before sending the discharge summary.';
        $outbox->update([
            'status' => 'PENDING',
            'next_retry_at' => $retryAt,
            'last_error' => $reason,
        ]);
        self::dispatch($outbox->id)->delay($retryAt);
        Log::info('EMRS discharge delivery deferred until its encounter is delivered.', [
            'outbox_id' => $outbox->id,
            'encounter_id' => $encounter->id,
            'reason' => $reason,
        ]);

        return false;
    }

    private function markEmrsDischargeDead(IntegrationOutbox $outbox, string $reason): void
    {
        $outbox->update([
            'status' => 'DEAD',
            'next_retry_at' => null,
            'last_error' => $reason,
        ]);
        Log::warning('EMRS discharge delivery was not sent.', [
            'outbox_id' => $outbox->id,
            'discharge_summary_id' => $outbox->entity_id,
            'reason' => $reason,
        ]);
    }
}
