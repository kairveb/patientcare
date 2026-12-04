<?php

namespace Tests\Feature;

use App\Jobs\DeliverIntegrationOutbox;
use App\Models\AuditLog;
use App\Models\IntegrationLog;
use App\Models\IntegrationOutbox;
use App\Models\IntegrationPartner;
use App\Models\Role;
use App\Models\User;
use App\Services\IntegrationModeResolver;
use App\Services\IntegrationPayloadFactory;
use Database\Seeders\HimsSeeder;
use Database\Seeders\IntegrationPartnerSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class IntegrationPartnerOperationsTest extends TestCase
{
    private const HUMAN_ROLES = ['patient', 'doctor', 'nurse', 'registration', 'admin', 'super-admin'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(HimsSeeder::class);
    }

    public function test_effective_mode_obeys_global_override_and_partner_mode(): void
    {
        $partner = new IntegrationPartner(['mode' => 'live']);
        $resolver = app(IntegrationModeResolver::class);

        config()->set('integrations.mode', 'mock');
        $this->assertSame('mock', $resolver->effectiveModeFor($partner));

        config()->set('integrations.mode', 'live');
        $partner->mode = 'mock';
        $this->assertSame('mock', $resolver->effectiveModeFor($partner));

        $partner->mode = 'live';
        $this->assertSame('live', $resolver->effectiveModeFor($partner));
    }

    public function test_outbox_delivery_uses_effective_mode_for_mock_and_live_partners(): void
    {
        config()->set('integrations.mode', 'live');
        Http::fake(['*' => Http::response(['success' => true, 'status' => 'RECEIVED'], 202)]);
        $partner = IntegrationPartner::query()->where('code', 'sas')->firstOrFail();
        $partner->forceFill([
            'mode' => 'mock',
            'active' => true,
            'base_url' => 'https://sas.example.test',
            'outbound_token' => 'rotated-token',
        ])->save();
        $mockOutbox = $this->sasOutbox($partner, 'mock-mode-outbox');

        (new DeliverIntegrationOutbox($mockOutbox->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('SENT', $mockOutbox->fresh()->status);
        Http::assertNothingSent();

        $partner->update(['mode' => 'live']);
        $liveOutbox = $this->sasOutbox($partner, 'live-mode-outbox');
        (new DeliverIntegrationOutbox($liveOutbox->id))->handle(app(IntegrationPayloadFactory::class));

        $this->assertSame('SENT', $liveOutbox->fresh()->status);
        Http::assertSent(fn ($request) => $request->url() === 'https://sas.example.test/audit-events'
            && $request->hasHeader('Authorization', 'Bearer rotated-token'));
    }

    public function test_mode_command_requires_live_configuration_and_is_audited_idempotently(): void
    {
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $partner->forceFill(['mode' => 'mock', 'base_url' => null, 'outbound_token' => null])->save();

        [$exitCode, $output] = $this->runCommand('integrations:partner-mode', [
            'partner' => 'bdms',
            'mode' => 'live',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Live mode requires a configured partner base URL and outbound token.', $output);
        $this->assertSame('mock', $partner->fresh()->mode);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'SET_INTEGRATION_PARTNER_MODE']);

        $partner->update(['base_url' => 'https://bdms.example.test']);
        [$exitCode, $output] = $this->runCommand('integrations:partner-mode', [
            'partner' => 'bdms',
            'mode' => 'live',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Live mode requires a configured partner base URL and outbound token.', $output);
        $this->assertSame('mock', $partner->fresh()->mode);

        $partner->update(['base_url' => null, 'outbound_token' => 'partner-token']);
        [$exitCode] = $this->runCommand('integrations:partner-mode', [
            'partner' => 'bdms',
            'mode' => 'live',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(1, $exitCode);
        $this->assertSame('mock', $partner->fresh()->mode);

        $partner->update([
            'base_url' => 'https://bdms.example.test',
            'outbound_token' => 'partner-token',
        ]);
        [$exitCode] = $this->runCommand('integrations:partner-mode', [
            'partner' => 'bdms',
            'mode' => 'live',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(0, $exitCode);
        [$exitCode, $output] = $this->runCommand('integrations:partner-mode', [
            'partner' => 'bdms',
            'mode' => 'live',
            '--actor-id' => $operator->id,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('already in live mode', $output);
        $this->assertSame(1, AuditLog::query()->where('action', 'SET_INTEGRATION_PARTNER_MODE')->count());
        $audit = AuditLog::query()->where('action', 'SET_INTEGRATION_PARTNER_MODE')->firstOrFail();
        $this->assertSame($operator->id, $audit->user_id);
        $this->assertSame('mock', $audit->metadata['old_mode']);
        $this->assertSame('live', $audit->metadata['new_mode']);
        $this->assertSame('bdms', $audit->metadata['partner']);
        $this->assertArrayHasKey('timestamp', $audit->metadata);
        $this->assertStringNotContainsString('partner-token', $audit->toJson());
    }

    public function test_mode_command_is_limited_to_an_active_super_admin_actor_for_all_six_roles(): void
    {
        foreach (self::HUMAN_ROLES as $roleName) {
            $actor = User::factory()->create();
            $actor->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());
            [$exitCode] = $this->runCommand('integrations:partner-mode', [
                'partner' => 'bdms',
                'mode' => 'mock',
                '--actor-id' => $actor->id,
            ]);

            $this->assertSame($roleName === 'super-admin' ? 0 : 1, $exitCode, $roleName);
        }
    }

    public function test_partner_url_command_validates_https_and_audits_only_hosts_idempotently(): void
    {
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $partner->update(['base_url' => 'https://old.partner.example.test/private-path']);
        $url = 'https://billing.partner.example.test/api/v1';

        [$exitCode, $output] = $this->runCommand('integrations:partner-url', [
            'partner' => 'bdms',
            'url' => $url,
            '--actor-id' => $operator->id,
        ]);

        $this->assertSame(0, $exitCode);
        $this->assertSame($url, $partner->fresh()->base_url);
        $this->assertStringNotContainsString($url, $output);
        $audit = AuditLog::query()->where('action', 'SET_INTEGRATION_PARTNER_URL')->firstOrFail();
        $this->assertSame($operator->id, $audit->user_id);
        $this->assertSame('bdms', $audit->metadata['partner']);
        $this->assertSame('old.partner.example.test', $audit->metadata['old_host']);
        $this->assertSame('billing.partner.example.test', $audit->metadata['new_host']);
        $this->assertArrayNotHasKey('url', $audit->metadata);
        $this->assertStringNotContainsString('/private-path', $audit->toJson());
        $this->assertStringNotContainsString('/api/v1', $audit->toJson());

        [$exitCode, $output] = $this->runCommand('integrations:partner-url', [
            'partner' => 'bdms',
            'url' => $url.'/',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('already configured', $output);
        $this->assertSame(1, AuditLog::query()->where('action', 'SET_INTEGRATION_PARTNER_URL')->count());
    }

    public function test_partner_url_command_rejects_unsafe_urls_unknown_partners_and_non_super_admins(): void
    {
        $operator = $this->superAdmin();
        $unsafeUrls = [
            'http://partner.example.test',
            'https://localhost',
            'https://sub.localhost',
            'https://127.0.0.1',
            'https://10.2.3.4',
            'https://172.16.0.1',
            'https://192.168.1.1',
            'https://[::1]',
            'https://[fd00::1]',
            'https://[fe80::1]',
            'https://127.1',
            'https://2130706433',
            'https://patientaccess.djnrmhs.com',
            'https://user:password@partner.example.test',
            'https://partner.example.test/path?token=hidden',
            'not-a-url',
        ];

        foreach ($unsafeUrls as $url) {
            [$exitCode, $output] = $this->runCommand('integrations:partner-url', [
                'partner' => 'bdms',
                'url' => $url,
                '--actor-id' => $operator->id,
            ]);
            $this->assertSame(1, $exitCode, $url);
            $this->assertStringContainsString('Base URL must be a valid HTTPS URL', $output, $url);
        }

        [$exitCode] = $this->runCommand('integrations:partner-url', [
            'partner' => 'not-a-partner',
            'url' => 'https://partner.example.test',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(1, $exitCode);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'SET_INTEGRATION_PARTNER_URL']);

        foreach (self::HUMAN_ROLES as $roleName) {
            $actor = User::factory()->create();
            $actor->roles()->attach(Role::query()->where('name', $roleName)->firstOrFail());
            [$exitCode] = $this->runCommand('integrations:partner-url', [
                'partner' => 'bdms',
                'url' => 'https://partner.example.test',
                '--actor-id' => $actor->id,
            ]);
            $this->assertSame($roleName === 'super-admin' ? 0 : 1, $exitCode, $roleName);
        }
    }

    public function test_rotation_command_is_limited_to_an_active_super_admin_actor_for_all_six_roles(): void
    {
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $oldHash = Hash::make('unchanged-api-key');
        $partner->update(['api_key_hash' => $oldHash]);

        foreach (self::HUMAN_ROLES as $roleName) {
            $actor = User::factory()->create();
            $actor->roles()->attach(Role::query()->where('name', $roleName)->value('id'));
            [$exitCode] = $this->runCommand('integrations:partner-rotate', [
                'partner' => 'bdms',
                '--type' => 'api-key',
                '--actor-id' => $actor->id,
            ]);

            $this->assertSame($roleName === 'super-admin' ? 0 : 1, $exitCode, $roleName);
            if ($roleName !== 'super-admin') {
                $this->assertSame($oldHash, $partner->fresh()->api_key_hash);
            }
        }
    }

    public function test_api_key_rotation_invalidates_the_old_key_and_keeps_secret_out_of_logs(): void
    {
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $partner->forceFill([
            'active' => true,
            'allowed_abilities' => ['integration-status-read'],
            'api_key_hash' => Hash::make('old-api-key'),
        ])->save();
        Log::spy();

        [$exitCode, $output] = $this->runCommand('integrations:partner-rotate', [
            'partner' => 'bdms',
            '--type' => 'api-key',
            '--actor-id' => $operator->id,
        ]);

        $this->assertSame(0, $exitCode);
        preg_match('/New api-key for bdms \(shown once\): ([A-Za-z0-9]+)/', $output, $matches);
        $this->assertNotEmpty($matches[1] ?? null);
        $newKey = $matches[1];
        $this->assertSame(1, substr_count($output, $newKey));
        $this->assertTrue(Hash::check($newKey, $partner->fresh()->api_key_hash));
        $this->assertDatabaseMissing('audit_logs', ['metadata->credential' => $newKey]);

        $this->withHeaders(['X-Partner-Code' => 'bdms', 'X-Integration-Key' => 'old-api-key'])
            ->getJson('/api/v1/integrations/partner/status')
            ->assertUnauthorized();
        $this->withHeaders(['X-Partner-Code' => 'bdms', 'X-Integration-Key' => $newKey])
            ->getJson('/api/v1/integrations/partner/status')
            ->assertOk();

        $loggedData = AuditLog::query()->get()->toJson().IntegrationLog::query()->get()->toJson();
        $this->assertStringNotContainsString($newKey, $loggedData);
        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('warning');
        Log::shouldNotHaveReceived('error');
    }

    public function test_webhook_secret_rotation_rejects_old_signatures_and_accepts_new_signatures(): void
    {
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $partner->forceFill([
            'active' => true,
            'allowed_abilities' => ['webhook-payment-status'],
            'api_key_hash' => Hash::make('stable-api-key'),
            'webhook_signing_secret' => 'old-webhook-secret',
        ])->save();

        [$exitCode, $output] = $this->runCommand('integrations:partner-rotate', [
            'partner' => 'bdms',
            '--type' => 'webhook-secret',
            '--actor-id' => $operator->id,
        ]);
        $this->assertSame(0, $exitCode);
        preg_match('/New webhook-secret for bdms \(shown once\): ([A-Fa-f0-9]+)/', $output, $matches);
        $this->assertNotEmpty($matches[1] ?? null);
        $newSecret = $matches[1];

        $payload = ['event_id' => 'rotated-secret-event', 'external_id' => 'unknown', 'status' => 'UNPAID'];
        $body = json_encode($payload, JSON_THROW_ON_ERROR);
        $timestamp = (string) now()->timestamp;
        $headers = [
            'HTTP_X_PARTNER_CODE' => 'bdms',
            'HTTP_X_INTEGRATION_KEY' => 'stable-api-key',
            'HTTP_X_WEBHOOK_TIMESTAMP' => $timestamp,
            'HTTP_X_EVENT_ID' => $payload['event_id'],
            'CONTENT_TYPE' => 'application/json',
        ];

        $oldSignatureResponse = $this->call('POST', '/api/v1/integrations/bdms/webhooks/payment-status', [], [], [], $headers + [
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, 'old-webhook-secret'),
        ], $body);
        $oldSignatureResponse->assertUnauthorized();

        $newSignatureResponse = $this->call('POST', '/api/v1/integrations/bdms/webhooks/payment-status', [], [], [], $headers + [
            'HTTP_X_WEBHOOK_SIGNATURE' => hash_hmac('sha256', $timestamp.'.'.$body, $newSecret),
        ], $body);
        $newSignatureResponse->assertNotFound();

        $auditJson = AuditLog::query()->where('action', 'ROTATE_INTEGRATION_CREDENTIAL')->get()->toJson();
        $this->assertStringNotContainsString($newSecret, $auditJson);
    }

    public function test_outbound_token_is_hidden_and_rotation_replaces_the_token_used_by_live_delivery(): void
    {
        config()->set('integrations.mode', 'live');
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'sas')->firstOrFail();
        $partner->forceFill([
            'active' => true,
            'mode' => 'live',
            'base_url' => 'https://sas.example.test',
            'outbound_token' => 'old-outbound-token',
        ])->save();
        Http::fake(['*' => Http::response(['success' => true, 'status' => 'RECEIVED'], 202)]);

        $this->artisan('integrations:partner-rotate', [
            'partner' => 'sas',
            '--type' => 'outbound-token',
            '--actor-id' => $operator->id,
        ])
            ->expectsQuestion('Partner-issued outbound token', 'new-outbound-token-value')
            ->expectsOutput('sas outbound token updated; it was not displayed.')
            ->assertExitCode(0);

        $partner->refresh();
        $this->assertSame('new-outbound-token-value', $partner->outbound_token);
        $this->assertNotSame('new-outbound-token-value', $partner->getRawOriginal('outbound_token'));

        $outbox = $this->sasOutbox($partner, 'rotated-outbound-token');
        (new DeliverIntegrationOutbox($outbox->id))->handle(app(IntegrationPayloadFactory::class));

        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer new-outbound-token-value')
            && ! $request->hasHeader('Authorization', 'Bearer old-outbound-token'));
        $auditJson = AuditLog::query()->where('action', 'ROTATE_INTEGRATION_CREDENTIAL')->get()->toJson();
        $this->assertStringNotContainsString('new-outbound-token-value', $auditJson);
    }

    public function test_outbound_token_rotation_reads_env_without_interaction_and_never_exposes_value(): void
    {
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $secret = 'one-time-partner-token-do-not-log';
        putenv('PARTNER_NEW_TOKEN='.$secret);
        $_ENV['PARTNER_NEW_TOKEN'] = $secret;
        $_SERVER['PARTNER_NEW_TOKEN'] = $secret;
        Log::spy();

        try {
            [$exitCode, $output] = $this->runCommand('integrations:partner-rotate', [
                'partner' => 'bdms',
                '--type' => 'outbound-token',
                '--actor-id' => $operator->id,
                '--from-env' => 'PARTNER_NEW_TOKEN',
                '--no-interaction' => true,
            ]);

            $this->assertSame(0, $exitCode);
            $this->assertStringContainsString('bdms outbound token updated; it was not displayed.', $output);
            $this->assertStringNotContainsString($secret, $output);
            $this->assertSame($secret, $partner->fresh()->outbound_token);
            $auditJson = AuditLog::query()->where('action', 'ROTATE_INTEGRATION_CREDENTIAL')->get()->toJson();
            $this->assertStringNotContainsString($secret, $auditJson);
            Log::shouldNotHaveReceived('info', function ($message, $context = []) use ($secret) {
                return str_contains(json_encode([$message, $context]), $secret);
            });
            Log::shouldNotHaveReceived('warning', function ($message, $context = []) use ($secret) {
                return str_contains(json_encode([$message, $context]), $secret);
            });
        } finally {
            putenv('PARTNER_NEW_TOKEN');
            unset($_ENV['PARTNER_NEW_TOKEN'], $_SERVER['PARTNER_NEW_TOKEN']);
        }
    }

    public function test_non_interactive_outbound_token_rotation_fails_if_environment_variable_is_empty(): void
    {
        $operator = $this->superAdmin();
        $partner = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $partner->update(['outbound_token' => 'existing-token']);

        [$exitCode, $output] = $this->runCommand('integrations:partner-rotate', [
            'partner' => 'bdms',
            '--type' => 'outbound-token',
            '--actor-id' => $operator->id,
            '--no-interaction' => true,
        ]);
        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('Use --from-env=VARIABLE for non-interactive outbound-token rotation', $output);

        putenv('PARTNER_NEW_TOKEN=');

        [$exitCode, $output] = $this->runCommand('integrations:partner-rotate', [
            'partner' => 'bdms',
            '--type' => 'outbound-token',
            '--actor-id' => $operator->id,
            '--from-env' => 'PARTNER_NEW_TOKEN',
            '--no-interaction' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('PARTNER_NEW_TOKEN must contain a non-empty outbound token.', $output);
        $this->assertSame('existing-token', $partner->fresh()->outbound_token);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'ROTATE_INTEGRATION_CREDENTIAL']);
        putenv('PARTNER_NEW_TOKEN');
    }

    public function test_seeder_creates_new_partner_in_mock_without_changing_existing_mode(): void
    {
        config()->set('integrations.mode', 'live');
        $existing = IntegrationPartner::query()->where('code', 'bdms')->firstOrFail();
        $existing->update(['mode' => 'mock']);
        $settings = config('integrations.partners');
        $settings['new-partner'] = [
            'name' => 'New Partner',
            'abilities' => ['integration-status-read'],
            'base_url' => null,
            'api_key' => null,
            'webhook_secret' => null,
            'outbound_token' => null,
        ];
        config()->set('integrations.partners', $settings);

        $this->seed(IntegrationPartnerSeeder::class);

        $this->assertSame('mock', IntegrationPartner::query()->where('code', 'bdms')->value('mode'));
        $this->assertSame('mock', IntegrationPartner::query()->where('code', 'new-partner')->value('mode'));
    }

    private function superAdmin(): User
    {
        return User::query()->where('email', 'super-admin@coor.test')->firstOrFail();
    }

    private function runCommand(string $command, array $parameters): array
    {
        $output = new BufferedOutput;
        $exitCode = Artisan::call($command, $parameters, $output);

        return [$exitCode, $output->fetch()];
    }

    private function sasOutbox(IntegrationPartner $partner, string $key): IntegrationOutbox
    {
        return IntegrationOutbox::create([
            'integration_partner_id' => $partner->id,
            'entity_type' => 'sas_audit_event',
            'entity_id' => 999,
            'payload_reference' => [
                'event_type' => 'TEST_EVENT',
                'actor_ref' => null,
                'timestamp' => now()->toIso8601String(),
                'outcome' => 'SUCCESS',
            ],
            'status' => 'PENDING',
            'attempts' => 0,
            'idempotency_key' => $key,
        ]);
    }
}
