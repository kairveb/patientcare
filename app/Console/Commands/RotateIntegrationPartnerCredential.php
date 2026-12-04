<?php

namespace App\Console\Commands;

use App\Models\IntegrationPartner;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class RotateIntegrationPartnerCredential extends Command
{
    protected $signature = 'integrations:partner-rotate {partner} {--type=} {--actor-id=} {--from-env=}';

    protected $description = 'Rotate one integration partner credential';

    public function handle(AuditLogService $audit): int
    {
        $type = (string) $this->option('type');
        if (! in_array($type, ['api-key', 'webhook-secret', 'outbound-token'], true)) {
            $this->error('Credential type must be api-key, webhook-secret, or outbound-token.');

            return self::FAILURE;
        }

        $fromEnv = (string) $this->option('from-env');
        if ($fromEnv !== '' && $type !== 'outbound-token') {
            $this->error('--from-env is only supported with --type=outbound-token.');

            return self::FAILURE;
        }

        if ($fromEnv !== '' && ! preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $fromEnv)) {
            $this->error('--from-env must be the name of a valid environment variable.');

            return self::FAILURE;
        }

        if (! $this->input->isInteractive() && ($type !== 'outbound-token' || $fromEnv === '')) {
            $this->error('Use --from-env=VARIABLE for non-interactive outbound-token rotation; other credential rotations require an interactive terminal.');

            return self::FAILURE;
        }

        $actor = $this->operator();
        if (! $actor) {
            return self::FAILURE;
        }

        $code = strtolower((string) $this->argument('partner'));
        if (! IntegrationPartner::query()->where('code', $code)->exists()) {
            $this->error('Unknown integration partner.');

            return self::FAILURE;
        }

        $credential = match ($type) {
            'api-key' => Str::random(64),
            'webhook-secret' => bin2hex(random_bytes(32)),
            'outbound-token' => $fromEnv !== ''
                ? $this->outboundTokenFromEnvironment($fromEnv)
                : $this->secret('Partner-issued outbound token'),
        };
        if ($credential === null) {
            return self::FAILURE;
        }

        if (! is_string($credential) || trim($credential) === '') {
            $this->error('A non-empty credential is required.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($code, $type, $credential, $actor, $audit): void {
            $partner = IntegrationPartner::query()->where('code', $code)->lockForUpdate()->firstOrFail();
            match ($type) {
                'api-key' => $partner->api_key_hash = Hash::make($credential),
                'webhook-secret' => $partner->webhook_signing_secret = $credential,
                'outbound-token' => $partner->outbound_token = $credential,
            };
            $partner->save();

            $audit->log(
                'ROTATE_INTEGRATION_CREDENTIAL',
                'integration_partner',
                (int) $partner->id,
                'SUCCESS',
                [
                    'partner' => $partner->code,
                    'credential_type' => $type,
                    'timestamp' => now()->toIso8601String(),
                ],
                (int) $actor->id
            );
        });

        if ($type === 'outbound-token') {
            $this->info("{$code} outbound token updated; it was not displayed.");
        } else {
            $this->line("New {$type} for {$code} (shown once): {$credential}");
        }

        return self::SUCCESS;
    }

    private function outboundTokenFromEnvironment(string $variable): ?string
    {
        $credential = getenv($variable);
        if (! is_string($credential) || trim($credential) === '') {
            $this->error("Environment variable {$variable} must contain a non-empty outbound token.");

            return null;
        }

        return $credential;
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
