<?php

namespace App\Services;

use App\Contracts\PartnerClient;
use App\Models\IntegrationPartner;
use Illuminate\Support\Str;

class MockPartnerClient implements PartnerClient
{
    public function send(
        IntegrationPartner $partner,
        string $path,
        array $payload,
        string $idempotencyKey,
        string $requestId
    ): array
    {
        if ($partner->code === 'vrds' && str_ends_with($path, '/cancel')) {
            return [
                'status' => 200,
                'body' => [
                    'success' => true,
                    'status' => 'CANCELLED',
                    'request_id' => $requestId,
                ],
            ];
        }

        if ($partner->code === 'vrds' && $path === '/dispatch-requests') {
            if (! is_array($payload['location_refs'] ?? null)
                || ! is_string($payload['location_refs']['origin'] ?? null)
                || ! is_string($payload['location_refs']['destination'] ?? null)) {
                throw new \InvalidArgumentException('VRDS mock dispatch requires origin and destination location refs.');
            }

            return [
                'status' => 202,
                'body' => [
                    'success' => true,
                    'external_id' => strtoupper($partner->code).'-'.substr($idempotencyKey, 0, 16),
                    'status' => 'ACCEPTED',
                    'location_refs' => $payload['location_refs'],
                    'mock_callbacks' => [
                        [
                            'event_id' => 'mock-'.$idempotencyKey.'-accepted',
                            'external_id' => strtoupper($partner->code).'-'.substr($idempotencyKey, 0, 16),
                            'status' => 'ACCEPTED',
                        ],
                        [
                            'event_id' => 'mock-'.$idempotencyKey.'-dispatched',
                            'external_id' => strtoupper($partner->code).'-'.substr($idempotencyKey, 0, 16),
                            'status' => 'DISPATCHED',
                            'vehicle_ref' => 'VRDS-MOCK-VEHICLE-01',
                            'eta_at' => now()->addMinutes(15)->toIso8601String(),
                        ],
                        [
                            'event_id' => 'mock-'.$idempotencyKey.'-arrived',
                            'external_id' => strtoupper($partner->code).'-'.substr($idempotencyKey, 0, 16),
                            'status' => 'ARRIVED',
                            'vehicle_ref' => 'VRDS-MOCK-VEHICLE-01',
                        ],
                        [
                            'event_id' => 'mock-'.$idempotencyKey.'-completed',
                            'external_id' => strtoupper($partner->code).'-'.substr($idempotencyKey, 0, 16),
                            'status' => 'COMPLETED',
                            'vehicle_ref' => 'VRDS-MOCK-VEHICLE-01',
                        ],
                    ],
                    'request_id' => $requestId,
                ],
            ];
        }

        return [
            'status' => 202,
            'body' => [
                'success' => true,
                'external_id' => strtoupper($partner->code).'-'.substr($idempotencyKey, 0, 16),
                'status' => 'RECEIVED',
                'request_id' => $requestId,
            ],
        ];
    }

    public function signedCallback(IntegrationPartner $partner, array $payload): array
    {
        $timestamp = (string) now()->timestamp;
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return [
            'body' => $body,
            'headers' => [
                'X-Partner-Code' => $partner->code,
                'X-Integration-Key' => config("integrations.partners.{$partner->code}.api_key"),
                'X-Webhook-Timestamp' => $timestamp,
                'X-Webhook-Signature' => hash_hmac('sha256', $timestamp.'.'.$body, $partner->webhook_signing_secret),
                'X-Event-Id' => (string) ($payload['event_id'] ?? \Illuminate\Support\Str::uuid()),
            ],
        ];
    }
}
