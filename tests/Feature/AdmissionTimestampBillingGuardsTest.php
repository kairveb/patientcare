<?php

namespace Tests\Feature;

use App\Models\Admission;
use App\Models\Bed;
use App\Models\BillingClearanceRequest;
use App\Models\ChargeRate;
use App\Models\EncounterBill;
use App\Models\IntegrationDisclosure;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationPartner;
use App\Models\Patient;
use App\Models\Role;
use App\Models\User;
use App\Services\BedManagementService;
use App\Services\BillingAggregationService;
use App\Services\DischargeSummaryService;
use App\Services\IntegrationPayloadFactory;
use Database\Seeders\HimsSeeder;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AdmissionTimestampBillingGuardsTest extends TestCase
{
    private const HUMAN_ROLES = ['patient', 'doctor', 'nurse', 'registration', 'admin', 'super-admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HimsSeeder::class);
    }

    public function test_pre_admission_preview_is_neutral_on_web_and_api_for_all_roles(): void
    {
        $actors = $this->actorsByRole();
        $requested = $this->admission(Admission::STATUS_REQUESTED);
        $approved = $this->admission(Admission::STATUS_APPROVED);
        $bed = Bed::query()->where('status', Bed::STATUS_AVAILABLE)->firstOrFail();
        app(BedManagementService::class)->reserveBed($approved, (int) $bed->id);

        foreach ([$requested, $approved] as $admission) {
            foreach (self::HUMAN_ROLES as $role) {
                $actor = $actors[$role];
                $pageStatus = in_array($role, ['doctor', 'nurse', 'registration', 'super-admin'], true) ? 200 : 403;
                $this->actingAs($actor)->get(route('admissions.show', $admission))->assertStatus($pageStatus);

                $apiResponse = $this->actingAs($actor)->getJson("/api/v1/admissions/{$admission->id}/billing-summary");
                if ($role !== 'super-admin') {
                    $apiResponse->assertForbidden();

                    continue;
                }

                $apiResponse->assertOk()
                    ->assertJsonPath('data.billing_state', 'NOT_ADMITTED')
                    ->assertJsonPath('data.message', 'Charges start when the patient is admitted.')
                    ->assertJsonPath('data.items', [])
                    ->assertJsonMissingPath('data.total')
                    ->assertJsonMissingPath('data.subtotal')
                    ->assertJsonMissingPath('data.currency');
            }
        }

        $this->actingAs($actors['super-admin'])
            ->get(route('admissions.show', $approved))
            ->assertOk()
            ->assertSee('Charges start when the patient is admitted.')
            ->assertDontSee('Statement not generated')
            ->assertDontSee('Generate / refresh statement')
            ->assertDontSee('1,200.00')
            ->assertDontSee('Cannot calculate bed charges');
    }

    public function test_admitted_transferred_and_discharged_missing_timestamps_fail_closed(): void
    {
        $billing = app(BillingAggregationService::class);
        foreach ([Admission::STATUS_ADMITTED, Admission::STATUS_TRANSFERRED, Admission::STATUS_DISCHARGED] as $status) {
            $admission = $this->admission($status, null);
            try {
                $billing->previewForAdmission($admission);
                $this->fail("Expected {$status} admission preview to fail closed.");
            } catch (ValidationException $exception) {
                $this->assertSame(
                    'Cannot calculate bed charges because the admission timestamp is missing.',
                    $exception->errors()['billing'][0]
                );
            }

            $this->actingAs($this->actorsByRole()['super-admin'])
                ->getJson("/api/v1/admissions/{$admission->id}/billing-summary")
                ->assertUnprocessable()
                ->assertJsonValidationErrors('billing');
        }
    }

    public function test_billing_generation_rejects_pre_admission_before_creating_a_bill_or_outbox_for_all_roles(): void
    {
        $actors = $this->actorsByRole();
        $admission = $this->admission(Admission::STATUS_APPROVED);

        foreach (self::HUMAN_ROLES as $role) {
            $actor = $actors[$role];
            $apiResponse = $this->actingAs($actor)->postJson("/api/v1/admissions/{$admission->id}/billing-statements");
            $webResponse = $this->actingAs($actor)
                ->from(route('admissions.show', $admission))
                ->post(route('billing.admissions.generate', $admission));

            if ($role === 'super-admin') {
                $this->assertSame(422, $apiResponse->getStatusCode(), "{$role}: ".$apiResponse->getContent());
                $apiResponse->assertJsonValidationErrors('billing');
                $webResponse->assertRedirect(route('admissions.show', $admission))
                    ->assertSessionHasErrors('billing');
            } else {
                $apiResponse->assertForbidden();
                $webResponse->assertForbidden();
            }
        }

        $this->assertDatabaseCount('encounter_bills', 0);
        $this->assertDatabaseCount('integration_outbox', 0);
    }

    public function test_bed_repair_with_missing_timestamp_fails_on_web_and_api_for_all_roles(): void
    {
        $actors = $this->actorsByRole();
        foreach ([Admission::STATUS_ADMITTED, Admission::STATUS_TRANSFERRED] as $status) {
            $admission = $this->admission($status, null);
            $bed = Bed::query()->where('status', Bed::STATUS_AVAILABLE)->firstOrFail();

            foreach (self::HUMAN_ROLES as $role) {
                $actor = $actors[$role];
                $apiResponse = $this->actingAs($actor)->postJson("/api/v1/beds/{$bed->id}/assign", [
                    'admission_id' => $admission->id,
                ]);
                $webResponse = $this->actingAs($actor)
                    ->from(route('admissions.show', $admission))
                    ->post(route('admissions.admit', $admission), ['bed_id' => $bed->id]);

                if (in_array($role, ['registration', 'super-admin'], true)) {
                    $this->assertSame(422, $apiResponse->getStatusCode(), "{$status}/{$role}: ".$apiResponse->getContent());
                    $apiResponse->assertJsonValidationErrors('admitted_at');
                    $webResponse->assertRedirect(route('admissions.show', $admission))
                        ->assertSessionHasErrors('admitted_at');
                } else {
                    $apiResponse->assertForbidden();
                    $webResponse->assertForbidden();
                }
            }

            $this->assertSame(0, $admission->bedAssignments()->count());
            $this->assertSame(Bed::STATUS_AVAILABLE, $bed->fresh()->status);
        }
    }

    public function test_clearance_requires_admitted_at_before_creating_records_or_outbox_for_all_roles(): void
    {
        $actors = $this->actorsByRole();
        $doctor = User::query()->where('email', 'doctor@coor.test')->firstOrFail();
        foreach ([Admission::STATUS_ADMITTED, Admission::STATUS_TRANSFERRED] as $status) {
            $admission = $this->admission($status, null);
            $summary = app(DischargeSummaryService::class)->saveAdmission($admission, $doctor, [
                'final_diagnosis' => 'Resolved condition',
                'clinical_course' => 'Patient improved.',
                'discharge_instructions' => 'Follow up as advised.',
            ]);
            app(DischargeSummaryService::class)->approve($summary, $doctor);

            foreach (self::HUMAN_ROLES as $role) {
                $actor = $actors[$role];
                $apiResponse = $this->actingAs($actor)
                    ->postJson("/api/v1/admissions/{$admission->id}/billing-clearance-request");
                $webResponse = $this->actingAs($actor)
                    ->from(route('admissions.show', $admission))
                    ->post(route('admissions.billing-clearance.request', $admission));

                if (in_array($role, ['nurse', 'registration'], true)) {
                    $this->assertSame(422, $apiResponse->getStatusCode(), "{$status}/{$role}: ".$apiResponse->getContent());
                    $apiResponse->assertJsonValidationErrors('admitted_at');
                    $webResponse->assertRedirect(route('admissions.show', $admission))
                        ->assertSessionHasErrors('admitted_at');
                } else {
                    $apiResponse->assertForbidden();
                    $webResponse->assertForbidden();
                }
            }
        }

        $this->assertDatabaseCount('billing_clearance_requests', 0);
        $this->assertDatabaseCount('integration_outbox', 0);
    }

    public function test_bdms_payload_factory_rejects_a_stale_pre_admission_bill_before_disclosure(): void
    {
        $admission = $this->admission(Admission::STATUS_REQUESTED);
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $bill = EncounterBill::create([
            'statement_number' => 'BILL-TEST-'.uniqid(),
            'patient_id' => $admission->patient_id,
            'admission_id' => $admission->id,
            'status' => EncounterBill::STATUS_UNPAID,
            'currency' => 'PHP',
            'subtotal' => '1200.00',
            'total' => '1200.00',
            'source_fingerprint' => hash('sha256', 'stale-pre-admission-bill'),
            'generated_by' => User::query()->where('email', 'super-admin@coor.test')->value('id'),
            'generated_at' => now(),
        ]);
        $outbox = IntegrationOutbox::create([
            'integration_partner_id' => $partner->id,
            'entity_type' => 'billing_statement',
            'entity_id' => $bill->id,
            'payload_reference' => ['purpose' => 'billing_statement', 'version' => 'stale'],
            'status' => 'PENDING',
            'attempts' => 0,
            'idempotency_key' => 'stale-pre-admission-bill',
        ]);
        $disclosuresBefore = IntegrationDisclosure::query()->count();

        try {
            app(IntegrationPayloadFactory::class)->make($outbox);
            $this->fail('A BDMS payload must not be built for an unadmitted admission.');
        } catch (ValidationException $exception) {
            $this->assertSame('Charges start when the patient is admitted.', $exception->errors()['billing'][0]);
        }

        $this->assertSame($disclosuresBefore, IntegrationDisclosure::query()->count());
        $this->assertArrayNotHasKey('total', app(BillingAggregationService::class)->previewForAdmission($admission));
    }

    public function test_clearance_without_a_current_statement_is_rejected_before_records_or_outbox_for_all_roles(): void
    {
        $admission = $this->admission(Admission::STATUS_ADMITTED);
        $doctor = User::query()->where('email', 'doctor@coor.test')->firstOrFail();
        $summary = app(DischargeSummaryService::class)->saveAdmission($admission, $doctor, [
            'final_diagnosis' => 'Resolved condition',
            'clinical_course' => 'Patient improved.',
            'discharge_instructions' => 'Follow up as advised.',
        ]);
        app(DischargeSummaryService::class)->approve($summary, $doctor);
        $actors = $this->actorsByRole();
        $expectedMessage = 'A persisted, complete billing statement must be generated before requesting billing clearance.';

        foreach (self::HUMAN_ROLES as $role) {
            $actor = $actors[$role];
            if (in_array($role, ['nurse', 'registration'], true)) {
                $this->actingAs($actor)
                    ->get(route('admissions.show', $admission))
                    ->assertOk()
                    ->assertSee('Waiting for a current billing statement.')
                    ->assertDontSee('Request billing clearance');

                $this->actingAs($actor)
                    ->postJson("/api/v1/admissions/{$admission->id}/billing-clearance-request")
                    ->assertUnprocessable()
                    ->assertJsonValidationErrors('billing')
                    ->assertJsonPath('errors.billing.0', $expectedMessage);

                $this->actingAs($actor)
                    ->from(route('admissions.show', $admission))
                    ->post(route('admissions.billing-clearance.request', $admission))
                    ->assertRedirect(route('admissions.show', $admission))
                    ->assertSessionHasErrors('billing');
            } else {
                $this->actingAs($actor)
                    ->postJson("/api/v1/admissions/{$admission->id}/billing-clearance-request")
                    ->assertForbidden();

                $this->actingAs($actor)
                    ->post(route('admissions.billing-clearance.request', $admission))
                    ->assertForbidden();
            }
        }

        $this->assertDatabaseCount('billing_clearance_requests', 0);
        $this->assertDatabaseMissing('integration_outbox', ['entity_type' => 'billing_clearance']);
        $this->assertDatabaseMissing('integration_logs', ['status' => 'DEAD']);
        $this->assertDatabaseMissing('integration_logs', ['status' => 'FAILED']);
    }

    public function test_clearance_with_a_current_statement_has_the_same_role_access_on_web_and_api(): void
    {
        $admission = $this->admission(Admission::STATUS_ADMITTED);
        $doctor = User::query()->where('email', 'doctor@coor.test')->firstOrFail();
        $summary = app(DischargeSummaryService::class)->saveAdmission($admission, $doctor, [
            'final_diagnosis' => 'Resolved condition',
            'clinical_course' => 'Patient improved.',
            'discharge_instructions' => 'Follow up as advised.',
        ]);
        app(DischargeSummaryService::class)->approve($summary, $doctor);
        ChargeRate::create([
            'charge_code' => 'bed:default',
            'category' => ChargeRate::CATEGORY_BED_DAILY,
            'description' => 'Daily bed rate',
            'unit_amount' => 1200,
            'currency' => 'PHP',
            'active' => true,
        ]);
        app(BillingAggregationService::class)->generateForAdmission(
            $admission,
            User::query()->where('email', 'super-admin@coor.test')->firstOrFail()
        );
        $actors = $this->actorsByRole();
        $requestId = null;

        foreach (self::HUMAN_ROLES as $role) {
            $actor = $actors[$role];
            $apiResponse = $this->actingAs($actor)
                ->postJson("/api/v1/admissions/{$admission->id}/billing-clearance-request");
            $webResponse = $this->actingAs($actor)
                ->from(route('admissions.show', $admission))
                ->post(route('admissions.billing-clearance.request', $admission));

            if (in_array($role, ['nurse', 'registration'], true)) {
                $apiResponse->assertSuccessful()
                    ->assertJsonPath('data.status', 'REQUESTED');
                $webResponse->assertRedirect(route('admissions.show', $admission))
                    ->assertSessionHas('success');
                $requestId = $apiResponse->json('data.id');
            } else {
                $apiResponse->assertForbidden();
                $webResponse->assertForbidden();
            }
        }

        $this->assertNotNull($requestId);
        $this->assertSame(1, BillingClearanceRequest::query()->where('admission_id', $admission->id)->count());
        $this->assertDatabaseHas('integration_outbox', [
            'entity_type' => 'billing_clearance',
            'entity_id' => $requestId,
        ]);
    }

    public function test_bdms_payload_rejects_an_outdated_admission_statement(): void
    {
        $admission = $this->admission(Admission::STATUS_ADMITTED);
        ChargeRate::create([
            'charge_code' => 'bed:default',
            'category' => ChargeRate::CATEGORY_BED_DAILY,
            'description' => 'Daily bed rate',
            'unit_amount' => 1200,
            'currency' => 'PHP',
            'active' => true,
        ]);
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $bill = EncounterBill::create([
            'statement_number' => 'BILL-TEST-'.uniqid(),
            'patient_id' => $admission->patient_id,
            'admission_id' => $admission->id,
            'status' => EncounterBill::STATUS_UNPAID,
            'currency' => 'PHP',
            'subtotal' => '1200.00',
            'total' => '1200.00',
            'source_fingerprint' => hash('sha256', 'outdated-statement'),
            'generated_by' => User::query()->where('email', 'super-admin@coor.test')->value('id'),
            'generated_at' => now(),
        ]);
        $outbox = IntegrationOutbox::create([
            'integration_partner_id' => $partner->id,
            'entity_type' => 'billing_statement',
            'entity_id' => $bill->id,
            'payload_reference' => ['purpose' => 'billing_statement', 'version' => 'outdated'],
            'status' => 'PENDING',
            'attempts' => 0,
            'idempotency_key' => 'outdated-admission-statement',
        ]);
        $disclosuresBefore = IntegrationDisclosure::query()->count();

        try {
            app(IntegrationPayloadFactory::class)->make($outbox);
            $this->fail('A stale BDMS admission statement must not be sent.');
        } catch (ValidationException $exception) {
            $this->assertSame(
                'The billing statement is incomplete or out of date and cannot be sent to BDMS.',
                $exception->errors()['billing'][0]
            );
        }

        $this->assertSame($disclosuresBefore, IntegrationDisclosure::query()->count());
    }

    private function admission(string $status, mixed $admittedAt = 'now'): Admission
    {
        $doctor = User::query()->where('email', 'doctor@coor.test')->firstOrFail();

        return Admission::create([
            'admission_number' => 'ADM-GUARD-'.uniqid(),
            'patient_id' => Patient::query()->firstOrFail()->id,
            'attending_provider_id' => $doctor->provider->id,
            'status' => $status,
            'admitted_at' => $admittedAt === 'now' ? now() : $admittedAt,
            'created_by' => $doctor->id,
        ]);
    }

    private function actorsByRole(): array
    {
        $actors = [];
        foreach (self::HUMAN_ROLES as $roleName) {
            $actor = User::factory()->create();
            $actor->roles()->attach(Role::query()->where('name', $roleName)->value('id'));
            $actors[$roleName] = $actor;
        }

        return $actors;
    }
}
