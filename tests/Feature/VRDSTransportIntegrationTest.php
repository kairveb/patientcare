<?php

namespace Tests\Feature;

use App\Jobs\DeliverIntegrationOutbox;
use App\Models\Admission;
use App\Models\ErVisit;
use App\Models\IntegrationDisclosure;
use App\Models\IntegrationEvent;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationPartner;
use App\Models\IntegrationReferenceMap;
use App\Models\Patient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TransportRequest;
use App\Models\User;
use App\Models\VRDSLocationReference;
use App\Services\IntegrationPayloadFactory;
use App\Services\TransportRequestService;
use Database\Seeders\AdminRoleSeeder;
use Database\Seeders\IntegrationPartnerSeeder;
use Database\Seeders\IntegrationRbacSeeder;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class VRDSTransportIntegrationTest extends TestCase
{
    private const ROLES = ['patient', 'doctor', 'nurse', 'registration', 'admin', 'super-admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->seed(AdminRoleSeeder::class);
        $this->seed(IntegrationRbacSeeder::class);
        $this->seed(\Database\Seeders\VRDSLocationReferenceSeeder::class);
        config()->set('integrations.mode', 'mock');
        $this->seed(IntegrationPartnerSeeder::class);
        IntegrationPartner::query()->where('code', 'vrds')->firstOrFail()->update([
            'active' => true,
            'api_key_hash' => Hash::make('test-vrds-secret'),
            'webhook_signing_secret' => 'webhook-secret-vrds',
            'allowed_abilities' => ['dispatch-status'],
        ]);
        Queue::fake();
    }

    public function test_mock_dispatch_payload_is_identifier_free_and_records_null_patient_disclosure(): void
    {
        $requester = $this->userWithRole('nurse');
        [$visit] = $this->sources();

        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
            'needs' => ['stretcher_required' => true],
        ], $requester);

        IntegrationReferenceMap::query()
            ->where('integration_partner_id', IntegrationPartner::query()->where('code', 'vrds')->value('id'))
            ->where('resource_type', 'transport_request')
            ->where('resource_id', $transport->id)
            ->update(['emr_reference' => 'TEST-CLINIC1-001']);

        $outbox = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_request')->firstOrFail();
        $payload = app(IntegrationPayloadFactory::class)->make($outbox, 'vrds-test-send-1');
        $this->assertSame('TEST-CLINIC1-001', $payload['request_ref']);
        $this->assertSame('ROUTINE', $payload['priority']);
        $this->assertSame('ER', $payload['pickup_zone']);
        $this->assertSame('OUTSIDE', $payload['destination_zone']);
        $this->assertSame(['origin' => 'DJNRMHS-ER-PICKUP', 'destination' => 'EXT-HOSP-016'], $payload['location_refs']);
        $this->assertSame(['stretcher_required' => true], $payload['needs']);
        $this->assertSame(1, $payload['passenger_count']);
        $this->assertSame(['request_ref', 'priority', 'pickup_zone', 'destination_zone', 'location_refs', 'needs', 'passenger_count'], array_keys($payload));
        $this->assertStringNotContainsString($visit->patient->first_name, json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($visit->patient->last_name, json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString($visit->patient->mrn, json_encode($payload, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('integration_disclosures', [
            'integration_partner_id' => $outbox->integration_partner_id,
            'patient_id' => null,
            'purpose' => 'patient transport dispatch',
            'request_id' => 'vrds-test-send-1',
        ]);
        $this->assertContains('location_refs.origin', IntegrationDisclosure::query()
            ->where('request_id', 'vrds-test-send-1')
            ->value('fields_shared'));
        $this->assertContains('location_refs.destination', IntegrationDisclosure::query()
            ->where('request_id', 'vrds-test-send-1')
            ->value('fields_shared'));
        $this->assertInstanceOf(IntegrationDisclosure::class, IntegrationDisclosure::query()->where('request_id', 'vrds-test-send-1')->first());

        (new DeliverIntegrationOutbox((int) $outbox->id))->handle(app(IntegrationPayloadFactory::class));
        $this->assertSame('COMPLETED', $transport->fresh()->status);
        $this->assertSame(5, $transport->histories()->count());
        $this->assertNotNull($requester->notifications()->first());
        $this->assertStringNotContainsString($visit->patient->first_name, $requester->notifications()->first()->data['message']);
    }

    public function test_vrds_signed_events_are_authenticated_idempotent_and_transition_checked(): void
    {
        $requester = $this->userWithRole('nurse');
        $transport = TransportRequest::query()->create([
            'source_type' => 'er_visit',
            'source_id' => $this->sources()[0]->id,
            'priority' => 'URGENT',
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
            'needs' => [],
            'passenger_count' => 1,
            'status' => 'REQUESTED',
            'requested_by' => $requester->id,
        ]);
        $transport->update(['external_id' => 'VRDS-TEST-1']);
        $url = '/api/v1/integrations/vrds/webhooks/dispatch-status';
        $payload = [
            'event_id' => 'vrds-event-1',
            'external_id' => 'VRDS-TEST-1',
            'status' => 'ACCEPTED',
        ];

        $this->signedRequest($url, $payload)->assertOk();
        $this->signedRequest($url, $payload)->assertOk();
        $this->assertSame('ACCEPTED', $transport->fresh()->status);
        $this->assertSame(1, IntegrationEvent::query()->where('event_id', 'vrds-event-1')->count());
        $this->assertSame(1, $transport->histories()->count());

        $this->signedRequest($url, [
            ...$payload,
            'event_id' => 'vrds-invalid-transition',
            'status' => 'COMPLETED',
        ])->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
        $this->assertDatabaseHas('integration_logs', ['event' => 'DISPATCH_STATUS_REJECTED', 'status' => 'FAILURE']);
        $this->signedRequest($url, [...$payload, 'event_id' => 'unknown-id', 'external_id' => 'unknown'])
            ->assertNotFound();

        $this->withHeaders(['X-Partner-Code' => 'vrds', 'X-Integration-Key' => 'invalid-key'])
            ->postJson($url, $payload)->assertUnauthorized();
        $partner = IntegrationPartner::query()->where('code', 'vrds')->firstOrFail();
        $partner->update(['allowed_abilities' => ['other-ability']]);
        $this->signedRequest($url, [...$payload, 'event_id' => 'wrong-ability'])->assertUnauthorized();
        $partner->update(['allowed_abilities' => ['dispatch-status']]);

        foreach (self::ROLES as $roleName) {
            $human = $this->userWithRole($roleName);
            $this->withHeaders(['Authorization' => 'Bearer '.$human->createToken('human-api-token')->plainTextToken])
                ->postJson($url, [...$payload, 'event_id' => 'human-token-'.$roleName])->assertUnauthorized();
        }
        $this->withHeaders([])->call('POST', $url, [], [], [], [
            'HTTP_X_PARTNER_CODE' => 'vrds',
            'HTTP_X_INTEGRATION_KEY' => 'test-vrds-secret',
            'HTTP_X_WEBHOOK_TIMESTAMP' => (string) now()->timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => 'invalid-signature',
            'CONTENT_TYPE' => 'application/json',
        ], json_encode([...$payload, 'event_id' => 'bad-signature'], JSON_THROW_ON_ERROR))->assertUnauthorized();
    }

    public function test_api_transport_roles_match_the_web_controls_for_all_six_roles(): void
    {
        [$visit, $admission] = $this->sources();
        $list = '/api/v1/transport-requests';
        foreach (self::ROLES as $roleName) {
            $user = $this->userWithRole($roleName);
            $allowedToView = in_array($roleName, ['doctor', 'nurse', 'registration', 'super-admin'], true);
            $this->actingAs($user)->getJson($list)->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->get(route('emergency.show', $visit))->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->get(route('admissions.show', $admission))->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->getJson('/api/v1/emergency/queue')->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->getJson('/api/v1/emergency/visits/'.$visit->id)->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->getJson('/api/v1/admissions')->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->getJson('/api/v1/admissions/'.$admission->id)->assertStatus($allowedToView ? 200 : 403);

            $allowedToRequest = in_array($roleName, ['nurse', 'registration', 'super-admin'], true);
            $payload = [
                'source_type' => 'er_visit',
                'source_id' => $visit->id,
                'pickup_zone' => 'ER',
                'destination_zone' => 'WARD',
            ];
            $this->actingAs($user)->postJson($list, $payload)->assertStatus($allowedToRequest ? 201 : 403);
            $webRequest = $this->actingAs($user)->post(route('emergency.transport-requests.store', $visit), [
                'pickup_zone' => 'ER',
                'destination_zone' => 'WARD',
            ]);
            $webRequest->assertStatus($allowedToRequest ? 302 : 403);

            $admissionPayload = [
                'source_type' => 'admission',
                'source_id' => $admission->id,
                'priority' => 'ROUTINE',
                'pickup_zone' => 'WARD',
                'destination_zone' => 'MAIN_ENTRANCE',
            ];
            $this->actingAs($user)->postJson($list, $admissionPayload)->assertStatus($allowedToRequest ? 201 : 403);
            $webAdmissionRequest = $this->actingAs($user)->post(route('admissions.transport-requests.store', $admission), [
                'priority' => 'ROUTINE',
                'pickup_zone' => 'WARD',
                'destination_zone' => 'MAIN_ENTRANCE',
            ]);
            $webAdmissionRequest->assertStatus($allowedToRequest ? 302 : 403);
        }

        $patient = $this->userWithRole('patient');
        $this->actingAs($patient)->getJson($list)->assertForbidden();
        $this->actingAs($patient)->postJson($list, [
            'source_type' => 'admission',
            'source_id' => $admission->id,
            'priority' => 'ROUTINE',
            'pickup_zone' => 'WARD',
            'destination_zone' => 'MAIN_ENTRANCE',
        ])->assertForbidden();
    }

    public function test_transport_show_and_cancel_api_and_web_routes_use_the_same_role_rules(): void
    {
        [$visit, $admission] = $this->sources();
        $transport = TransportRequest::query()->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'priority' => 'ROUTINE',
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
            'needs' => [],
            'passenger_count' => 1,
            'status' => 'REQUESTED',
        ]);
        foreach (self::ROLES as $roleName) {
            $user = $this->userWithRole($roleName);
            $allowedToView = in_array($roleName, ['doctor', 'nurse', 'registration', 'super-admin'], true);
            $allowedToCancel = in_array($roleName, ['nurse', 'registration', 'super-admin'], true);
            $this->actingAs($user)->getJson('/api/v1/transport-requests/'.$transport->id)
                ->assertStatus($allowedToView ? 200 : 403);
            $this->actingAs($user)->postJson('/api/v1/transport-requests/'.$transport->id.'/cancel')
                ->assertStatus($allowedToCancel ? 200 : 403);
            $this->actingAs($user)->post(route('transport-requests.cancel', $transport))
                ->assertStatus($allowedToCancel ? 302 : 403);
        }

        $permission = Permission::query()->where('name', 'request-patient-transport')->firstOrFail();
        Role::query()->where('name', 'super-admin')->firstOrFail()->permissions()->detach($permission->id);
        $superAdminWithoutTransportPermission = $this->userWithRole('super-admin');
        $this->actingAs($superAdminWithoutTransportPermission)->get(route('emergency.show', $visit))
            ->assertOk()
            ->assertDontSeeText('Request transport');
        $this->actingAs($superAdminWithoutTransportPermission)->get(route('admissions.show', $admission))
            ->assertOk()
            ->assertDontSeeText('Request transport');
        $this->actingAs($superAdminWithoutTransportPermission)->postJson('/api/v1/transport-requests', [
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
        ])->assertForbidden();
        $this->actingAs($superAdminWithoutTransportPermission)
            ->postJson('/api/v1/transport-requests/'.$transport->id.'/cancel')
            ->assertForbidden();
        $this->actingAs($superAdminWithoutTransportPermission)
            ->post(route('transport-requests.cancel', $transport))
            ->assertForbidden();
    }

    public function test_only_authorized_roles_see_request_controls_on_existing_er_and_admission_pages(): void
    {
        [$visit, $admission] = $this->sources();
        foreach (self::ROLES as $roleName) {
            $user = $this->userWithRole($roleName);
            $canRequest = in_array($roleName, ['nurse', 'registration', 'super-admin'], true);
            $erPage = $this->actingAs($user)->get(route('emergency.show', $visit));
            $admissionPage = $this->actingAs($user)->get(route('admissions.show', $admission));
            if (in_array($roleName, ['patient', 'admin'], true)) {
                $erPage->assertForbidden();
                $admissionPage->assertForbidden();

                continue;
            }
            $erPage->assertOk();
            $admissionPage->assertOk();
            if ($canRequest) {
                $erPage->assertSeeText('Request transport');
                $admissionPage->assertSeeText('Request transport');
            } else {
                $erPage->assertDontSeeText('Request transport');
                $admissionPage->assertDontSeeText('Request transport');
            }
        }
    }

    public function test_transport_status_blocks_are_visible_only_to_the_existing_page_view_roles(): void
    {
        [$visit, $admission] = $this->sources();
        foreach ([
            ['source_type' => 'er_visit', 'source_id' => $visit->id],
            ['source_type' => 'admission', 'source_id' => $admission->id],
        ] as $source) {
            TransportRequest::query()->create($source + [
                'priority' => 'ROUTINE',
                'pickup_zone' => $source['source_type'] === 'er_visit' ? 'ER' : 'WARD',
                'destination_zone' => 'MAIN_ENTRANCE',
                'needs' => [],
                'passenger_count' => 1,
                'status' => 'REQUESTED',
                'cancellation_status' => 'PENDING',
            ]);
        }

        foreach (self::ROLES as $roleName) {
            $user = $this->userWithRole($roleName);
            $allowed = in_array($roleName, ['doctor', 'nurse', 'registration', 'super-admin'], true);
            $erPage = $this->actingAs($user)->get(route('emergency.show', $visit));
            $admissionPage = $this->actingAs($user)->get(route('admissions.show', $admission));
            if ($allowed) {
                $erPage->assertOk()->assertSeeText('Status: REQUESTED')->assertSeeText('Cancellation pending Fleet confirmation.');
                $admissionPage->assertOk()->assertSeeText('Status: REQUESTED')->assertSeeText('Cancellation pending Fleet confirmation.');
            } else {
                $erPage->assertForbidden();
                $admissionPage->assertForbidden();
            }
        }
    }

    public function test_request_role_without_transport_permission_cannot_see_or_use_the_control(): void
    {
        [$visit] = $this->sources();
        $nurse = $this->userWithRole('nurse');
        $permission = \App\Models\Permission::query()->where('name', 'request-patient-transport')->firstOrFail();
        $nurse->roles()->firstOrFail()->permissions()->detach($permission->id);

        $this->actingAs($nurse)->get(route('emergency.show', $visit))
            ->assertOk()
            ->assertDontSeeText('Request transport');
        $this->actingAs($nurse)->post(route('emergency.transport-requests.store', $visit), [
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
        ])->assertForbidden();
        $this->actingAs($nurse)->postJson('/api/v1/transport-requests', [
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
        ])->assertForbidden();
    }

    public function test_free_text_or_unknown_need_flags_are_rejected_and_never_sent(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();

        $this->actingAs($nurse)->postJson('/api/v1/transport-requests', [
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'OUTSIDE',
            'destination_zone' => 'ER',
            'needs' => ['address' => 'Synthetic outside address'],
        ])->assertUnprocessable();

        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'OUTSIDE',
            'destination_zone' => 'ER',
            'external_location_ref_id' => $this->externalHospitalId('016'),
            'needs' => ['address' => 'Synthetic outside address', 'wheelchair' => true],
        ], $nurse);
        $this->assertSame(['wheelchair' => true], $transport->needs);
    }

    public function test_internal_transfers_are_kept_local_and_not_forwarded_to_fleet(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
        ], $nurse);

        $this->assertSame('REQUESTED', $transport->status);
        $this->assertDatabaseMissing('integration_outbox', [
            'entity_type' => 'vrds_dispatch_request',
            'entity_id' => $transport->id,
        ]);
    }

    public function test_external_pickup_reverses_the_location_refs(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'OUTSIDE',
            'destination_zone' => 'ER',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $outbox = IntegrationOutbox::query()->where('entity_id', $transport->id)->firstOrFail();

        $payload = app(IntegrationPayloadFactory::class)->make($outbox);

        $this->assertSame([
            'origin' => 'EXT-HOSP-016',
            'destination' => 'DJNRMHS-ER-PICKUP',
        ], $payload['location_refs']);
    }

    public function test_unapproved_location_refs_block_live_delivery_without_retry_and_show_error(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $outbox = IntegrationOutbox::query()->where('entity_id', $transport->id)->firstOrFail();
        $this->configureLiveVrds();
        config()->set('integrations.vrds.block_unapproved_location_refs', true);

        (new DeliverIntegrationOutbox((int) $outbox->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('DEAD', $outbox->fresh()->status);
        $this->assertSame(1, $outbox->fresh()->attempts);
        $this->assertNull($outbox->fresh()->next_retry_at);
        $this->assertStringContainsString('not approved', $outbox->fresh()->last_error);
        $this->actingAs($nurse)->get(route('emergency.show', $visit))
            ->assertOk()
            ->assertSeeText('Fleet dispatch was not sent')
            ->assertSeeText('not approved');
    }

    public function test_deactivated_external_ref_is_dead_lettered_without_disclosure_or_retry(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $outbox = IntegrationOutbox::query()->where('entity_id', $transport->id)->firstOrFail();
        VRDSLocationReference::query()->whereKey($transport->external_location_ref_id)->update(['active' => false]);

        (new DeliverIntegrationOutbox((int) $outbox->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('DEAD', $outbox->fresh()->status);
        $this->assertNull($outbox->fresh()->next_retry_at);
        $this->assertStringContainsString('missing or inactive', $outbox->fresh()->last_error);
        $this->assertDatabaseMissing('integration_disclosures', [
            'integration_partner_id' => $outbox->integration_partner_id,
            'patient_id' => null,
        ]);
    }

    public function test_vrds_location_reference_command_audits_changes_and_validates_ref_format(): void
    {
        $admin = $this->userWithRole('super-admin');
        $actorOption = ['--actor-id' => $admin->id];

        $this->artisan('integrations:vrds-location-refs', [
            'action' => 'add',
            '--type' => 'external',
            '--facility-code' => 'TEST-123',
            '--fleet-ref' => 'EXT-LOC-TEST_123',
            '--label' => 'Test destination',
            ...$actorOption,
        ])->assertExitCode(0);
        $this->assertDatabaseHas('vrds_location_references', [
            'fleet_ref' => 'EXT-LOC-TEST_123',
            'active' => true,
            'approved' => false,
        ]);

        $this->artisan('integrations:vrds-location-refs', [
            'action' => 'add',
            '--type' => 'external',
            '--facility-code' => 'INVALID',
            '--fleet-ref' => 'invalid ref',
            '--label' => 'Invalid destination',
            ...$actorOption,
        ])->assertExitCode(1);

        $this->artisan('integrations:vrds-location-refs', [
            'action' => 'approve',
            'reference' => 'EXT-LOC-TEST_123',
            ...$actorOption,
        ])->assertExitCode(0);
        $this->artisan('integrations:vrds-location-refs', [
            'action' => 'deactivate',
            'reference' => 'EXT-LOC-TEST_123',
            ...$actorOption,
        ])->assertExitCode(0);
        $this->assertDatabaseHas('vrds_location_references', [
            'fleet_ref' => 'EXT-LOC-TEST_123',
            'active' => false,
            'approved' => true,
        ]);
        $this->assertDatabaseHas('audit_logs', [
            'action' => 'VRDS_LOCATION_REF_ADDED',
            'user_id' => $admin->id,
        ]);
    }

    public function test_partner_outage_does_not_block_local_er_or_admission_transport_requests(): void
    {
        IntegrationPartner::query()->where('code', 'vrds')->update(['active' => false]);
        $nurse = $this->userWithRole('nurse');
        [$visit, $admission] = $this->sources();

        $this->actingAs($nurse)->postJson('/api/v1/transport-requests', [
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
        ])->assertCreated();
        $this->actingAs($nurse)->postJson('/api/v1/transport-requests', [
            'source_type' => 'admission',
            'source_id' => $admission->id,
            'priority' => 'ROUTINE',
            'pickup_zone' => 'WARD',
            'destination_zone' => 'MAIN_ENTRANCE',
        ])->assertCreated();

        $this->assertSame(2, TransportRequest::query()->where('status', 'REQUESTED')->count());
        $this->assertSame(0, IntegrationOutbox::query()->count());
    }

    public function test_vrds_outbound_delivery_retries_and_dead_letters_and_local_cancel_uses_the_outbox(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $dispatch = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_request')->latest('id')->firstOrFail();
        config()->set('integrations.mode', 'live');
        config()->set('integrations.max_attempts', 2);
        IntegrationPartner::query()->where('code', 'vrds')->update([
            'mode' => 'live',
            'base_url' => null,
            'outbound_token' => null,
        ]);

        $job = new DeliverIntegrationOutbox((int) $dispatch->id);
        $job->handle(app(IntegrationPayloadFactory::class));
        $this->assertSame('FAILED', $dispatch->fresh()->status);
        $this->assertNotNull($dispatch->fresh()->next_retry_at);
        $dispatch->update(['next_retry_at' => now()->subSecond()]);
        $job->handle(app(IntegrationPayloadFactory::class));
        $this->assertSame('DEAD', $dispatch->fresh()->status);
        $this->assertSame('REQUESTED', $transport->fresh()->status);

        config()->set('integrations.mode', 'mock');
        IntegrationPartner::query()->where('code', 'vrds')->update(['active' => true, 'mode' => 'mock']);
        $transport->update(['external_id' => 'VRDS-CANCEL-1']);
        app(TransportRequestService::class)->cancel($transport, $nurse, 'Transport no longer needed');
        $this->assertSame('REQUESTED', $transport->fresh()->status);
        $this->assertSame('PENDING', $transport->fresh()->cancellation_status);
        $cancel = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_cancel')->firstOrFail();
        $cancelPayload = app(IntegrationPayloadFactory::class)->make($cancel, 'vrds-cancel-send');
        $this->assertSame(['request_ref'], array_keys($cancelPayload));
        (new DeliverIntegrationOutbox((int) $cancel->id))->handle(app(IntegrationPayloadFactory::class));
        $this->assertSame('SENT', $cancel->fresh()->status);
        $this->assertSame('CANCELLED', $transport->fresh()->status);
        $this->assertSame('CONFIRMED', $transport->fresh()->cancellation_status);
    }

    public function test_unsent_transport_can_be_cancelled_locally_without_a_partner_cancel(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $dispatch = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_request')->firstOrFail();

        app(TransportRequestService::class)->cancel($transport, $nurse);

        $this->assertSame('CANCELLED', $transport->fresh()->status);
        $this->assertNull($transport->fresh()->cancellation_status);
        $this->assertSame('DEAD', $dispatch->fresh()->status);
        $this->assertDatabaseMissing('integration_outbox', ['entity_type' => 'vrds_dispatch_cancel']);

        (new DeliverIntegrationOutbox((int) $dispatch->id))->handle(app(IntegrationPayloadFactory::class));
        $this->assertSame('DEAD', $dispatch->fresh()->status);
    }

    public function test_in_flight_dispatch_is_cancelled_after_the_external_id_arrives(): void
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $dispatch = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_request')->firstOrFail();
        $this->configureLiveVrds();

        Http::fake(function ($request) use ($nurse, $transport) {
            if (str_ends_with($request->url(), '/dispatch-requests')) {
                app(TransportRequestService::class)->cancel($transport, $nurse);

                return Http::response(['external_id' => 'VRDS-IN-FLIGHT', 'status' => 'ACCEPTED'], 202);
            }

            return Http::response(['status' => 'CANCELLED'], 200);
        });

        (new DeliverIntegrationOutbox((int) $dispatch->id))->handle(app(IntegrationPayloadFactory::class));

        $transport->refresh();
        $this->assertSame('SENT', $dispatch->fresh()->status, $dispatch->fresh()->last_error ?? '');
        $this->assertSame('ACCEPTED', $transport->status);
        $this->assertSame('PENDING', $transport->cancellation_status);
        $this->assertSame('VRDS-IN-FLIGHT', $transport->external_id);
        $cancel = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_cancel')->firstOrFail();

        (new DeliverIntegrationOutbox((int) $cancel->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('SENT', $cancel->fresh()->status, $cancel->fresh()->last_error ?? '');
        $this->assertSame('CANCELLED', $transport->fresh()->status);
        $this->assertSame('CONFIRMED', $transport->fresh()->cancellation_status);
        Http::assertSentCount(2);
    }

    public function test_cancel_responses_only_confirm_matching_http_200_cancelled_result(): void
    {
        [$nurse, $transport, $cancel] = $this->queuedCancellation();
        $this->configureLiveVrds();
        Http::fake(['*' => Http::response(['status' => 'CANCELLED'], 200)]);

        (new DeliverIntegrationOutbox((int) $cancel->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('SENT', $cancel->fresh()->status, $cancel->fresh()->last_error ?? '');
        $this->assertSame('CANCELLED', $transport->fresh()->status);
        $this->assertSame('CONFIRMED', $transport->fresh()->cancellation_status);
        $this->assertSame('SENT', $cancel->fresh()->status);
    }

    public function test_http_202_pending_keeps_dispatch_state_unchanged(): void
    {
        [$nurse, $transport, $cancel] = $this->queuedCancellation();
        $this->configureLiveVrds();
        Http::fake(['*' => Http::response(['status' => 'CANCELLATION_PENDING'], 202)]);

        (new DeliverIntegrationOutbox((int) $cancel->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('SENT', $cancel->fresh()->status, $cancel->fresh()->last_error ?? '');
        $this->assertSame('REQUESTED', $transport->fresh()->status);
        $this->assertSame('PENDING', $transport->fresh()->cancellation_status);
        $this->assertSame('SENT', $cancel->fresh()->status);
        $this->assertSame(0, $cancel->fresh()->attempts);
    }

    public function test_http_409_and_unexpected_success_responses_require_review_without_retry(): void
    {
        [$nurse, $transport, $cancel] = $this->queuedCancellation();
        $this->configureLiveVrds();
        Http::fake(['*' => Http::response(['status' => 'CANCELLED'], 409)]);

        (new DeliverIntegrationOutbox((int) $cancel->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('REQUESTED', $transport->fresh()->status);
        $this->assertSame('BLOCKED_REVIEW', $transport->fresh()->cancellation_status);
        $this->assertSame('SENT', $cancel->fresh()->status);
        $this->assertSame(0, $cancel->fresh()->attempts);

        [$nurse, $unexpectedTransport, $unexpectedCancel] = $this->queuedCancellation();
        $this->configureLiveVrds();
        Http::fake(['*' => Http::response(['status' => 'CANCELLATION_PENDING'], 200)]);

        (new DeliverIntegrationOutbox((int) $unexpectedCancel->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('REQUESTED', $unexpectedTransport->fresh()->status);
        $this->assertSame('BLOCKED_REVIEW', $unexpectedTransport->fresh()->cancellation_status);
        $this->assertSame('SENT', $unexpectedCancel->fresh()->status);
        $this->assertSame(0, $unexpectedCancel->fresh()->attempts);
    }

    public function test_signed_cancelled_webhook_confirms_pending_cancellation_from_arrived_only(): void
    {
        $transport = $this->arrivedTransport(['cancellation_status' => null]);
        $url = '/api/v1/integrations/vrds/webhooks/dispatch-status';

        $this->signedRequest($url, [
            'event_id' => 'arrived-cancel-without-request',
            'external_id' => $transport->external_id,
            'status' => 'CANCELLED',
        ])->assertStatus(409);
        $this->assertSame('ARRIVED', $transport->fresh()->status);

        $transport->update(['cancellation_status' => 'PENDING']);
        $this->signedRequest($url, [
            'event_id' => 'arrived-cancel-confirmed',
            'external_id' => $transport->external_id,
            'status' => 'CANCELLED',
        ])->assertOk();

        $this->assertSame('CANCELLED', $transport->fresh()->status);
        $this->assertSame('CONFIRMED', $transport->fresh()->cancellation_status);
    }

    private function sources(): array
    {
        $patient = Patient::factory()->create();
        $visit = ErVisit::query()->create([
            'visit_number' => 'ER-'.str()->uuid(),
            'patient_id' => $patient->id,
            'arrived_at' => now(),
            'chief_complaint' => 'Synthetic test case',
            'status' => 'ARRIVED',
        ]);
        $admission = Admission::query()->create([
            'admission_number' => 'ADM-'.str()->uuid(),
            'patient_id' => $patient->id,
            'status' => 'REQUESTED',
        ]);

        return [$visit, $admission];
    }

    private function userWithRole(string $name): User
    {
        $role = Role::query()->firstOrCreate(['name' => $name], ['label' => ucfirst($name)]);
        $user = User::factory()->create();
        $user->roles()->attach($role);

        return $user;
    }

    private function queuedCancellation(): array
    {
        $nurse = $this->userWithRole('nurse');
        [$visit] = $this->sources();
        $transport = app(TransportRequestService::class)->create([
            'source_type' => 'er_visit',
            'source_id' => $visit->id,
            'pickup_zone' => 'ER',
            'destination_zone' => 'OUTSIDE',
            'external_location_ref_id' => $this->externalHospitalId('016'),
        ], $nurse);
        $dispatch = IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_request')->latest('id')->firstOrFail();
        $transport->update(['external_id' => 'VRDS-'.str()->uuid()]);
        $dispatch->update(['status' => 'SENT']);

        app(TransportRequestService::class)->cancel($transport, $nurse);

        return [$nurse, $transport, IntegrationOutbox::query()->where('entity_type', 'vrds_dispatch_cancel')->latest('id')->firstOrFail()];
    }

    private function externalHospitalId(string $facilityCode): int
    {
        return (int) VRDSLocationReference::query()
            ->where('type', 'external')
            ->where('facility_code', $facilityCode)
            ->value('id');
    }

    private function arrivedTransport(array $attributes = []): TransportRequest
    {
        $transport = TransportRequest::query()->create($attributes + [
            'source_type' => 'er_visit',
            'source_id' => $this->sources()[0]->id,
            'priority' => 'ROUTINE',
            'pickup_zone' => 'ER',
            'destination_zone' => 'WARD',
            'needs' => [],
            'passenger_count' => 1,
            'status' => 'ARRIVED',
            'external_id' => 'VRDS-ARRIVED-'.str()->uuid(),
        ]);

        return $transport;
    }

    private function configureLiveVrds(): void
    {
        config()->set('integrations.mode', 'live');
        IntegrationPartner::query()->where('code', 'vrds')->firstOrFail()->update([
            'active' => true,
            'mode' => 'live',
            'base_url' => 'https://vrds.example.test',
            'outbound_token' => 'test-outbound-token',
        ]);
    }

    private function signedRequest(string $url, array $payload)
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;

        return $this->call('POST', $url, [], [], [], [
            'HTTP_X_PARTNER_CODE' => 'vrds',
            'HTTP_X_INTEGRATION_KEY' => 'test-vrds-secret',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'webhook-secret-vrds'),
            'HTTP_X_EVENT_ID' => $payload['event_id'],
            'CONTENT_TYPE' => 'application/json',
        ], $body);
    }
}
