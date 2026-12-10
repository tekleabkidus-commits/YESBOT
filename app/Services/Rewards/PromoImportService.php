<?php

declare(strict_types=1);

namespace App\Services\Rewards;

use App\Services\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use OpenSpout\Reader\CSV\Reader as CsvReader;
use OpenSpout\Reader\ReaderInterface;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;

final class PromoImportService
{
    private const INSERT_BATCH_SIZE = 500;

    public function __construct(private readonly AuditLogger $audit) {}

    /** @return array{imported: int, duplicates: int, invalid: int, batch: string} */
    public function import(UploadedFile $file, int $defaultEtb, array $allowedEtb): array
    {
        $reader = match (strtolower($file->getClientOriginalExtension())) {
            'xlsx' => new XlsxReader,
            'csv' => new CsvReader,
            default => throw ValidationException::withMessages(['spreadsheet' => 'Choose an XLSX or CSV file.']),
        };

        // The multipart request gives OpenSpout a seekable PHP upload, including on S3-backed deployments.
        $reader->open($file->getPathname());
        try {
            return DB::transaction(fn () => $this->importRows($reader, $defaultEtb, $allowedEtb));
        } finally {
            $reader->close();
        }
    }

    private function importRows(ReaderInterface $reader, int $defaultEtb, array $allowedEtb): array
    {
        $stats = ['imported' => 0, 'duplicates' => 0, 'invalid' => 0, 'batch' => (string) Str::uuid()];
        $pending = [];
        $rows = 0;
        $now = now();

        foreach ($reader->getSheetIterator() as $sheet) {
            $firstRow = true;
            $statusColumns = null;

            foreach ($sheet->getRowIterator() as $row) {
                if (++$rows > 100000) {
                    throw ValidationException::withMessages(['spreadsheet' => 'Each upload can contain up to 100,000 rows.']);
                }
                $data = $row->toArray();
                $value = $data[0] ?? null;
                if (blank($value) && blank($data[1] ?? null)) {
                    continue;
                }

                $code = is_string($value) || is_int($value) || is_float($value) ? trim((string) $value) : '';
                if ($firstRow) {
                    $firstRow = false;
                    $code = Str::chopStart($code, "\xEF\xBB\xBF");
                    if (strtolower($code) === 'scratch card number') {
                        $statusColumns = $this->scratchCardStatusColumns($data);
                        continue;
                    }
                    if (in_array(strtolower($code), ['code', 'promo_code', 'promocode'], true)) {
                        continue;
                    }
                }

                if ($statusColumns !== null && (
                    $this->flag($data[$statusColumns['active']] ?? null) !== true ||
                    $this->flag($data[$statusColumns['used']] ?? null) !== false
                )) {
                    $stats['invalid']++;
                    continue;
                }

                $amount = $this->amount($statusColumns === null ? ($data[1] ?? null) : null, $defaultEtb);
                if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{3,127}$/D', $code)
                    || Str::startsWith(strtoupper($code), ['YOUR-UNUSED-', 'SAMPLE-'])
                    || ! in_array($amount, $allowedEtb, true)) {
                    $stats['invalid']++;
                    continue;
                }

                $pending[] = [
                    'denomination_cents' => $amount * 100,
                    'code_hash' => hash('sha256', strtoupper($code)),
                    'code_ciphertext' => Crypt::encryptString($code),
                    'status' => 'available',
                    'import_batch_id' => $stats['batch'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                if (count($pending) === self::INSERT_BATCH_SIZE) {
                    $this->storeBatch($pending, $stats);
                    $pending = [];
                }
            }
        }

        if ($pending !== []) {
            $this->storeBatch($pending, $stats);
        }
        $this->audit->log('rewards.codes.imported', null, $stats);

        return $stats;
    }

    /** @return array{active: int, used: int} */
    private function scratchCardStatusColumns(array $header): array
    {
        $names = array_map(static fn ($cell) => is_string($cell) ? strtolower(rtrim(trim($cell), ' ?')) : '', $header);
        $active = array_search('active', $names, true);
        $used = array_search('used', $names, true);
        if ($active === false || $used === false) {
            throw ValidationException::withMessages(['spreadsheet' => 'The scratch-card export must include the Active and Used columns.']);
        }

        return ['active' => $active, 'used' => $used];
    }

    private function flag(mixed $value): ?bool
    {
        return match (is_string($value) ? strtolower(trim($value)) : $value) {
            true, 1, '1', 'true', 'yes' => true,
            false, 0, '0', 'false', 'no' => false,
            default => null,
        };
    }

    private function amount(mixed $value, int $defaultEtb): ?int
    {
        if ($value === null || (is_string($value) && trim($value) === '')) {
            return $defaultEtb;
        }
        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        $text = trim((string) $value);

        return preg_match('/^\d+(?:\.0+)?$/D', $text) ? (int) $text : null;
    }

    private function storeBatch(array $pending, array &$stats): void
    {
        $inserted = DB::table('promo_codes')->insertOrIgnore($pending);
        $stats['imported'] += $inserted;
        $stats['duplicates'] += count($pending) - $inserted;
    }
}
