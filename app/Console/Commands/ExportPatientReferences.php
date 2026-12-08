<?php

namespace App\Console\Commands;

use App\Models\IntegrationPartner;
use App\Models\Patient;
use App\Services\IntegrationReference;
use App\Services\IntegrationReferenceMapService;
use Illuminate\Console\Command;

class ExportPatientReferences extends Command
{
    protected $signature = 'integrations:export-patient-refs {input : CSV with patient_id and patient_no columns} {output : Destination CSV path} {--partner= : Partner code: emrs, bdms, or hics}';

    protected $description = 'Export partner patient references and patient numbers to CSV';

    public function handle(
        IntegrationReferenceMapService $mappedReferences,
        IntegrationReference $references
    ): int {
        $inputPath = (string) $this->argument('input');
        $outputPath = (string) $this->argument('output');
        $partnerCode = strtolower(trim((string) $this->option('partner')));
        if (! in_array($partnerCode, ['emrs', 'bdms', 'hics'], true)) {
            $this->error('The --partner option must be emrs, bdms, or hics.');

            return self::FAILURE;
        }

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
            ->where('code', $partnerCode)
            ->where('active', true)
            ->first();
        if (! $partner) {
            $this->error("The {$partnerCode} integration partner must be configured and active.");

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
            $this->error('The input CSV must have a header row with patient_id and patient_no columns.');

            return self::FAILURE;
        }
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $columns = array_flip(array_map(static fn ($header): string => trim((string) $header), $headers));
        if (! isset($columns['patient_id'], $columns['patient_no'])) {
            fclose($input);
            $this->error('The input CSV must have patient_id and patient_no columns.');

            return self::FAILURE;
        }

        $rows = [];
        $seenPatientIds = [];
        $line = 1;
        while (($row = fgetcsv($input, 0, ',', '"', '')) !== false) {
            $line++;
            if ($row === [null] || $row === []) {
                continue;
            }

            $patientId = filter_var($row[$columns['patient_id']] ?? null, FILTER_VALIDATE_INT);
            $patientNo = trim((string) ($row[$columns['patient_no']] ?? ''));
            if ($patientId === false || $patientId < 1 || $patientNo === '') {
                fclose($input);
                $this->error("Invalid patient_id or patient_no on input row {$line}.");

                return self::FAILURE;
            }
            if (isset($seenPatientIds[$patientId])) {
                fclose($input);
                $this->error("Duplicate patient_id on input row {$line}.");

                return self::FAILURE;
            }
            if (! Patient::query()->whereKey($patientId)->exists()) {
                fclose($input);
                $this->error("Patient ID {$patientId} on input row {$line} does not exist.");

                return self::FAILURE;
            }

            $seenPatientIds[$patientId] = true;
            $rows[] = [(int) $patientId, $patientNo];
        }
        fclose($input);

        $output = fopen($outputPath, 'w');
        if ($output === false) {
            $this->error('Unable to open the output CSV file for writing.');

            return self::FAILURE;
        }

        if (fputcsv($output, ['patient_ref', 'patient_no', 'partner'], ',', '"', '') === false) {
            fclose($output);
            $this->error('Unable to write the output CSV header.');

            return self::FAILURE;
        }

        foreach ($rows as [$patientId, $patientNo]) {
            $patientRef = $partnerCode === 'emrs'
                ? $mappedReferences->for($partner, 'patient', $patientId)
                : $references->for('patient', $patientId);
            if (fputcsv($output, [$patientRef, $patientNo, $partnerCode], ',', '"', '') === false) {
                fclose($output);
                $this->error('Unable to write a row to the output CSV file.');

                return self::FAILURE;
            }
        }
        fclose($output);

        $this->info('Exported '.count($rows)." {$partnerCode} patient reference(s) to {$outputPath}.");

        return self::SUCCESS;
    }
}
