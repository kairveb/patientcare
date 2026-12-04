<?php

namespace App\Console\Commands;

use App\Models\IntegrationPartner;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class SetIntegrationPartnerUrl extends Command
{
    protected $signature = 'integrations:partner-url {partner} {url} {--actor-id=}';

    protected $description = 'Set one integration partner HTTPS base URL';

    public function handle(AuditLogService $audit): int
    {
        $code = strtolower(trim((string) $this->argument('partner')));
        $url = trim((string) $this->argument('url'));
        $host = $this->validatedPublicHost($url);

        if ($host === null) {
            $this->error('Base URL must be a valid HTTPS URL with a public host, and must not target localhost or this application.');

            return self::FAILURE;
        }

        $actor = $this->operator();
        if (! $actor) {
            return self::FAILURE;
        }

        if (! IntegrationPartner::query()->where('code', $code)->exists()) {
            $this->error('Unknown integration partner.');

            return self::FAILURE;
        }

        $baseUrl = rtrim($url, '/');
        $result = DB::transaction(function () use ($code, $baseUrl, $host, $actor, $audit): array {
            $partner = IntegrationPartner::query()->where('code', $code)->lockForUpdate()->first();
            if (! $partner) {
                return ['error' => 'Unknown integration partner.'];
            }

            if ($partner->base_url === $baseUrl) {
                return ['changed' => false, 'partner' => $partner->code];
            }

            $oldHost = $this->hostFromStoredUrl($partner->base_url);
            $partner->base_url = $baseUrl;
            $partner->save();
            $audit->log(
                'SET_INTEGRATION_PARTNER_URL',
                'integration_partner',
                (int) $partner->id,
                'SUCCESS',
                [
                    'partner' => $partner->code,
                    'old_host' => $oldHost,
                    'new_host' => $host,
                    'timestamp' => now()->toIso8601String(),
                ],
                (int) $actor->id
            );

            return ['changed' => true, 'partner' => $partner->code, 'old_host' => $oldHost, 'new_host' => $host];
        });

        if (isset($result['error'])) {
            $this->error($result['error']);

            return self::FAILURE;
        }

        if (! $result['changed']) {
            $this->info("{$result['partner']} base URL is already configured.");

            return self::SUCCESS;
        }

        $this->info("{$result['partner']} base URL host changed from ".($result['old_host'] ?? '(none)')." to {$result['new_host']}.");

        return self::SUCCESS;
    }

    private function validatedPublicHost(string $url): ?string
    {
        if ($url === '' || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));
        $normalizedHost = rtrim($host, '.');
        if ($normalizedHost === ''
            || $normalizedHost === 'patientaccess.djnrmhs.com'
            || $normalizedHost === 'localhost'
            || $normalizedHost === 'localhost.localdomain'
            || substr($normalizedHost, -10) === '.localhost'
            || substr($normalizedHost, -22) === '.localhost.localdomain'
            || substr($normalizedHost, -6) === '.local') {
            return null;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $publicIpFlags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
            if (filter_var($host, FILTER_VALIDATE_IP, $publicIpFlags) === false) {
                return null;
            }
        } else {
            if (preg_match('/^(?:0x[0-9a-f]+|[0-9.]+)$/i', $normalizedHost)
                || filter_var($normalizedHost, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false) {
                return null;
            }
        }

        return $normalizedHost;
    }

    private function hostFromStoredUrl(?string $url): ?string
    {
        if (! $url) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) ? strtolower(trim($host, '[]')) : null;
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
