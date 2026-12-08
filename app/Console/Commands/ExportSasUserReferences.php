<?php

namespace App\Console\Commands;

use App\Models\IntegrationPartner;
use App\Models\User;
use App\Services\IntegrationReferenceMapService;
use Illuminate\Console\Command;

class ExportSasUserReferences extends Command
{
    protected $signature = 'integrations:export-sas-user-refs {input : CSV with user_id and partner_account columns} {output : Destination CSV path}';

    protected $description = 'Export approved SAS account references to CSV';

    public function handle(IntegrationReferenceMapService $references): int
    {
        $inputPath = (string) $this->argument('input');
        $outputPath = (string) $this->argument('output');
        if (! is_file($inputPath) || ! is_readable($inputPath)) {
            $this->error('The input CSV file does not exist or cannot be read.');

            return self::FAILURE;
        }

        $inputRealPath = realpath($inputPath);
        $outputRealPath = realpath($outputPath);
        if ($inputRealPath !== false && $inputRealPath === $outputRealPath) {
            $this->error('The output path must not overwrite the input CSV.');

            return self::FAILURE;
        }

        $partner = IntegrationPartner::query()
            ->where('code', 'sas')
            ->where('active', true)
            ->first();
        if (! $partner) {
            $this->error('The SAS integration partner must be configured and active.');

            return self::FAILURE;
        }

        $input = fopen($inputPath, 'r');
        if ($input === false) {
            $this->error('Unable to open the input CSV file.');

            return self::FAILURE;
        }

        $headers = fgetcsv($input, 0, ',', '"', '');
        if (! is_array($headers)) {
            fclose($input);
            $this->error('The input CSV must have a header row with user_id and partner_account columns.');

            return self::FAILURE;
        }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $columns = array_flip(array_map(static fn ($header): string => trim((string) $header), $headers));
        if (! isset($columns['user_id'], $columns['partner_account'])) {
            fclose($input);
            $this->error('The input CSV must have user_id and partner_account columns.');

            return self::FAILURE;
        }

        $rows = [];
        $seenUserIds = [];
        $line = 1;
        while (($row = fgetcsv($input, 0, ',', '"', '')) !== false) {
            $line++;
            if ($row === [null] || $row === []) {
                continue;
            }

            $userId = filter_var($row[$columns['user_id']] ?? null, FILTER_VALIDATE_INT);
            $partnerAccount = trim((string) ($row[$columns['partner_account']] ?? ''));
            if ($userId === false || $userId < 1 || $partnerAccount === '') {
                fclose($input);
                $this->error("Invalid user_id or partner_account on input row {$line}.");

                return self::FAILURE;
            }
            if (isset($seenUserIds[$userId])) {
                fclose($input);
                $this->error("Duplicate user_id on input row {$line}.");

                return self::FAILURE;
            }

            $user = User::query()->with('roles')->find($userId);
            $roles = $user?->roles->pluck('name')->all() ?? [];
            if (! $user || $roles === [] || array_diff($roles, ['doctor', 'nurse', 'registration']) !== []) {
                fclose($input);
                $this->error("User ID {$userId} on input row {$line} is not an eligible SAS account.");

                return self::FAILURE;
            }

            $seenUserIds[$userId] = true;
            $rows[] = [(int) $userId, $partnerAccount];
        }
        fclose($input);

        $output = fopen($outputPath, 'w');
        if ($output === false) {
            $this->error('Unable to open the output CSV file for writing.');

            return self::FAILURE;
        }

        if (fputcsv($output, ['user_ref', 'partner_account'], ',', '"', '') === false) {
            fclose($output);
            $this->error('Unable to write the output CSV header.');

            return self::FAILURE;
        }

        foreach ($rows as [$userId, $partnerAccount]) {
            $userRef = $references->for($partner, 'user', $userId);
            if (fputcsv($output, [$userRef, $partnerAccount], ',', '"', '') === false) {
                fclose($output);
                $this->error('Unable to write a row to the output CSV file.');

                return self::FAILURE;
            }
        }
        fclose($output);

        $this->info('Exported '.count($rows).' SAS account reference(s) to '.$outputPath.'.');

        return self::SUCCESS;
    }
}
