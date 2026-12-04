<?php

namespace App\Console\Commands;

use App\Models\IntegrationPartner;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetIntegrationPartnerMode extends Command
{
    protected $signature = 'integrations:partner-mode {partner} {mode} {--actor-id=}';

    protected $description = 'Set one integration partner to mock or live mode';

    public function handle(AuditLogService $audit): int
    {
        $mode = strtolower((string) $this->argument('mode'));
        if (! in_array($mode, ['mock', 'live'], true)) {
            $this->error('Mode must be mock or live.');

            return self::FAILURE;
        }

        $actor = $this->operator();
        if (! $actor) {
            return self::FAILURE;
        }

        $code = strtolower((string) $this->argument('partner'));
        $result = DB::transaction(function () use ($code, $mode, $actor, $audit): array {
            $partner = IntegrationPartner::query()->where('code', $code)->lockForUpdate()->first();
            if (! $partner) {
                return ['error' => 'Unknown integration partner.'];
            }

            if ($mode === 'live' && (blank($partner->base_url) || blank($partner->outbound_token))) {
                return ['error' => 'Live mode requires a configured partner base URL and outbound token.'];
            }

            $oldMode = $partner->mode ?: 'mock';
            if ($oldMode === $mode) {
                return ['changed' => false, 'partner' => $partner->code];
            }

            $partner->mode = $mode;
            $partner->save();
            $audit->log(
                'SET_INTEGRATION_PARTNER_MODE',
                'integration_partner',
                (int) $partner->id,
                'SUCCESS',
                [
                    'partner' => $partner->code,
                    'old_mode' => $oldMode,
                    'new_mode' => $mode,
                    'timestamp' => now()->toIso8601String(),
                ],
                (int) $actor->id
            );

            return ['changed' => true, 'partner' => $partner->code, 'old_mode' => $oldMode];
        });

        if (isset($result['error'])) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        if (! $result['changed']) {
            $this->info("{$result['partner']} is already in {$mode} mode.");

            return self::SUCCESS;
        }

        $this->info("{$result['partner']} mode changed from {$result['old_mode']} to {$mode}.");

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
