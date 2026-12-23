<?php

namespace App\Support\Payroll;

use Carbon\CarbonImmutable;
use RuntimeException;

class LegacyPayrollExcelParser
{
    public const SourceSheet = 'Payroll Excel View';

    private const MonthNumbers = [
        'januari' => 1,
        'februari' => 2,
        'maret' => 3,
        'april' => 4,
        'mei' => 5,
        'juni' => 6,
        'juli' => 7,
        'agustus' => 8,
        'september' => 9,
        'oktober' => 10,
        'november' => 11,
        'desember' => 12,
    ];

    public function __construct(
        private readonly XlsxWorksheetReader $reader,
    ) {}

    /**
     * @return array{
     *     period_month: string,
     *     period_label: string,
     *     records: list<array<string, mixed>>,
     *     row_count: int,
     *     employee_count: int,
     *     total_salary: float,
     *     pph21_total: int,
     *     calculated_pph21_total: int
     * }
     *
     * @param  (callable(int, int): void)|null  $onProgress
     */
    public function parse(string $path, ?callable $onProgress = null): array
    {
        $rows = $this->reader->rowsFromSheet($path, self::SourceSheet);
        $periodMonth = $this->extractPeriod($rows);
        $headerRow = $this->findHeaderRow($rows);
        $this->validateHeaders($rows[$headerRow] ?? []);
        $columns = LegacyPayrollColumnCatalog::columns();
        $sensitiveKeys = LegacyPayrollColumnCatalog::sensitiveKeys();
        $dataRows = array_filter(
            $rows,
            fn (array $row, int $rowNumber): bool => $rowNumber > $headerRow && ! $this->isEmptyRow($row),
            ARRAY_FILTER_USE_BOTH,
        );
        $totalRows = count($dataRows);
        $progressStep = max(1, (int) floor($totalRows / 20));
        $processedRows = 0;
        $records = [];
        $seenEmployeeIds = [];
        $totalSalary = 0.0;
        $pph21Total = 0;
        $calculatedPph21Total = 0;

        foreach ($dataRows as $rowNumber => $row) {
            $processedRows++;
            $values = [];

            foreach ($columns as $column) {
                $values[$column['key']] = $this->parseValue(
                    $column,
                    $row[$column['index']] ?? null,
                    $rowNumber,
                );
            }

            $employeeId = $this->stringValue($values['legacy_employee_id']);
            $employeeName = $this->stringValue($values['employee_name']);

            if ($employeeId === '') {
                throw new RuntimeException("ID Karyawan kosong pada baris {$rowNumber}.");
            }

            if ($employeeName === '') {
                throw new RuntimeException("Nama Karyawan kosong pada baris {$rowNumber}.");
            }

            if (isset($seenEmployeeIds[$employeeId])) {
                throw new RuntimeException(
                    "ID Karyawan {$employeeId} duplikat pada baris {$rowNumber}.",
                );
            }

            $seenEmployeeIds[$employeeId] = true;
            $ratePercent = (float) $values['rate_percent'];
            $taxableIncome = (float) $values['taxable_income'];
            $sourcePph21 = (int) round((float) $values['source_pph21']);
            $summaryPph21 = array_key_exists('summary_pph21', $values)
                ? (int) round((float) $values['summary_pph21'])
                : $sourcePph21;
            $calculatedPph21 = (int) round($taxableIncome * $ratePercent / 100);
            $difference = $sourcePph21 - $calculatedPph21;
            $hasWarning = abs($difference) > 1 || $sourcePph21 !== $summaryPph21;
            $notes = [];

            if (abs($difference) > 1) {
                $notes[] = 'Selisih PPh 21 source dan hasil hitung Rp'.number_format(
                    $difference,
                    0,
                    ',',
                    '.',
                ).'.';
            }

            if ($sourcePph21 !== $summaryPph21) {
                $notes[] = 'Nilai PPh 21 utama dan kolom PPH21 ringkasan berbeda.';
            }

            $payload = [];

            foreach ($columns as $column) {
                if (! in_array($column['key'], $sensitiveKeys, true)) {
                    $payload[$column['key']] = $values[$column['key']];
                }
            }

            $records[] = [
                'source_row_number' => $rowNumber,
                'legacy_employee_id' => $employeeId,
                'employee_name' => $employeeName,
                'bank_name' => $this->nullableString($values['bank_name']),
                'bank_account_number' => $this->nullableString($values['bank_account_number']),
                'position_name' => $this->nullableString($values['position_name']),
                'company_name' => $this->nullableString($values['company_name']),
                'directorate_name' => $this->nullableString($values['directorate_name']),
                'department_name' => $this->nullableString($values['department_name']),
                'payroll_method' => $this->nullableString($values['payroll_method']),
                'employment_status' => $this->nullableString($values['employment_status']),
                'ptkp' => $this->nullableString($values['ptkp']),
                'ter' => $this->nullableString($values['ter']),
                'rate_percent' => $ratePercent,
                'taxable_income' => $taxableIncome,
                'source_pph21' => $sourcePph21,
                'summary_pph21' => $summaryPph21,
                'calculated_pph21' => $calculatedPph21,
                'pph21_difference' => $difference,
                'net_total' => (float) $values['net_total'],
                'validation_status' => $hasWarning ? 'warning' : 'valid',
                'validation_notes' => $notes === [] ? null : implode(' ', $notes),
                'nik' => array_key_exists('nik', $values)
                    ? $this->nullableString($values['nik'])
                    : null,
                'npwp' => array_key_exists('npwp', $values)
                    ? $this->nullableString($values['npwp'])
                    : null,
                'payload' => $payload,
            ];

            $totalSalary += (float) $values['net_total'];
            $pph21Total += $sourcePph21;
            $calculatedPph21Total += $calculatedPph21;

            if (
                $onProgress !== null
                && ($processedRows % $progressStep === 0 || $processedRows === $totalRows)
            ) {
                $onProgress($processedRows, $totalRows);
            }
        }

        if ($records === []) {
            throw new RuntimeException('File payroll tidak memiliki baris data karyawan.');
        }

        return [
            'period_month' => $periodMonth,
            'period_label' => CarbonImmutable::createFromFormat('!Y-m', $periodMonth)
                ->locale('id')
                ->translatedFormat('F Y'),
            'records' => $records,
            'row_count' => count($records),
            'employee_count' => count($seenEmployeeIds),
            'total_salary' => $totalSalary,
            'pph21_total' => $pph21Total,
            'calculated_pph21_total' => $calculatedPph21Total,
        ];
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function extractPeriod(array $rows): string
    {
        foreach ([1, 2] as $rowNumber) {
            foreach (($rows[$rowNumber] ?? []) as $value) {
                if (! is_string($value)) {
                    continue;
                }

                if (
                    preg_match(
                        '/\b(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)\s+(\d{4})\b/iu',
                        $value,
                        $matches,
                    ) !== 1
                ) {
                    continue;
                }

                $month = self::MonthNumbers[mb_strtolower($matches[1])];

                return sprintf('%04d-%02d', (int) $matches[2], $month);
            }
        }

        throw new RuntimeException(
            'Periode payroll tidak ditemukan pada baris judul file.',
        );
    }

    /**
     * @param  array<int, array<int, mixed>>  $rows
     */
    private function findHeaderRow(array $rows): int
    {
        foreach ($rows as $rowNumber => $row) {
            if (
                $this->normalizeHeader($row[0] ?? null) === 'ID Karyawan'
                && $this->normalizeHeader($row[1] ?? null) === 'Nama Karyawan'
            ) {
                return $rowNumber;
            }
        }

        throw new RuntimeException('Baris header payroll tidak ditemukan.');
    }

    /**
     * @param  array<int, mixed>  $headers
     */
    private function validateHeaders(array $headers): void
    {
        $expectedHeaders = LegacyPayrollColumnCatalog::headers();
        $columns = LegacyPayrollColumnCatalog::columns();

        foreach ($expectedHeaders as $index => $expectedHeader) {
            $actualHeader = $this->normalizeHeader($headers[$index] ?? null);

            if ($actualHeader !== $this->normalizeHeader($expectedHeader)) {
                $letter = $columns[$index]['letter'];

                throw new RuntimeException(
                    "Header kolom {$letter} tidak sesuai. Diharapkan {$expectedHeader}, ditemukan "
                    .($actualHeader === '' ? 'kosong' : $actualHeader).'.',
                );
            }
        }
    }

    /**
     * @param  array{key: string, type: string, letter: string, source_header: string}  $column
     */
    private function parseValue(array $column, mixed $value, int $rowNumber): mixed
    {
        if ($column['type'] === 'boolean') {
            return $this->booleanValue($value, $rowNumber, $column['letter']);
        }

        if (in_array($column['type'], ['money', 'decimal', 'number', 'percent'], true)) {
            return $this->numericValue($value, $rowNumber, $column['letter']);
        }

        if ($value === null) {
            return '';
        }

        $text = trim((string) $value);

        if (
            in_array($column['key'], ['legacy_employee_id', ...LegacyPayrollColumnCatalog::sensitiveKeys()], true)
        ) {
            return ltrim($text, "'");
        }

        return $text;
    }

    private function numericValue(mixed $value, int $rowNumber, string $columnLetter): float|int|null
    {
        if ($value === null || $value === '') {
            return 0;
        }

        if (is_int($value) || is_float($value)) {
            return $value;
        }

        $normalized = str_replace([' ', ','], '', trim((string) $value));

        if (! is_numeric($normalized)) {
            throw new RuntimeException(
                "Nilai kolom {$columnLetter} pada baris {$rowNumber} bukan angka.",
            );
        }

        return str_contains($normalized, '.')
            ? (float) $normalized
            : (int) $normalized;
    }

    private function booleanValue(mixed $value, int $rowNumber, string $columnLetter): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null || trim((string) $value) === '') {
            return false;
        }

        $normalized = mb_strtolower(trim((string) $value));

        if (in_array($normalized, ['yes', 'y', '1', 'true'], true)) {
            return true;
        }

        if (in_array($normalized, ['no', 'n', '0', 'false', '-'], true)) {
            return false;
        }

        throw new RuntimeException(
            "Nilai kolom {$columnLetter} pada baris {$rowNumber} bukan Yes/No yang valid.",
        );
    }

    /**
     * @param  array<int, mixed>  $row
     */
    private function isEmptyRow(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private function normalizeHeader(mixed $value): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) $value));
    }

    private function nullableString(mixed $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function stringValue(mixed $value): string
    {
        return trim((string) $value);
    }
}
